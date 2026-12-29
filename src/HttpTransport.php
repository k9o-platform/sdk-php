<?php

declare(strict_types=1);

namespace K9o;

/**
 * HTTP transport using ext-curl (no Guzzle/external HTTP client dep).
 */
final class HttpTransport
{
    /** Seconds to wait for a whole response, and to connect, as in the Python SDK (120 s read, 10 s connect). */
    private const TIMEOUT_SECONDS = 120;
    private const CONNECT_TIMEOUT_SECONDS = 10;
    private const RETRYABLE_METHODS = ['GET', 'HEAD', 'OPTIONS', 'DELETE'];

    /** @internal A run id as a path segment: nothing in it can move the route. */
    public const RUN_ID = '/^[A-Za-z0-9_-]{1,128}$/D';

    private function __construct() {}

    /** @internal Seconds from a `Retry-After` header: a whole number of seconds or an HTTP date. Null when unreadable. */
    public static function parseRetryAfter(?string $value): ?int
    {
        if ($value === null) {
            return null;
        }
        $value = trim($value);
        if (ctype_digit($value)) {
            return (int) $value;
        }
        $at = \DateTimeImmutable::createFromFormat('D, d M Y H:i:s \G\M\T', $value, new \DateTimeZone('UTC'));
        return $at === false ? null : max(0, $at->getTimestamp() - time());
    }

    /**
     * The run a 202 names in the platform's `K9O-Run` header, or null: a 202 without it is the extension's own answer.
     * The default transport reports the header as `runId`; a custom one may do the same, or return its `headers`.
     *
     * @param array<string, mixed> $res
     */
    private static function platformRun(array $res, string $url): ?PlatformRun
    {
        if ((int) $res['status'] !== 202) {
            return null;
        }
        $runId = $res['runId'] ?? null;
        if ($runId === null && is_array($res['headers'] ?? null)) {
            foreach ($res['headers'] as $name => $value) {
                if (is_string($name) && strtolower($name) === 'k9o-run') {
                    $runId = $value;
                    break;
                }
            }
        }
        if ($runId === null) {
            return null;
        }
        if (!is_string($runId) || preg_match(self::RUN_ID, $runId) !== 1) {
            throw new KError(
                'K9O_INTERNAL_ERROR',
                sprintf('The answer from %s names a run id that is not one', self::loggedUrl($url)),
                ['url' => self::loggedUrl($url), 'status' => 202],
                null, 202, $res['requestId'] ?? null
            );
        }
        $retryAfter = $res['retryAfter'] ?? null;
        return new PlatformRun($runId, self::parseRetryAfter(is_string($retryAfter) ? $retryAfter : null), $url);
    }

    /** @internal One request, no retry, every redirect refused: the status reads of an extension's runs. */
    public static function single(HttpClientConfig $config, string $method, string $path, mixed $body = null): Envelope
    {
        return self::requestOnce($config, $method, $path, $body, refuseRedirects: true);
    }

    /** A URL as errors name it: never the query or the fragment, which can carry personal data or tokens. */
    public static function loggedUrl(string $url): string
    {
        return substr($url, 0, strcspn($url, '?#'));
    }

    /** A transport error's text, with the query of any URL it quotes removed. */
    public static function causeText(string $why): string
    {
        return (string) preg_replace('/\?[^\s"\'<>)\]]+/', '', $why);
    }

    /**
     * Issue a request with retry on transient failures. Idempotent methods
     * are retried with backoff per `$config->retryConfig`;
     * semantic / non-idempotent failures throw immediately.
     *
     * @param array<string, string> $query
     * @param array<string, string> $headers extra per-request headers (e.g. the
     *     `X-K9O-Reveal-Challenge` header on `vault.secrets.reveal`), merged
     *     after the standard project/org/auth headers.
     * @param string|null $origin send to this origin instead of the client's regional base. Only the end-user
     *     credential flows set it, after the rule in `Locate`.
     * @param bool $homeRedirect for a route that answers only at the project's home region and sends a `308` to that
     *     region's host elsewhere: the one `308` is followed, with the credential, only to a regional gateway host of
     *     the same organization over https for the same path and query. Any other redirect throws `K9O_REDIRECT_REFUSED`.
     * @param \Closure|null $onRun set by the extension function calls: when the platform moves the call to a run, it is
     *     called with the `PlatformRun` and gives the answer the run ends with. The call is not sent again for anything that
     *     goes wrong after that.
     */
    public static function request(
        HttpClientConfig $config,
        string $method,
        string $path,
        mixed $body = null,
        array $query = [],
        #[\SensitiveParameter] array $headers = [],
        bool $anonymous = false,
        ?string $origin = null,
        bool $homeRedirect = false,
        bool $refuseRedirects = false,
        ?\Closure $onRun = null
    ): Envelope {
        $followed = false;
        $moved = null;
        $envelope = self::retry(
            function () use ($config, $method, $path, $body, $query, $headers, $anonymous, $origin, $homeRedirect, $refuseRedirects, &$followed, $onRun, &$moved): Envelope {
                return self::requestOnce($config, $method, $path, $body, $query, $headers, $anonymous, $origin, $homeRedirect, $refuseRedirects, $followed, $onRun !== null, $moved);
            },
            $method,
            $config->retryConfig ?? RetryConfig::default()
        );
        // Outside the retries: nothing met while waiting for the run can send the call again.
        return $moved === null ? $envelope : $onRun($moved);
    }

    /**
     * Run an attempt callable with retry-with-backoff. Extracted so the
     * retry policy is unit-testable without a live HTTP round-trip.
     *
     * @param callable():Envelope $attempt
     */
    public static function retry(callable $attempt, string $method, RetryConfig $config): Envelope
    {
        $last = null;
        for ($i = 0; $i <= $config->maxRetries; $i++) {
            try {
                return $attempt();
            } catch (KError $e) {
                $last = $e;
                if ($i === $config->maxRetries || !self::isRetryable($e, $method)) {
                    throw $e;
                }
                $delay = self::computeDelayMs($config, $i);
                if ($delay > 0) {
                    usleep($delay * 1000);
                }
            }
        }
        throw $last; // unreachable: loop returns or throws
    }

    public static function isRetryable(KError $e, string $method): bool
    {
        if (!in_array(strtoupper($method), self::RETRYABLE_METHODS, true)) {
            return false;
        }
        // The key service refused the call: sending it again can't change that.
        if (($e->context['reason'] ?? null) === 'kibo_rejected') {
            return false;
        }
        if ($e->code === 'K9O_UPSTREAM_UNAVAILABLE') {
            return true;
        }
        return in_array($e->status, [502, 503, 504, 429], true);
    }

    public static function computeDelayMs(RetryConfig $c, int $attempt): int
    {
        if ($c->backoff === 'none') {
            return 0;
        }
        $base = $c->backoff === 'linear'
            ? $c->initialDelayMs * ($attempt + 1)
            : $c->initialDelayMs * (2 ** $attempt);
        $capped = min($base, $c->maxDelayMs);
        $jitter = $capped * 0.25 * (mt_rand() / mt_getrandmax() * 2 - 1);
        return (int) max(0, (int) ($capped + $jitter));
    }

    /**
     * Single-attempt request. `request` wraps this in retry-with-backoff.
     *
     * @param array<string, string> $query
     * @param array<string, string> $extraHeaders
     */
    private static function requestOnce(
        HttpClientConfig $config,
        string $method,
        string $path,
        mixed $body = null,
        array $query = [],
        #[\SensitiveParameter] array $extraHeaders = [],
        bool $anonymous = false,
        ?string $origin = null,
        bool $homeRedirect = false,
        bool $refuseRedirects = false,
        bool &$followed = false,
        bool $followsRuns = false,
        ?PlatformRun &$moved = null
    ): Envelope {
        $url = Region::requestUrl($config, $path, $origin);
        if (!empty($query)) {
            $url .= '?' . http_build_query($query);
        }

        $headers = ['accept: application/json'];
        foreach ($config->defaultHeaders as $k => $v) {
            if ($anonymous && in_array(strtolower($k), ['authorization', 'cookie'], true)) {
                continue;
            }
            $headers[] = $k . ': ' . $v;
        }
        if ($config->projectSlug !== null) {
            $headers[] = 'x-k9o-project-slug: ' . $config->projectSlug;
        }
        if ($config->orgSlug !== null) {
            $headers[] = 'x-k9o-org-slug: ' . $config->orgSlug;
        }
        if ($config->apiKey !== null && !$anonymous) {
            $headers[] = 'authorization: Bearer ' . $config->apiKey;
        }
        foreach ($extraHeaders as $k => $v) {
            $headers[] = $k . ': ' . $v;
        }

        // A RawBody (multipart upload) carries its own content-type, boundary included; everything else is JSON.
        if ($body instanceof RawBody) {
            $headers[] = 'content-type: ' . $body->contentType;
            $payload = $body->content;
        } else {
            if ($body !== null) {
                $headers[] = 'content-type: application/json';
            }
            $payload = $body !== null ? json_encode($body) : null;
        }
        $answered = $url;
        $exchange = static function (string $m, string $u, #[\SensitiveParameter] array $h, ?string $b) use ($config, &$answered): array {
            $answered = $u;
            return self::send($config, $m, $u, $h, $b);
        };
        $sendTo = static fn (string $to): array => $refuseRedirects ? InsecureHttp::sendRefusing(
                static fn (string $m, string $u, #[\SensitiveParameter] array $h, ?string $b): array => self::send($config, $m, $u, $h, $b),
                strtoupper($method), $to, $headers, $payload
            ) : ($homeRedirect
            ? InsecureHttp::sendHomeRegion(
                $exchange,
                strtoupper($method), $to, $headers, $payload
            )
            : self::sendFollowed($config, strtoupper($method), $to, $headers, $payload));
        $res = $sendTo($url);
        $again = Region::followRefusal($config, $res['status'], (string) $res['body'], $method, $url, $path, $headers, $followed, $origin === null, $answered);
        if ($again !== null) {
            $url = $again;
            $res = $sendTo($url);
        }
        if ($res['error'] !== '') {
            throw new KError(
                'K9O_UPSTREAM_UNAVAILABLE',
                sprintf('Network error reaching %s: %s', self::loggedUrl($url), self::causeText($res['error'])),
                ['url' => self::loggedUrl($url)],
                'Check connectivity to the gateway; retry with backoff if transient.'
            );
        }

        if ($followsRuns && ($moved = self::platformRun($res, $url)) !== null) {
            return new Envelope(null, new Meta());
        }
        return self::envelopeAnswer($res, $url);
    }

    /**
     * @internal The gateway's envelope in an answer, or the error it carries.
     *
     * @param array<string, mixed> $res
     */
    public static function envelopeAnswer(array $res, string $url): Envelope
    {
        $status = $res['status'];

        if ($status === 204) {
            return new Envelope(null, new Meta());
        }

        $parsed = json_decode((string) $res['body'], true);
        if (!is_array($parsed)) {
            throw new KError(
                'K9O_INTERNAL_ERROR',
                sprintf('Failed to parse JSON response from %s', self::loggedUrl($url)),
                ['url' => self::loggedUrl($url), 'status' => $status],
                null, $status, $res['requestId'] ?? null
            );
        }

        if ($status >= 200 && $status < 300) {
            if (!array_key_exists('data', $parsed) || !array_key_exists('meta', $parsed)) {
                throw new KError(
                    'K9O_INTERNAL_ERROR',
                    sprintf('Malformed envelope from %s: expected {data, meta}', self::loggedUrl($url)),
                    ['url' => self::loggedUrl($url), 'status' => $status],
                    null, $status
                );
            }
            return Envelope::fromWire($parsed);
        }

        if (isset($parsed['code']) && isset($parsed['message']) && is_string($parsed['code']) && is_string($parsed['message'])) {
            throw self::withRetryAfter(KError::fromWire($parsed, $status, $res['requestId'] ?? null), $res['retryAfter'] ?? null);
        }
        throw new KError(
            'K9O_INTERNAL_ERROR',
            sprintf('Upstream returned %d with non-KError body', $status),
            ['url' => self::loggedUrl($url), 'status' => $status],
            null, $status, $res['requestId'] ?? null
        );
    }

    private const PASSTHROUGH_ACCEPT = 'application/json, text/*;q=0.5, */*;q=0.1';

    /**
     * One call to a route whose answer is not the gateway's `{data, meta}` envelope: an extension's own route. Same
     * configuration, credential, headers and https rule as `request`; every redirect is refused and there is no retry.
     * Returns decoded JSON, the text of a `text/*` answer, the bytes of anything else, null for 204. A non-2xx answer
     * throws the gateway's KError. No error names the query. With `$onRun`, a call the platform moved to a run gives what
     * `$onRun` gives, called with the `PlatformRun`.
     *
     * @param array<string, string> $headers extra per-request headers
     */
    public static function passthrough(
        HttpClientConfig $config,
        string $method,
        string $path,
        string $query = '',
        ?string $payload = null,
        ?string $contentType = null,
        array $headers = [],
        ?\Closure $onRun = null
    ): mixed {
        $logged = Region::requestUrl($config, $path);
        $url = $query === '' ? $logged : $logged . '?' . $query;
        // Keyed by lower-case name, so a configured header never travels twice beside one the SDK sets.
        $byName = [];
        foreach ($config->defaultHeaders as $k => $v) {
            $byName[strtolower((string) $k)] = $k . ': ' . $v;
        }
        if ($config->projectSlug !== null) {
            $byName['x-k9o-project-slug'] = 'x-k9o-project-slug: ' . $config->projectSlug;
        }
        if ($config->orgSlug !== null) {
            $byName['x-k9o-org-slug'] = 'x-k9o-org-slug: ' . $config->orgSlug;
        }
        $byName['accept'] = 'accept: ' . self::PASSTHROUGH_ACCEPT;
        foreach ($headers as $k => $v) {
            $byName[strtolower($k)] = $k . ': ' . $v;
        }
        if ($contentType !== null) {
            $byName['content-type'] = 'content-type: ' . $contentType;
        }
        if ($config->apiKey !== null) {
            $byName['authorization'] = 'authorization: Bearer ' . $config->apiKey;
        }
        $res = InsecureHttp::sendRefusing(
            static fn (string $m, string $u, #[\SensitiveParameter] array $h, ?string $b): array => self::send($config, $m, $u, $h, $b),
            $method, $url, array_values($byName), $payload
        );
        if (($res['error'] ?? '') !== '') {
            throw new KError('K9O_UPSTREAM_UNAVAILABLE', sprintf('Network error reaching %s', $logged), ['url' => $logged],
                'Check connectivity to the gateway; retry with backoff if transient.');
        }
        $moved = $onRun === null ? null : self::platformRun($res, $logged);
        return $moved === null ? self::passthroughAnswer($res, $logged) : $onRun($moved);
    }

    /**
     * @internal An extension's own answer: its JSON, text or bytes, or the error it carries.
     *
     * @param array<string, mixed> $res
     */
    public static function passthroughAnswer(array $res, string $url): mixed
    {
        $logged = self::loggedUrl($url);
        $status = (int) $res['status'];
        $requestId = $res['requestId'] ?? null;
        if ($status < 200 || $status >= 300) {
            $parsed = json_decode((string) $res['body'], true);
            if (is_array($parsed) && is_string($parsed['code'] ?? null) && is_string($parsed['message'] ?? null)) {
                throw self::withRetryAfter(KError::fromWire($parsed, $status, $requestId), $res['retryAfter'] ?? null);
            }
            throw new KError('K9O_INTERNAL_ERROR', sprintf('Upstream returned %d', $status), ['url' => $logged, 'status' => $status], null, $status, $requestId);
        }
        if ($status === 204) {
            return null;
        }
        $kind = strtolower((string) ($res['contentType'] ?? ''));
        if (str_contains($kind, 'json')) {
            $decoded = json_decode((string) $res['body'], true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                throw new KError('K9O_INTERNAL_ERROR', sprintf('The answer from %s says it is JSON and is not', $logged), ['url' => $logged, 'status' => $status], null, $status, $requestId);
            }
            return $decoded;
        }
        return (string) $res['body'];
    }

    /** Fill `retryAfterSec` from a `Retry-After` header (seconds) when the error body did not carry one. */
    private static function withRetryAfter(KError $e, ?string $header): KError
    {
        if ($e->retryAfterSec === null && $header !== null && ctype_digit($header)) {
            $e->retryAfterSec = (float) $header;
        }
        return $e;
    }

    /**
     * A request whose successful answer is a file, not a JSON envelope. Returns the bytes and the content type the
     * server sent (`application/octet-stream` when it sent none). A non-2xx answer is thrown as a KError.
     *
     * @param array<string, string> $query
     */
    public static function download(HttpClientConfig $config, string $path, array $query = []): RawBody
    {
        $url = Region::requestUrl($config, $path);
        if (!empty($query)) {
            $url .= '?' . http_build_query($query);
        }
        $headers = ['accept: */*'];
        foreach ($config->defaultHeaders as $k => $v) {
            $headers[] = $k . ': ' . $v;
        }
        if ($config->projectSlug !== null) {
            $headers[] = 'x-k9o-project-slug: ' . $config->projectSlug;
        }
        if ($config->orgSlug !== null) {
            $headers[] = 'x-k9o-org-slug: ' . $config->orgSlug;
        }
        if ($config->apiKey !== null) {
            $headers[] = 'authorization: Bearer ' . $config->apiKey;
        }
        $res = self::sendFollowed($config, 'GET', $url, $headers, null);
        $followed = false;
        $again = Region::followRefusal($config, $res['status'], (string) $res['body'], 'GET', $url, $path, $headers, $followed);
        if ($again !== null) {
            $url = $again;
            $res = self::sendFollowed($config, 'GET', $url, $headers, null);
        }
        if ($res['error'] !== '') {
            throw new KError('K9O_UPSTREAM_UNAVAILABLE', sprintf('Network error reaching %s: %s', self::loggedUrl($url), self::causeText($res['error'])), ['url' => self::loggedUrl($url)],
                'Check connectivity to the gateway; retry with backoff if transient.');
        }
        if ($res['status'] < 200 || $res['status'] >= 300) {
            $parsed = json_decode($res['body'], true);
            if (is_array($parsed) && is_string($parsed['code'] ?? null) && is_string($parsed['message'] ?? null)) {
                throw self::withRetryAfter(KError::fromWire($parsed, $res['status'], $res['requestId'] ?? null), $res['retryAfter'] ?? null);
            }
            throw new KError('K9O_INTERNAL_ERROR', sprintf('Upstream returned %d with non-KError body', $res['status']), ['url' => self::loggedUrl($url), 'status' => $res['status']], null, $res['status'], $res['requestId'] ?? null);
        }
        $ct = $res['contentType'] ?? null;
        return new RawBody($res['body'], is_string($ct) && $ct !== '' ? $ct : 'application/octet-stream');
    }

    /**
     * One request, following redirects under the plain-http policy (`InsecureHttp::sendFollowing`): 301/302/303/307/308
     * with an http(s) Location, at most 5 hops, never https to http, and a redirect to another origin is refused (reason
     * cross_origin) while a same-origin one keeps the credentials. The one exception is a presigned read
     * (`InsecureHttp::isPresignedReadPath` on the URL's path): its one hop to the object store is followed as a GET with
     * no body and only the allow-listed headers. `$strict` is for a fetch that ignores the opt-in.
     *
     * @param list<string> $headerLines
     * @return array{status:int, body:string, location:?string, error:string, contentType?:?string, retryAfter?:?string, requestId?:?string, runId?:?string}
     * @throws KError K9O_REDIRECT_REFUSED
     */
    public static function sendFollowed(HttpClientConfig $config, string $method, string $url, #[\SensitiveParameter] array $headerLines, ?string $body, bool $strict = false): array
    {
        // The path and query after the scheme and authority; the query is ignored by the path test.
        $path = (string) preg_replace('#^[a-zA-Z][a-zA-Z0-9+.-]*://[^/?\#]*#', '', $url);
        $presigned = !$strict && InsecureHttp::isPresignedReadPath($path);
        return InsecureHttp::sendFollowing(
            static fn (string $m, string $u, #[\SensitiveParameter] array $h, ?string $b): array => self::send($config, $m, $u, $h, $b),
            $strict ? false : $config->allowInsecureHttp,
            $method,
            $url,
            $headerLines,
            $body,
            $presigned
        );
    }

    /**
     * One HTTP exchange, never following redirects (a credential must not be replayed to a redirect target).
     * Uses `$config->transport` when set, else ext-curl.
     *
     * @param list<string> $headerLines
     * `contentType`, `retryAfter`, `requestId` and `runId` (the response header values) are optional keys.
     *
     * @return array{status:int, body:string, location:?string, error:string, contentType?:?string, retryAfter?:?string, requestId?:?string, runId?:?string}
     */
    public static function send(HttpClientConfig $config, string $method, string $url, #[\SensitiveParameter] array $headerLines, ?string $body): array
    {
        if ($config->transport !== null) {
            $res = ($config->transport)($method, $url, $headerLines, $body);
            foreach (['request_id', 'content_type', 'retry_after'] as $old) {
                if (is_array($res) && array_key_exists($old, $res)) {
                    throw new KError('K9O_INVALID_FIELD_VALUE', 'the transport answered the old key ' . $old . '; use requestId, contentType or retryAfter', ['field' => $old, 'reason' => 'unknown_option']);
                }
            }
            // A custom transport may name the id as `requestId` or return its response `headers` (any case).
            if (!isset($res['requestId']) && isset($res['headers']) && is_array($res['headers'])) {
                foreach ($res['headers'] as $name => $value) {
                    if (is_string($name) && strtolower($name) === 'x-k9o-request-id' && is_string($value)) {
                        $res['requestId'] = trim($value);
                        break;
                    }
                }
            }
            return $res;
        }
        $location = null;
        $retryAfter = null;
        $requestId = null;
        $runId = null;
        $ch = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT_SECONDS,
            CURLOPT_HEADERFUNCTION => static function ($c, string $line) use (&$location, &$retryAfter, &$requestId, &$runId): int {
                if (stripos($line, 'location:') === 0) {
                    $location = trim(substr($line, 9));
                } elseif (stripos($line, 'retry-after:') === 0) {
                    $retryAfter = trim(substr($line, 12));
                } elseif (stripos($line, 'x-k9o-request-id:') === 0) {
                    $requestId = trim(substr($line, 17));
                } elseif (stripos($line, 'k9o-run:') === 0) {
                    // Two of them are joined, so neither is taken for the run id.
                    $runId = ($runId === null ? '' : $runId . ', ') . trim(substr($line, 8));
                }
                return strlen($line);
            },
        ];
        if ($method === 'HEAD') {
            $opts[CURLOPT_NOBODY] = true;
        } else {
            $opts[CURLOPT_CUSTOMREQUEST] = $method;
        }
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $opts);
        $out = curl_exec($ch);
        $err = curl_error($ch);
        return [
            'status' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE),
            'body' => is_string($out) ? $out : '',
            'location' => $location,
            'error' => ($out === false && $err === '') ? 'request failed' : $err,
            'contentType' => ($ct = curl_getinfo($ch, CURLINFO_CONTENT_TYPE)) === false || $ct === null ? null : (string) $ct,
            'retryAfter' => $retryAfter,
            'requestId' => $requestId,
            'runId' => $runId,
        ];
    }

    /**
     * One request whose successful answer is a long file: the answer is handed back as a generator of chunks, never held
     * whole. No retry, no redirect (any 3xx is refused), no total or read time limit; only the connect time is limited.
     * A non-2xx answer is read (it is small) and thrown as the gateway's KError, before the first byte of the file.
     * With a custom `transport` closure the answer it returns is cut into 64 KiB chunks; the closure may return the
     * response `headers` (any case) for the headers read here.
     *
     * @param array<string, string> $headers extra per-request headers
     * @return array{status:int, headers:array<string,string>, chunks:\Generator<int, string>} header names in lower case
     */
    public static function openStream(
        HttpClientConfig $config,
        string $method,
        string $path,
        string $accept,
        #[\SensitiveParameter] array $headers = []
    ): array {
        $url = Region::requestUrl($config, $path);
        $lines = ['accept: ' . $accept];
        foreach ($config->defaultHeaders as $k => $v) {
            $lines[] = $k . ': ' . $v;
        }
        if ($config->projectSlug !== null) {
            $lines[] = 'x-k9o-project-slug: ' . $config->projectSlug;
        }
        if ($config->orgSlug !== null) {
            $lines[] = 'x-k9o-org-slug: ' . $config->orgSlug;
        }
        if ($config->apiKey !== null) {
            $lines[] = 'authorization: Bearer ' . $config->apiKey;
        }
        foreach ($headers as $k => $v) {
            $lines[] = $k . ': ' . $v;
        }
        $method = strtoupper($method);
        $logged = self::loggedUrl($url);
        $unavailable = static fn (string $why): KError => new KError(
            'K9O_UPSTREAM_UNAVAILABLE',
            sprintf('Network error reaching %s: %s', $logged, self::causeText($why)),
            ['url' => $logged],
            'Check connectivity to the gateway; start a new download.'
        );

        if ($config->transport !== null) {
            $res = self::send($config, $method, $url, $lines, null);
            if ($res['error'] !== '') {
                throw $unavailable($res['error']);
            }
            $status = $res['status'];
            $seen = [];
            foreach (is_array($res['headers'] ?? null) ? $res['headers'] : [] as $name => $value) {
                if (is_string($name) && is_string($value)) {
                    $seen[strtolower($name)] = trim($value);
                }
            }
            if (is_string($res['retryAfter'] ?? null)) {
                $seen['retry-after'] ??= $res['retryAfter'];
            }
            if (is_string($res['requestId'] ?? null)) {
                $seen['x-k9o-request-id'] ??= $res['requestId'];
            }
            $text = (string) $res['body'];
            if ($status >= 200 && $status < 300) {
                return ['status' => $status, 'headers' => $seen, 'chunks' => (static function () use ($text): \Generator {
                    for ($at = 0, $n = strlen($text); $at < $n; $at += 65536) {
                        yield substr($text, $at, 65536);
                    }
                })()];
            }
            throw self::streamFailure($status, $text, $seen, $logged);
        }

        $seen = [];
        $headersDone = false;
        $status = 0;
        /** @var list<string> $queue */
        $queue = [];
        $ch = curl_init($url);
        $mh = curl_multi_init();
        $guard = new class($mh, $ch) {
            public function __construct(private \CurlMultiHandle $mh, private \CurlHandle $ch) {}
            public function __destruct()
            {
                curl_multi_remove_handle($this->mh, $this->ch);
                curl_multi_close($this->mh);
            }
        };
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT_SECONDS,
            CURLOPT_HEADERFUNCTION => static function ($c, string $line) use (&$seen, &$headersDone, &$status): int {
                if (stripos($line, 'HTTP/') === 0) {
                    $seen = [];
                    $headersDone = false;
                    $status = (int) (preg_split('/\s+/', trim($line))[1] ?? 0);
                } elseif (trim($line) === '') {
                    $headersDone = true;
                } elseif (($colon = strpos($line, ':')) !== false) {
                    $seen[strtolower(trim(substr($line, 0, $colon)))] = trim(substr($line, $colon + 1));
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($c, string $data) use (&$queue): int {
                $queue[] = $data;
                return strlen($data);
            },
        ]);
        curl_multi_add_handle($mh, $ch);
        $running = 1;
        $pump = static function () use ($mh, &$running, &$queue): void {
            if ($running === 0) {
                return;
            }
            curl_multi_exec($mh, $running);
            if ($running > 0 && $queue === []) {
                if (curl_multi_select($mh, 1.0) === -1) {
                    usleep(1000);
                }
            }
        };
        $failure = static function () use ($ch, $mh, &$running, $unavailable): ?KError {
            while (($info = curl_multi_info_read($mh)) !== false) {
                if ($info['result'] !== CURLE_OK) {
                    return $unavailable(curl_error($ch) !== '' ? curl_error($ch) : 'request failed');
                }
            }
            return null;
        };
        while (!$headersDone && $running > 0) {
            $pump();
        }
        if (!$headersDone) {
            throw $failure() ?? $unavailable('request failed');
        }
        if ($status < 200 || $status >= 300) {
            while ($running > 0) {
                $pump();
            }
            throw self::streamFailure($status, implode('', $queue), $seen, $logged);
        }
        return ['status' => $status, 'headers' => $seen, 'chunks' => (static function () use ($pump, &$queue, &$running, $failure, $guard): \Generator {
            while (true) {
                if ($queue !== []) {
                    $chunk = array_shift($queue);
                    if ($chunk !== '') {
                        yield $chunk;
                    }
                    continue;
                }
                if ($running === 0) {
                    break;
                }
                $pump();
            }
            // curl_multi_exec reports the end of the transfer; a transfer that broke is an error, not a short file.
            if (($e = $failure()) !== null) {
                throw $e;
            }
        })()];
    }

    /** @param array<string, string> $seen response headers, lower case */
    private static function streamFailure(int $status, string $text, array $seen, string $logged): KError
    {
        $requestId = $seen['x-k9o-request-id'] ?? null;
        if ($status >= 300 && $status < 400) {
            return new KError('K9O_REDIRECT_REFUSED', 'The gateway answered with a redirect; a download is not redirected.', ['url' => $logged, 'status' => $status, 'reason' => 'download_not_redirected'], null, $status, $requestId);
        }
        $parsed = json_decode($text, true);
        if (is_array($parsed) && is_string($parsed['code'] ?? null) && is_string($parsed['message'] ?? null)) {
            return self::withRetryAfter(KError::fromWire($parsed, $status, $requestId), $seen['retry-after'] ?? null);
        }
        return new KError('K9O_INTERNAL_ERROR', sprintf('Upstream returned %d with non-KError body', $status), ['url' => $logged, 'status' => $status], null, $status, $requestId);
    }

    /** The error an `event: error` carries: the gateway's error body, or a general one when that cannot be read. */
    private static function streamError(string $payload, ?string $requestId): KError
    {
        $wire = json_decode($payload, true);
        if (is_array($wire) && is_string($wire['code'] ?? null) && is_string($wire['message'] ?? null)) {
            // The answer's own status was a success, so the error has none.
            return KError::fromWire($wire, null, $requestId);
        }
        return new KError(
            'K9O_UPSTREAM_UNAVAILABLE',
            'The stream ended with an error the client could not read',
            [],
            'Discard the text received so far and call again.',
            null, $requestId
        );
    }

    /**
     * Open an SSE stream and yield decoded `data:` payloads as parsed
     * JSON. Used by Compute LLMs invokeStream + Realtime
     * subscribe SSE transport. The [DONE] sentinel
     * terminates the generator; non-2xx throws KError before yielding.
     * With `$complete`, only [DONE] ends the stream well: an `event: error`,
     * or an end without [DONE], throws KError.
     *
     * Per the PHP async-iteration idiom is Generator — caller
     * writes `foreach ($client->compute->llms->invokeStream(...) as $chunk)`.
     *
     * @param array<string, string> $query
     * @return \Generator<int, mixed>
     */
    public static function streamSse(
        HttpClientConfig $config,
        string $method,
        string $path,
        mixed $body = null,
        array $query = [],
        bool $complete = false
    ): \Generator {
        $url = Region::requestUrl($config, $path);
        if (!empty($query)) {
            $url .= '?' . http_build_query($query);
        }

        $headerLines = ['accept: text/event-stream'];
        foreach ($config->defaultHeaders as $k => $v) {
            $headerLines[] = $k . ': ' . $v;
        }
        if ($config->projectSlug !== null) {
            $headerLines[] = 'x-k9o-project-slug: ' . $config->projectSlug;
        }
        if ($config->orgSlug !== null) {
            $headerLines[] = 'x-k9o-org-slug: ' . $config->orgSlug;
        }
        if ($config->apiKey !== null) {
            $headerLines[] = 'authorization: Bearer ' . $config->apiKey;
        }
        if ($body !== null) {
            $headerLines[] = 'content-type: application/json';
        }

        $contextOpts = [
            'http' => [
                'method'  => strtoupper($method),
                'header'  => implode("\r\n", $headerLines),
                'ignore_errors' => true,  // so we can read the body on non-2xx
                'follow_location' => 0,   // never replay a credential to a redirect target
                'max_redirects' => 0,
                'timeout' => self::TIMEOUT_SECONDS,
            ],
        ];
        if ($body !== null) {
            $contextOpts['http']['content'] = json_encode($body);
        }
        $context = stream_context_create($contextOpts);

        $followed = false;
        while (true) {
            $status = null;
            $headerRequestId = null;
            if ($config->transport !== null) {
                $res = self::send($config, strtoupper($method), $url, $headerLines, $body !== null ? json_encode($body) : null);
                $headerRequestId = $res['requestId'] ?? null;
                $stream = $res['error'] === '' ? fopen('php://memory', 'w+b') : false;
                if ($stream !== false) {
                    fwrite($stream, $res['body']);
                    rewind($stream);
                    $status = $res['status'];
                }
            } else {
                $stream = @fopen($url, 'rb', false, $context);
            }
            if ($stream === false) {
                $err = error_get_last();
                throw new KError(
                    'K9O_UPSTREAM_UNAVAILABLE',
                    sprintf('Network error reaching %s: %s', self::loggedUrl($url), self::causeText($err['message'] ?? 'unknown')),
                    ['url' => self::loggedUrl($url)],
                    'Check connectivity to the gateway; retry with backoff if transient.'
                );
            }

            // Parse status from $http_response_header (set by fopen on success).
            $status = $status ?? 0;
            $meta = stream_get_meta_data($stream);
            if (isset($meta['wrapper_data']) && is_array($meta['wrapper_data']) && isset($meta['wrapper_data'][0])) {
                $statusLine = $meta['wrapper_data'][0];
                if (preg_match('#HTTP/\S+\s+(\d+)#', $statusLine, $m)) {
                    $status = (int) $m[1];
                }
                foreach ($meta['wrapper_data'] as $line) {
                    if (is_string($line) && stripos($line, 'x-k9o-request-id:') === 0) {
                        $headerRequestId = trim(substr($line, 17));
                    }
                }
            }

            if ($status < 200 || $status >= 300) {
                $errBody = stream_get_contents($stream);
                fclose($stream);
                $again = Region::followRefusal($config, $status, (string) $errBody, $method, $url, $path, $headerLines, $followed);
                if ($again !== null) {
                    $url = $again;
                    continue;
                }
                $parsed = json_decode((string) $errBody, true);
                if (is_array($parsed) && isset($parsed['code']) && isset($parsed['message'])
                    && is_string($parsed['code']) && is_string($parsed['message'])) {
                    throw KError::fromWire($parsed, $status, $headerRequestId ?? null);
                }
                throw new KError(
                    'K9O_INTERNAL_ERROR',
                    sprintf('Upstream returned %d opening stream', $status),
                    ['url' => self::loggedUrl($url), 'status' => $status],
                    null, $status, $headerRequestId ?? null
                );
            }
            break;
        }

        try {
            $dataLines = [];
            $failed = false;
            while (!feof($stream)) {
                $line = fgets($stream);
                if ($line === false) break;
                $line = rtrim($line, "\r\n");
                if ($line === '') {
                    if ($failed) throw self::streamError(implode("\n", $dataLines), $headerRequestId);
                    if (!empty($dataLines)) {
                        $payload = implode("\n", $dataLines);
                        $dataLines = [];
                        if ($payload === '[DONE]') return;
                        $decoded = json_decode($payload, true);
                        if (json_last_error() !== JSON_ERROR_NONE) {
                            throw new KError(
                                'K9O_INTERNAL_ERROR',
                                'failed to decode stream chunk: ' . json_last_error_msg()
                            );
                        }
                        yield $decoded;
                    }
                    continue;
                }
                if (str_starts_with($line, ':')) continue;
                if (str_starts_with($line, 'data:')) {
                    $rest = substr($line, 5);
                    if (str_starts_with($rest, ' ')) $rest = substr($rest, 1);
                    $dataLines[] = $rest;
                } elseif ($complete && str_starts_with($line, 'event:')) {
                    $failed = trim(substr($line, 6)) === 'error';
                }
            }
            if ($failed) throw self::streamError(implode("\n", $dataLines), $headerRequestId);
            if ($complete) {
                // An event without its blank line may be cut short: only the end marker is read from it.
                if ($dataLines === ['[DONE]']) return;
                throw new KError(
                    'K9O_UPSTREAM_UNAVAILABLE',
                    'The stream ended before the reply was complete',
                    [],
                    'Discard the text received so far and call again.',
                    null, $headerRequestId
                );
            }
            // Flush trailing event without boundary
            if (!empty($dataLines)) {
                $payload = implode("\n", $dataLines);
                if ($payload !== '[DONE]') {
                    $decoded = json_decode($payload, true);
                    if (json_last_error() === JSON_ERROR_NONE) yield $decoded;
                }
            }
        } finally {
            fclose($stream);
        }
    }
}

