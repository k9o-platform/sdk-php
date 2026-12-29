<?php

declare(strict_types=1);

namespace K9o;

/**
 * client->storage->* — per-project logical buckets and the objects in them, against
 * `/@<slug>/storage/buckets...`. Flat methods; `from($bucket)` returns a StorageBucketHandle for object operations.
 *
 * Bucket names are logical (the platform resolves them to a physical store). Signed URLs need an explicit
 * `expiresIn` (1..604800 seconds, no default). Not offered, by design: signed PUT upload URLs (the gateway has
 * no route), copy, and image transforms.
 *
 * Option arrays use camelCase names, sent under the gateway's snake_case names (any other key is refused): public, fileSizeLimit,
 * allowedMimeTypes, versioning, deleteAfterDays, byosBindingId. An unknown key is refused client-side.
 */
final class Storage
{
    private const BUCKET_FIELDS = [
        'public' => 'public',
        'fileSizeLimit' => 'file_size_limit',
        'allowedMimeTypes' => 'allowed_mime_types',
        'versioning' => 'versioning',
        'deleteAfterDays' => 'delete_after_days',
        'byosBindingId' => 'byos_binding_id',
    ];

    public function __construct(private readonly HttpClientConfig $config) {}

    /** @internal */
    public static function bucketsPath(HttpClientConfig $config, ?string $bucket = null, string $suffix = ''): string
    {
        $slug = Studio::requireProjectSlug($config, 'storage');
        $sub = 'storage/buckets';
        if ($bucket !== null) {
            if ($bucket === '') {
                throw new KError('K9O_INVALID_FIELD_VALUE', 'bucket name must not be empty', ['field' => 'bucket', 'reason' => 'empty']);
            }
            if ($bucket === '.' || $bucket === '..') {
                throw new KError('K9O_INVALID_FIELD_VALUE', 'bucket name must not be a dot segment', ['field' => 'bucket', 'reason' => 'dot_segment']);
            }
            $sub .= '/' . rawurlencode($bucket);
        }
        return UrlGrammar::projectPath($slug, $sub . $suffix);
    }

    /** GET /@<slug>/storage/buckets */
    public function listBuckets(): Envelope
    {
        return HttpTransport::request($this->config, 'GET', self::bucketsPath($this->config));
    }

    /** GET .../buckets/<name> */
    public function getBucket(string $name): Envelope
    {
        return HttpTransport::request($this->config, 'GET', self::bucketsPath($this->config, $name));
    }

    /**
     * POST .../buckets. A name outside 3..63 lowercase letters, digits and hyphens is refused by the server
     * (K9O_INVALID_BUCKET_NAME).
     *
     * @param array<string, mixed> $opts
     */
    public function createBucket(string $name, array $opts = []): Envelope
    {
        $path = self::bucketsPath($this->config);
        return HttpTransport::request($this->config, 'POST', $path, ['name' => $name] + $this->wire($opts));
    }

    /**
     * PATCH .../buckets/<name>
     *
     * @param array<string, mixed> $patch
     */
    public function updateBucket(string $name, array $patch): Envelope
    {
        $path = self::bucketsPath($this->config, $name);
        $body = $this->wire($patch);
        return HttpTransport::request($this->config, 'PATCH', $path, $body === [] ? new \stdClass() : $body);
    }

    /**
     * DELETE .../buckets/<name>. A bucket that still holds objects is refused (409 K9O_STATE_CONFLICT, reason
     * bucket_not_empty): delete its objects first. Deleting an empty bucket also deletes the function triggers
     * on it; `triggers_dropped` says how many.
     */
    public function deleteBucket(string $name): Envelope
    {
        return HttpTransport::request($this->config, 'DELETE', self::bucketsPath($this->config, $name), null, []);
    }

    /** A handle on one bucket for object operations: `$client->storage->from('avatars')->upload(...)`. */
    public function from(string $bucket): StorageBucketHandle
    {
        return new StorageBucketHandle($this->config, $bucket);
    }

    /**
     * @param array<string, mixed> $opts
     * @return array<string, mixed>
     */
    private function wire(array $opts): array
    {
        $out = [];
        foreach ($opts as $k => $v) {
            if (!is_string($k) || !isset(self::BUCKET_FIELDS[$k])) {
                throw new KError('K9O_INVALID_FIELD_VALUE', sprintf('unknown bucket option "%s"', (string) $k),
                    ['field' => (string) $k, 'reason' => 'unknown_option']);
            }
            $out[self::BUCKET_FIELDS[$k]] = $v;
        }
        return $out;
    }
}
