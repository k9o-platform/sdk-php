<?php

declare(strict_types=1);

namespace K9o;

/**
 * User data streams namespace — $client->streams.
 *
 * Routes under /@<slug>/data-streams/user. Publish needs project admin; subscribe and replay need admin or auditor.
 * While the stream data plane is unavailable the gateway answers K9O_STREAM_UNAVAILABLE (503); a bad subject answers
 * K9O_STREAM_INVALID. Both throw KError.
 */
final class Streams
{
    /** Milliseconds to wait before reconnecting after the server closes a subscribe connection. */
    public static int $reconnectDelayMs = 250;

    public function __construct(private readonly HttpClientConfig $config) {}

    private function path(?string $streamSlug = null, ?string $suffix = null): string
    {
        if ($this->config->projectSlug === null || $this->config->projectSlug === '') {
            throw new KError('K9O_MISSING_PROJECT_CONTEXT', 'streams operations require projectSlug bound on the client');
        }
        $sub = 'data-streams/user';
        if ($streamSlug !== null) {
            $sub .= '/' . rawurlencode($streamSlug);
        }
        if ($suffix !== null) {
            $sub .= '/' . $suffix;
        }
        return UrlGrammar::projectPath($this->config->projectSlug, $sub);
    }

    /** POST /@<slug>/data-streams/user — `$maxBytes` is the storage ceiling; the slug is derived from `$displayName`. */
    public function create(string $displayName, int $maxBytes, ?int $retentionSeconds = null): Envelope
    {
        $body = ['display_name' => $displayName, 'max_bytes' => $maxBytes];
        if ($retentionSeconds !== null) {
            $body['retention_seconds'] = $retentionSeconds;
        }
        return HttpTransport::request($this->config, 'POST', $this->path(), $body);
    }

    /** GET /@<slug>/data-streams/user — the project's active user streams. */
    public function list(): Envelope
    {
        return HttpTransport::request($this->config, 'GET', $this->path());
    }

    /** GET /@<slug>/data-streams/user/<slug> */
    public function get(string $slug): Envelope
    {
        return HttpTransport::request($this->config, 'GET', $this->path($slug));
    }

    /** DELETE /@<slug>/data-streams/user/<slug> — retire the stream. */
    public function delete(string $slug): Envelope
    {
        return HttpTransport::request($this->config, 'DELETE', $this->path($slug));
    }

    /** POST .../<slug>/publish — `$data` is any JSON value; `$subject` is an optional dot-separated routing suffix. */
    public function publish(string $slug, mixed $data, ?string $subject = null): Envelope
    {
        $body = ['data' => $data];
        if ($subject !== null) {
            $body['subject'] = $subject;
        }
        return HttpTransport::request($this->config, 'POST', $this->path($slug, 'publish'), $body);
    }

    /** POST .../<slug>/replay — a bounded range of past events: data.events, data.next_cursor, data.has_more. */
    public function replay(string $slug, int|string|null $fromSequence = null, int|string|null $untilSequence = null, ?int $limit = null): Envelope
    {
        $body = [];
        if ($fromSequence !== null) {
            $body['from_sequence'] = $fromSequence;
        }
        if ($untilSequence !== null) {
            $body['until_sequence'] = $untilSequence;
        }
        if ($limit !== null) {
            $body['limit'] = $limit;
        }
        return HttpTransport::request($this->config, 'POST', $this->path($slug, 'replay'), $body === [] ? new \stdClass() : $body);
    }

    /**
     * GET .../<slug>/subscribe — tails live events `['sequence', 'subject', 'data', 'published_at']`. The gateway
     * bounds each connection and closes it; the generator reconnects from the last sequence it yielded. Stop by
     * leaving the foreach.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public function subscribe(string $slug, int|string|null $fromSequence = null): \Generator
    {
        $path = $this->path($slug, 'subscribe');
        $cursor = $fromSequence;
        while (true) {
            $query = $cursor === null ? [] : ['from_sequence' => (string) $cursor];
            foreach (HttpTransport::streamSse($this->config, 'GET', $path, null, $query) as $event) {
                if (is_array($event) && isset($event['sequence'])) {
                    $cursor = $event['sequence'];
                    yield $event;
                }
            }
            if (self::$reconnectDelayMs > 0) {
                usleep(self::$reconnectDelayMs * 1000);
            }
        }
    }
}
