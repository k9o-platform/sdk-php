<?php

declare(strict_types=1);

namespace K9o;

/** Object operations on one bucket: `$client->storage->from('avatars')`. */
final class StorageBucketHandle
{
    public const MAX_EXPIRES_IN = 604800;

    public function __construct(private readonly HttpClientConfig $config, private readonly string $bucket) {}

    /**
     * Upload an object: `POST .../buckets/<bucket>/objects` (multipart/form-data: parts `file`, `path`, optional
     * `contentType`, `upsert`, `metadata`). Bytes are sent as given (a PHP string is bytes; a stream resource is
     * read to its end). The path is not rewritten (the server decides what `..` or a leading `/` means).
     *
     * @param string|resource $data
     * @param array{contentType?: string, upsert?: bool, metadata?: array<string, string>} $opts
     */
    public function upload(string $path, mixed $data, array $opts = []): Envelope
    {
        Options::check($opts, ['contentType', 'upsert', 'metadata'], 'storage upload option');
        $this->requirePath($path);
        $urlPath = Storage::bucketsPath($this->config, $this->bucket, '/objects');
        if (is_resource($data)) {
            $data = (string) stream_get_contents($data);
        } elseif (!is_string($data)) {
            throw new KError('K9O_INVALID_FIELD_VALUE', 'upload data must be a string or a stream resource', ['field' => 'data', 'reason' => 'type']);
        }
        $contentType = $opts['contentType'] ?? null;
        $boundary = '----k9o' . bin2hex(random_bytes(16));
        $filename = str_replace(['"', "\r", "\n", '\\'], '_', ($base = basename($path)) === '' ? 'file' : $base);

        $body = '';
        $part = static function (string $name, string $value, string $extra = '') use (&$body, $boundary): void {
            $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"$name\"$extra\r\n\r\n$value\r\n";
        };
        $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"file\"; filename=\"$filename\"\r\n"
            . 'Content-Type: ' . ($contentType ?? 'application/octet-stream') . "\r\n\r\n" . $data . "\r\n";
        $part('path', $path);
        if ($contentType !== null) $part('content_type', $contentType);
        $part('upsert', ($opts['upsert'] ?? false) === true ? 'true' : 'false');
        if (isset($opts['metadata'])) $part('metadata', json_encode((object) $opts['metadata']));
        $body .= "--$boundary--\r\n";

        return HttpTransport::request($this->config, 'POST', $urlPath, new RawBody($body, 'multipart/form-data; boundary=' . $boundary));
    }

    /**
     * A pre-authenticated GET URL for one object: `POST .../objects/sign`. `expiresIn` is REQUIRED (integer
     * seconds, 1..604800); there is no default. Refused client-side (K9O_INVALID_FIELD_VALUE) before any request.
     *
     * @param mixed $expiresIn
     */
    public function createSignedUrl(string $path, mixed $expiresIn, ?bool $download = null): Envelope
    {
        $this->requirePath($path);
        if (!is_int($expiresIn) || $expiresIn < 1 || $expiresIn > self::MAX_EXPIRES_IN) {
            throw new KError(
                'K9O_INVALID_FIELD_VALUE',
                sprintf('expiresIn is required and must be an integer from 1 to %d seconds', self::MAX_EXPIRES_IN),
                ['field' => 'expiresIn', 'reason' => 'out_of_range'],
                'Pass an explicit expiresIn; signed URLs have no default lifetime.'
            );
        }
        $body = ['path' => $path, 'expires_in' => $expiresIn];
        if ($download !== null) $body['download'] = $download;
        return HttpTransport::request($this->config, 'POST', Storage::bucketsPath($this->config, $this->bucket, '/objects/sign'), $body);
    }

    /** List objects, optionally under a prefix: `GET .../objects?prefix=`. */
    public function list(?string $prefix = null): Envelope
    {
        return HttpTransport::request($this->config, 'GET', Storage::bucketsPath($this->config, $this->bucket, '/objects'), null,
            $prefix !== null ? ['prefix' => $prefix] : []);
    }

    /** Delete one object: `DELETE .../objects?path=`. */
    public function remove(string $path): Envelope
    {
        $this->requirePath($path);
        return HttpTransport::request($this->config, 'DELETE', Storage::bucketsPath($this->config, $this->bucket, '/objects'), null, ['path' => $path]);
    }

    private function requirePath(string $path): void
    {
        if ($path === '') {
            throw new KError('K9O_INVALID_FIELD_VALUE', 'object path must not be empty', ['field' => 'path', 'reason' => 'empty']);
        }
    }
}
