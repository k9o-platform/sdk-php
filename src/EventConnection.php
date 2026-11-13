<?php

declare(strict_types=1);

namespace K9o;

/**
 * One open GET event-stream (SSE) connection. Reads return bytes as soon as they arrive (ext-curl, multi interface)
 * and give up after an idle limit with no byte; there is no total timeout. Redirects are never followed.
 * With `$config->transport` set (tests) the connection serves that transport's whole body once, then ends.
 */
final class EventConnection
{
    private string $buffer = '';
    private int $status = 0;
    private bool $done = false;
    private float $last_byte;
    private ?string $url = null;
    private ?string $request_id = null;
    /** @var \CurlHandle|null */
    private $handle = null;
    /** @var \CurlMultiHandle|null */
    private $multi = null;

    private function __construct(private readonly float $idle_sec)
    {
        $this->last_byte = microtime(true);
    }

    /**
     * @param array<string, string> $query
     * @param array<string, string> $extra_headers
     * @throws KError a transport failure (K9O_UPSTREAM_UNAVAILABLE, no status) or a non-2xx status (status set)
     */
    public static function open(
        HttpClientConfig $config,
        string $path,
        array $query = [],
        array $extra_headers = [],
        float $idle_sec = 45.0
    ): self {
        $url = rtrim(Region::resolve($config), '/') . $path;
        if (!empty($query)) {
            $url .= '?' . http_build_query($query);
        }
        $header_lines = ['accept: text/event-stream'];
        foreach ($config->default_headers as $k => $v) {
            $header_lines[] = $k . ': ' . $v;
        }
        if ($config->project_slug !== null) {
            $header_lines[] = 'x-k9o-project-slug: ' . $config->project_slug;
        }
        if ($config->org_slug !== null) {
            $header_lines[] = 'x-k9o-org-slug: ' . $config->org_slug;
        }
        if ($config->api_key !== null) {
            $header_lines[] = 'authorization: Bearer ' . $config->api_key;
        }
        foreach ($extra_headers as $k => $v) {
            $header_lines[] = $k . ': ' . $v;
        }

        $conn = new self($idle_sec);
        $conn->url = $url;
        if ($config->transport !== null) {
            $res = HttpTransport::send($config, 'GET', $url, $header_lines, null);
            $conn->request_id = $res['request_id'] ?? null;
            if ($res['error'] !== '') {
                throw self::unavailable($url, $res['error']);
            }
            $conn->status = $res['status'];
            $conn->buffer = $res['body'];
            $conn->done = true;
        } else {
            $conn->start_curl($url, $header_lines);
        }
        if ($conn->status < 200 || $conn->status >= 300) {
            $body = '';
            while (($chunk = $conn->read()) !== null && $chunk !== false) {
                $body .= $chunk;
                if (strlen($body) > 65536) {
                    break;
                }
            }
            $conn->close();
            $parsed = json_decode($body, true);
            if (is_array($parsed) && isset($parsed['code'], $parsed['message'])
                && is_string($parsed['code']) && is_string($parsed['message'])) {
                throw KError::fromWire($parsed, $conn->status, $conn->request_id);
            }
            throw new KError(
                'K9O_INTERNAL_ERROR',
                sprintf('Upstream returned %d opening stream', $conn->status),
                ['url' => $url, 'status' => $conn->status],
                null, $conn->status, $conn->request_id
            );
        }
        return $conn;
    }

    /** @param list<string> $header_lines */
    private function start_curl(string $url, array $header_lines): void
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_HTTPGET => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => $header_lines,
            CURLOPT_CONNECTTIMEOUT => (int) max(1, ceil($this->idle_sec)),
            CURLOPT_TCP_KEEPALIVE => 1,
            CURLOPT_HEADERFUNCTION => function ($c, string $line): int {
                if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $m) === 1) {
                    $this->status = (int) $m[1];
                } elseif (stripos($line, 'x-k9o-request-id:') === 0) {
                    $this->request_id = trim(substr($line, 17));
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => function ($c, string $data): int {
                $this->buffer .= $data;
                $this->last_byte = microtime(true);
                return strlen($data);
            },
        ]);
        $this->handle = $ch;
        $this->multi = curl_multi_init();
        curl_multi_add_handle($this->multi, $ch);
        // Wait for the status line and headers; a transport failure before them is thrown here.
        $started = microtime(true);
        while ($this->status === 0) {
            $this->pump();
            if ($this->status !== 0) {
                break;
            }
            if ($this->done) {
                $err = curl_error($ch);
                $this->close();
                throw self::unavailable($url, $err !== '' ? $err : 'connection closed before a response');
            }
            if (microtime(true) - $started > max($this->idle_sec, 1.0) + 5.0) {
                $this->close();
                throw self::unavailable($url, 'timed out waiting for a response');
            }
        }
    }

    /** Drive the transfer once and wait briefly for activity. */
    private function pump(): void
    {
        if ($this->done || $this->multi === null) {
            return;
        }
        do {
            $status = curl_multi_exec($this->multi, $running);
        } while ($status === CURLM_CALL_MULTI_PERFORM);
        if ($running === 0) {
            $this->done = true;
            return;
        }
        if ($this->buffer === '' && $this->status !== 0) {
            curl_multi_select($this->multi, 0.2);
        } elseif ($this->status === 0) {
            curl_multi_select($this->multi, 0.2);
        }
    }

    /**
     * The next bytes of the body (never empty), `null` when the server ended the stream, or `false` when no byte
     * arrived for the idle limit.
     *
     * @throws KError when the transfer fails mid-stream
     */
    public function read(): string|false|null
    {
        while (true) {
            if ($this->buffer !== '') {
                $out = $this->buffer;
                $this->buffer = '';
                return $out;
            }
            if ($this->done) {
                if ($this->handle !== null) {
                    $errno = curl_errno($this->handle);
                    if ($errno !== 0) {
                        throw self::unavailable((string) $this->url, curl_error($this->handle));
                    }
                }
                return null;
            }
            $this->pump();
            if ($this->buffer === '' && !$this->done && microtime(true) - $this->last_byte >= $this->idle_sec) {
                return false;
            }
        }
    }

    public function close(): void
    {
        if ($this->multi !== null && $this->handle !== null) {
            curl_multi_remove_handle($this->multi, $this->handle);
        }
        if ($this->multi !== null) {
            curl_multi_close($this->multi);
        }
        $this->multi = null;
        $this->handle = null;
        $this->done = true;
    }

    private static function unavailable(string $url, string $why): KError
    {
        return new KError(
            'K9O_UPSTREAM_UNAVAILABLE',
            sprintf('Network error reaching %s: %s', $url, $why),
            ['url' => $url],
            'Check connectivity to the gateway; retry with backoff if transient.'
        );
    }
}
