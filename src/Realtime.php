<?php

declare(strict_types=1);

namespace K9o;

/**
 * Realtime Subscriptions namespace.
 *
 * Transport: SSE over GET /@<slug>/realtime/subscribe. The gateway serves no WebSocket upgrade. subscribe() returns
 * a Generator iterated via foreach; it resumes by `Last-Event-ID` across reconnects, and after an `event: resync`
 * frame it calls the caller's `on_resync` so current state can be re-read from the data plane. replay() is the
 * catch-up read, POST /@<slug>/realtime/replay.
 */
final class Realtime
{
    /** Milliseconds to wait before reconnecting when the server gives no `retry:` hint. */
    public static int $default_retry_ms = 1000;

    /** Longest wait between reconnect attempts, in milliseconds. */
    private const MAX_BACKOFF_MS = 30000;

    /** How many recent event ids are remembered to drop duplicates. */
    private const DEDUPE_LIMIT = 1024;

    public function __construct(private readonly HttpClientConfig $config) {}

    /**
     * Subscribe via SSE; yields event arrays `['topic', 'eventType', 'payload', 'occurredAt', 'eventId']` (the
     * gateway's spelling). Frames without a string `eventType` are skipped.
     *
     * The generator keeps the feed going on its own. When a connection ends (the gateway closes each one after at
     * most 300 seconds) or fails, it reconnects after the server's `retry:` delay with `Last-Event-ID` set to the
     * last `eventId` it saw. A 4xx answer is thrown once as a KError; a 5xx answer or a network failure is retried
     * with a capped exponential backoff (at most 30 seconds). Events the gateway resends on reconnect are dropped by
     * `eventId`. A connection that sends no byte (frame, comment or heartbeat) for 45 seconds is abandoned and
     * reopened. Delivery is at-least-once. Stop by leaving the foreach.
     *
     * An `event: resync` frame means the resume position is lost. It is not yielded: `on_resync` is called with
     * `['reason' => ..., 'action' => ...]` (re-read current state through the data API there) and the generator
     * continues on a fresh connection that sends no `Last-Event-ID`.
     *
     * Options: `on_resync` (callable), `idle_timeout_ms` (int, default 45000).
     *
     * @param array<string, mixed>|null $filter
     * @param array{on_resync?: callable(array<string, mixed>): mixed, idle_timeout_ms?: int} $options
     * @return \Generator<int, array<string, mixed>>
     */
    public function subscribe(string $topic, ?array $filter = null, array $options = []): \Generator
    {
        $slug = Studio::require_project_slug($this->config, 'realtime');
        $q = ['topic' => $topic];
        if ($filter !== null) {
            $q['filter'] = json_encode($filter);
        }
        yield from self::feed($this->config, UrlGrammar::project_path($slug, 'realtime/subscribe'), $q, $options);
    }

    /**
     * POST /@<slug>/realtime/replay: the catch-up read for a topic, one page per call. `$topic` is required (1 to 200
     * characters). The answer's events have the shape `subscribe` yields (`topic`, `eventType`, `payload`,
     * `occurredAt`, `eventId`) plus `sequence` (a string) when the gateway sends one; `eventId` is the audit event id
     * for an audit event, which carries no publisher id.
     *
     * Options: `from_sequence` and `until_sequence` (whole numbers, 0 or more, int or digit string), `limit` (1 to
     * 10000), `after_audit_event_id` (`audit.project.*` topics only: the last `auditEventId` you received, `evt_...`;
     * an id that is not in the log answers 400 `K9O_INVALID_CURSOR`). Page on with `has_more` and `next_cursor`.
     *
     * Only the project's audit topics (`audit.project.*` or `audit.project.<type>`) have stored events to replay, and
     * they need the audit log's access (403 `K9O_RBAC_DENY` otherwise). For any other topic the page has no events and
     * `resync` is `reread-source`: read the current state through the data API, then rejoin with `subscribe`.
     *
     * @param array{from_sequence?: int|string, until_sequence?: int|string, limit?: int, after_audit_event_id?: string} $options
     */
    public function replay(string $topic, array $options = []): RealtimeReplayPage
    {
        $slug = Studio::require_project_slug($this->config, 'realtime');
        if ($topic === '' || strlen($topic) > 200) {
            throw new KError('K9O_INVALID_FIELD_VALUE', 'topic must be 1 to 200 characters', ['field' => 'topic']);
        }
        $known = ['from_sequence', 'until_sequence', 'limit', 'after_audit_event_id'];
        foreach (array_keys($options) as $k) {
            if (!in_array($k, $known, true)) {
                throw new KError('K9O_INVALID_FIELD_VALUE', 'unknown option ' . $k, ['field' => (string) $k]);
            }
        }
        $body = ['topic' => $topic];
        foreach (['from_sequence' => 'fromSequence', 'until_sequence' => 'untilSequence'] as $opt => $wire) {
            $v = $options[$opt] ?? null;
            if ($v === null) {
                continue;
            }
            if ((!is_int($v) && !is_string($v)) || (is_int($v) && $v < 0) || (is_string($v) && preg_match('/^[0-9]+$/D', $v) !== 1)) {
                throw new KError('K9O_INVALID_FIELD_VALUE', $opt . ' must be a whole number, 0 or more', ['field' => $opt]);
            }
            $body[$wire] = $v;
        }
        $after = $options['after_audit_event_id'] ?? null;
        if ($after !== null) {
            if (!is_string($after) || preg_match('/^evt_[0-9A-Za-z]{1,40}$/D', $after) !== 1) {
                throw new KError('K9O_INVALID_FIELD_VALUE', 'after_audit_event_id must be an audit event id (evt_...)', ['field' => 'after_audit_event_id']);
            }
            $body['afterAuditEventId'] = $after;
        }
        $limit = $options['limit'] ?? null;
        if ($limit !== null) {
            if (!is_int($limit) || $limit < 1 || $limit > 10000) {
                throw new KError('K9O_INVALID_FIELD_VALUE', 'limit must be a whole number, 1 to 10000', ['field' => 'limit']);
            }
            $body['limit'] = $limit;
        }
        $envelope = HttpTransport::request($this->config, 'POST', UrlGrammar::project_path($slug, 'realtime/replay'), $body);
        $d = $envelope->data;
        if (!is_array($d) || array_is_list($d)) {
            throw new KError('K9O_INTERNAL_ERROR', 'realtime replay answered without an object', ['field' => 'data']);
        }
        $events = [];
        foreach (is_array($d['events'] ?? null) ? $d['events'] : [] as $r) {
            if (!is_array($r) || !isset($r['eventType']) || !is_string($r['eventType'])) {
                continue;
            }
            $e = [
                'topic' => is_string($r['topic'] ?? null) ? $r['topic'] : $topic,
                'eventType' => $r['eventType'],
                'payload' => $r['payload'] ?? null,
                'occurredAt' => is_string($r['occurredAt'] ?? null) ? $r['occurredAt'] : null,
            ];
            $p = is_array($r['payload'] ?? null) ? $r['payload'] : [];
            $id = is_string($r['eventId'] ?? null) ? $r['eventId'] : (is_string($p['auditEventId'] ?? null) ? $p['auditEventId'] : null);
            if ($id !== null) {
                $e['eventId'] = $id;
            }
            $seq = $r['sequence'] ?? null;
            if (is_int($seq)) {
                $seq = (string) $seq;
            }
            if (is_string($seq)) {
                $e['sequence'] = $seq;
            }
            $events[] = $e;
        }
        $next = $d['nextCursor'] ?? null;
        $next = is_string($next) || is_int($next) ? (string) $next : null;
        $resync = is_string($d['resync'] ?? null) ? $d['resync'] : null;
        return new RealtimeReplayPage($events, $next, ($d['hasMore'] ?? false) === true, $resync, $envelope->meta);
    }

    /**
     * The reconnecting reader behind `subscribe` and `metadata->subscribe`: `$query` goes on every connection and
     * `$first_query` (for example `fromSequence`) only on connections made before the first one opened.
     *
     * @param array<string, string> $query
     * @param array<string, string> $first_query
     * @param array{on_resync?: callable(array<string, mixed>): mixed, idle_timeout_ms?: int} $options
     * @param array{accept?: callable(array<string, mixed>, ?string, ?string): ?array{0: array<string, mixed>, 1: ?string, 2?: ?string}, catch_up?: callable(array<string, mixed>): array{events: list<array<string, mixed>>, last_id: ?string}} $internal
     *        for the feeds that differ from the record feed: `accept($payload, $frame_name, $frame_id)` returns
     *        `[$event_to_yield, $dedupe_id, $resume_id]` (`$resume_id` is the SSE `id` sent as `Last-Event-ID`; it defaults
     *        to `$dedupe_id`) or null to skip the frame; `catch_up($resync)` runs after a resync frame and
     *        returns events to yield and the id to resume from
     * @return \Generator<int, array<string, mixed>>
     */
    public static function feed(HttpClientConfig $config, string $path, array $query, array $options = [], array $first_query = [], array $internal = []): \Generator
    {
        $on_resync = $options['on_resync'] ?? null;
        $idle_ms = (int) ($options['idle_timeout_ms'] ?? 45000);
        $q = $query;
        $first = true;

        $last_id = null;
        $seen = [];
        $retry_ms = self::$default_retry_ms;
        $failures = 0;
        $resyncs_in_row = 0;
        $catch_pending = null;

        while (true) {
            $headers = $last_id === null ? [] : ['Last-Event-ID' => $last_id];
            $got_bytes = false;
            $resync = null;
            $frames_on_conn = 0;
            try {
                $conn = EventConnection::open($config, $path, $first ? $q + $first_query : $q, $headers, $idle_ms / 1000);
            } catch (KError $e) {
                if ($e->status !== null && $e->status < 500) {
                    throw $e;
                }
                $failures++;
                self::pause(min(self::MAX_BACKOFF_MS, $retry_ms * (2 ** min($failures - 1, 16))));
                continue;
            }
            // The gateway reads `fromSequence` as a cursor too: a connection sent with a start position keeps a real resync.
            $sent_position = $headers !== [] || ($first && $first_query !== []);
            $first = false;
            try {
                if ($catch_pending !== null) {
                    // The fresh connection is already open (its frames wait unread, which buffers them); catch up
                    // through the ledger now, then read the connection. Both are merged by the caller's dedupe.
                    $pending = $catch_pending;
                    $catch_pending = null;
                    $caught = ($internal['catch_up'])($pending);
                    foreach ($caught['events'] as $event) {
                        yield $event;
                    }
                }
                $id = null;
                $name = null;
                $data = [];
                $buf = '';
                while (true) {
                    try {
                        $chunk = $conn->read();
                    } catch (KError) {
                        break; // the transfer failed mid-stream: reconnect
                    }
                    if ($chunk === null || $chunk === false) {
                        break; // the server ended the stream, or no byte for the idle limit
                    }
                    $got_bytes = true;
                    $buf .= $chunk;
                    while (($nl = strpos($buf, "\n")) !== false) {
                        $line = rtrim(substr($buf, 0, $nl), "\r");
                        $buf = substr($buf, $nl + 1);
                        if ($line === '') {
                            if ($data === [] && $name === null) {
                                continue;
                            }
                            $payload = json_decode(implode("\n", $data), true);
                            $frame_name = $name;
                            $frame_id = $id;
                            $id = null;
                            $name = null;
                            $data = [];
                            if ($frame_name === 'resync') {
                                if (!$sent_position && $frames_on_conn === 0) {
                                    // A fresh connection (no Last-Event-ID, no start position) opens with an informational resync (the
                                    // live head); the events follow on the same connection. Keep reading; no callback,
                                    // no reconnect. A resync after a frame, or on a connection sent with a position, is a real one.
                                    $frames_on_conn++;
                                    continue;
                                }
                                $resync = is_array($payload) ? $payload : [];
                                break 2;
                            }
                            $frames_on_conn++;
                            if (isset($internal['accept'])) {
                                if (!is_array($payload)) {
                                    continue;
                                }
                                $accepted = ($internal['accept'])($payload, $frame_name, $frame_id);
                                if ($accepted === null) {
                                    continue;
                                }
                                [$payload, $event_id] = $accepted;
                                $resume_id = $accepted[2] ?? $event_id;
                            } else {
                                if (!is_array($payload) || !isset($payload['eventType']) || !is_string($payload['eventType'])) {
                                    continue;
                                }
                                $event_id = isset($payload['eventId']) && is_string($payload['eventId']) ? $payload['eventId'] : $frame_id;
                                $resume_id = $event_id;
                            }
                            if ($event_id !== null && $event_id !== '') {
                                if (isset($seen[$event_id])) {
                                    continue;
                                }
                                $seen[$event_id] = true;
                                if (count($seen) > self::DEDUPE_LIMIT) {
                                    unset($seen[array_key_first($seen)]);
                                }
                                $last_id = $resume_id ?? $event_id;
                                if (!isset($internal['accept'])) {
                                    $payload['eventId'] = $event_id;
                                }
                            }
                            $failures = 0;
                            $resyncs_in_row = 0;
                            yield $payload;
                            continue;
                        }
                        if ($line[0] === ':') {
                            continue; // comment, including the `:hb` heartbeat
                        }
                        $colon = strpos($line, ':');
                        $field = $colon === false ? $line : substr($line, 0, $colon);
                        $value = $colon === false ? '' : substr($line, $colon + 1);
                        if (str_starts_with($value, ' ')) {
                            $value = substr($value, 1);
                        }
                        if ($field === 'data') {
                            $data[] = $value;
                        } elseif ($field === 'event') {
                            $name = $value;
                        } elseif ($field === 'id') {
                            $id = $value;
                        } elseif ($field === 'retry' && $value !== '' && ctype_digit($value)) {
                            $retry_ms = (int) $value;
                        }
                    }
                }
            } finally {
                $conn->close();
            }

            if ($resync !== null) {
                $last_id = null;
                $seen = [];
                $failures = 0;
                if (is_callable($on_resync)) {
                    $on_resync([
                        'reason' => $resync['reason'] ?? null,
                        'action' => $resync['action'] ?? null,
                    ]);
                }
                $resyncs_in_row++;
                if (isset($internal['catch_up'])) {
                    $catch_pending = $resync;
                }
                // A fresh connection answered with a resync again, with no event in between: back off, never spin.
                self::pause($resyncs_in_row > 1 ? min(self::MAX_BACKOFF_MS, $retry_ms * (2 ** min($resyncs_in_row - 1, 16))) : $retry_ms);
                continue;
            }
            if (!$got_bytes) {
                $failures++;
            }
            self::pause(min(self::MAX_BACKOFF_MS, $retry_ms * (2 ** min(max($failures - 1, 0), 16))));
        }
    }

    private static function pause(int $ms): void
    {
        if ($ms > 0) {
            usleep($ms * 1000);
        }
    }
}

/**
 * One page of `realtime->replay`: `events` (each `topic`, `eventType`, `payload`, `occurredAt`, and `eventId` and
 * `sequence` when present), `next_cursor` (null when the gateway sends none), `has_more`, and `resync` (the gateway's
 * `reread-source` for a topic with no stored events, otherwise null).
 */
final class RealtimeReplayPage
{
    /** @param list<array<string, mixed>> $events */
    public function __construct(
        public readonly array $events,
        public readonly ?string $next_cursor,
        public readonly bool $has_more,
        public readonly ?string $resync,
        public readonly Meta $meta
    ) {}
}

/** Typed builders for the 6 closed topic families. */
final class RealtimeTopic
{
    private function __construct() {}

    public static function collection(string $collection): string { return 'collections.' . $collection . '.*'; }
    public static function workflow_runs(): string { return 'studio.workflows.runs.*'; }
    public static function query_executed(string $query_id): string { return 'studio.queries.executed.' . $query_id; }
    public static function dashboard_refresh(string $dashboard_id): string { return 'studio.dashboards.refresh.' . $dashboard_id; }
    public static function function_invocations(string $function_id): string { return 'forge.functions.invocations.' . $function_id; }
    public static function audit_org(string $event_family): string { return 'audit.org.' . $event_family; }
}
