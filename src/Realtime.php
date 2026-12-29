<?php

declare(strict_types=1);

namespace K9o;

/**
 * Realtime Subscriptions namespace.
 *
 * Transport: SSE over GET /@<slug>/realtime/subscribe. The gateway serves no WebSocket upgrade. subscribe() returns
 * a Generator iterated via foreach; it resumes by `Last-Event-ID` across reconnects, and after an `event: resync`
 * frame it calls the caller's `onResync` so current state can be re-read from the data plane. replay() is the
 * catch-up read, POST /@<slug>/realtime/replay.
 */
final class Realtime
{
    /** Milliseconds to wait before reconnecting when the server gives no `retry:` hint. */
    public static int $defaultRetryMs = 1000;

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
     * An `event: resync` frame means the resume position is lost. It is not yielded: `onResync` is called with
     * `['reason' => ..., 'action' => ...]` (re-read current state through the data API there) and the generator
     * continues on a fresh connection that sends no `Last-Event-ID`.
     *
     * `$filter` is the `/data` filter without `or`: keys are column names, the columns are ANDed (at most 16 columns and
     * 32 conditions). A bare value means `eq` (`['status' => 'open']`) and `null` means `is null`; an operator array is
     * ANDed (`['amount' => ['gte' => 1000, 'lt' => 5000]]`); `['not' => [...operators]]` negates one column's operators and
     * cannot be nested. The gateway applies the filter and the SDK does not check it. Only columns you can read in plaintext
     * are accepted: an unknown, protected or reveal-gated column, `or` and the other `/data` keywords are refused with
     * 400 `K9O_INVALID_FILTER` before the stream opens.
     *
     * A stream the gateway ends with `event: error` (a filter that timed out, a column that became reveal-gated) yields the
     * events before it, then throws a KError with the code the gateway sent (`K9O_QUERY_TIMEOUT`, `K9O_INVALID_FILTER` or
     * `K9O_REALTIME_FILTER_UNAVAILABLE`). It does not reconnect.
     *
     * The same applies to `K9O_METER_UNAVAILABLE` (a batch could not be recorded, so it was not sent) and to the periodic
     * access re-check's `K9O_SESSION_EXPIRED` and `K9O_ACCESS_DENIED`.
     *
     * On a `collections.*` topic, `CollectionRow::fromEvent($event)` gives the row change.
     *
     * End users: a client built with an end user's access token may subscribe to `collections.*`, `collections.<name>.*`
     * and `collections.<name>.<eventType>` only; another topic is refused with 403 `K9O_ACCESS_DENIED` (`context` reason
     * `end_user_topic`). Rows are scoped as the end user's own data read, and `row_deleted` is not delivered to them:
     * re-read on reconnect. The token is sent only in the `Authorization` header; the gateway refuses one in the query
     * string (401 `K9O_INVALID_TOKEN`, reason `token_in_query`). A refusal at connect is thrown and not retried.
     *
     * Options: `onResync` (callable), `idleTimeoutMs` (int, default 45000).
     *
     * @param array<string, mixed>|null $filter
     * @param array{onResync?: callable(array<string, mixed>): mixed, idleTimeoutMs?: int} $options
     * @return \Generator<int, array<string, mixed>>
     */
    public function subscribe(string $topic, ?array $filter = null, array $options = []): \Generator
    {
        $slug = Studio::requireProjectSlug($this->config, 'realtime');
        Options::check($options, ['onResync', 'idleTimeoutMs'], 'subscribe option');
        $q = ['topic' => $topic];
        if ($filter !== null) {
            $q['filter'] = json_encode(self::filterToWire($filter));
        }
        yield from self::feed($this->config, UrlGrammar::projectPath($slug, 'realtime/subscribe'), $q, $options);
    }

    /**
     * POST /@<slug>/realtime/replay: the catch-up read for a topic, one page per call. `$topic` is required (1 to 200
     * characters). The answer's events have the shape `subscribe` yields (`topic`, `eventType`, `payload`,
     * `occurredAt`, `eventId`) plus `sequence` (a string) when the gateway sends one; `eventId` is the audit event id
     * for an audit event, which carries no publisher id.
     *
     * Options: `fromSequence` and `untilSequence` (whole numbers, 0 or more, int or digit string), `limit` (1 to
     * 10000), `afterAuditEventId` (`audit.project.*` topics only: the last `auditEventId` you received, `evt_...`;
     * an id that is not in the log answers 400 `K9O_INVALID_CURSOR`). Page on with `hasMore` and `nextCursor`.
     *
     * Only the project's audit topics (`audit.project.*` or `audit.project.<type>`) have stored events to replay, and
     * they need the audit log's access (403 `K9O_RBAC_DENY` otherwise). For any other topic the page has no events and
     * `resync` is `reread-source`: read the current state through the data API, then rejoin with `subscribe`.
     *
     * @param array{fromSequence?: int|string, untilSequence?: int|string, limit?: int, afterAuditEventId?: string} $options
     */
    public function replay(string $topic, array $options = []): RealtimeReplayPage
    {
        $slug = Studio::requireProjectSlug($this->config, 'realtime');
        if ($topic === '' || strlen($topic) > 200) {
            throw new KError('K9O_INVALID_FIELD_VALUE', 'topic must be 1 to 200 characters', ['field' => 'topic']);
        }
        $known = ['fromSequence', 'untilSequence', 'limit', 'afterAuditEventId'];
        foreach (array_keys($options) as $k) {
            if (!in_array($k, $known, true)) {
                throw new KError('K9O_INVALID_FIELD_VALUE', 'unknown option ' . $k, ['field' => (string) $k]);
            }
        }
        $body = ['topic' => $topic];
        foreach (['fromSequence' => 'from_sequence', 'untilSequence' => 'until_sequence'] as $opt => $wire) {
            $v = $options[$opt] ?? null;
            if ($v === null) {
                continue;
            }
            if ((!is_int($v) && !is_string($v)) || (is_int($v) && $v < 0) || (is_string($v) && preg_match('/^[0-9]+$/D', $v) !== 1)) {
                throw new KError('K9O_INVALID_FIELD_VALUE', $opt . ' must be a whole number, 0 or more', ['field' => $opt]);
            }
            $body[$wire] = $v;
        }
        $after = $options['afterAuditEventId'] ?? null;
        if ($after !== null) {
            if (!is_string($after) || preg_match('/^evt_[0-9A-Za-z]{1,40}$/D', $after) !== 1) {
                throw new KError('K9O_INVALID_FIELD_VALUE', 'afterAuditEventId must be an audit event id (evt_...)', ['field' => 'afterAuditEventId']);
            }
            $body['after_audit_event_id'] = $after;
        }
        $limit = $options['limit'] ?? null;
        if ($limit !== null) {
            if (!is_int($limit) || $limit < 1 || $limit > 10000) {
                throw new KError('K9O_INVALID_FIELD_VALUE', 'limit must be a whole number, 1 to 10000', ['field' => 'limit']);
            }
            $body['limit'] = $limit;
        }
        $envelope = HttpTransport::request($this->config, 'POST', UrlGrammar::projectPath($slug, 'realtime/replay'), $body);
        $d = $envelope->data;
        if (!is_array($d) || array_is_list($d)) {
            throw new KError('K9O_INTERNAL_ERROR', 'realtime replay answered without an object', ['field' => 'data']);
        }
        $events = [];
        foreach (is_array($d['events'] ?? null) ? $d['events'] : [] as $r) {
            // Yielded under the same names as a live event.
            if (!is_array($r) || !isset($r['event_type']) || !is_string($r['event_type'])) {
                continue;
            }
            $payload = $r['payload'] ?? null;
            $audit = str_starts_with($topic, 'audit.') && is_array($payload);
            if ($audit) {
                $payload = self::auditPayload($payload);
            }
            $e = [
                'topic' => is_string($r['topic'] ?? null) ? $r['topic'] : $topic,
                'eventType' => $r['event_type'],
                'payload' => $payload,
                'occurredAt' => is_string($r['occurred_at'] ?? null) ? $r['occurred_at'] : null,
            ];
            $id = is_string($r['event_id'] ?? null) ? $r['event_id']
                : ($audit && is_string($payload['id'] ?? null) ? $payload['id'] : null);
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
        $next = $d['next_cursor'] ?? null;
        $next = is_string($next) || is_int($next) ? (string) $next : null;
        $resync = is_string($d['resync'] ?? null) ? $d['resync'] : null;
        return new RealtimeReplayPage($events, $next, ($d['has_more'] ?? false) === true, $resync, $envelope->meta);
    }

    /**
     * The reconnecting reader behind `subscribe` and `metadata->subscribe`: `$query` goes on every connection and
     * `$firstQuery` (for example `fromSequence`) only on connections made before the first one opened.
     *
     * @param array<string, string> $query
     * @param array<string, string> $firstQuery
     * @param array{onResync?: callable(array<string, mixed>): mixed, idleTimeoutMs?: int} $options
     * @param array{accept?: callable(array<string, mixed>, ?string, ?string): ?array{0: array<string, mixed>, 1: ?string, 2?: ?string}, catchUp?: callable(array<string, mixed>): array{events: list<array<string, mixed>>, lastId: ?string}} $internal
     *        for the feeds that differ from the record feed: `accept($payload, $frame_name, $frame_id)` returns
     *        `[$event_to_yield, $dedupe_id, $resume_id]` (`$resume_id` is the SSE `id` sent as `Last-Event-ID`; it defaults
     *        to `$dedupe_id`) or null to skip the frame; `catchUp($resync)` runs after a resync frame and
     *        returns events to yield and the id to resume from
     * @return \Generator<int, array<string, mixed>>
     */
    public static function feed(HttpClientConfig $config, string $path, array $query, array $options = [], array $firstQuery = [], array $internal = []): \Generator
    {
        Options::check($options, ['onResync', 'idleTimeoutMs'], 'subscribe option');
        $onResync = $options['onResync'] ?? null;
        $idleMs = (int) ($options['idleTimeoutMs'] ?? 45000);
        $q = $query;
        $first = true;

        $lastId = null;
        $seen = [];
        $retryMs = self::$defaultRetryMs;
        $failures = 0;
        $resyncsInRow = 0;
        $catchPending = null;

        while (true) {
            $headers = $lastId === null ? [] : ['Last-Event-ID' => $lastId];
            $gotBytes = false;
            $resync = null;
            $framesOnConn = 0;
            try {
                $conn = EventConnection::open($config, $path, $first ? $q + $firstQuery : $q, $headers, $idleMs / 1000);
            } catch (KError $e) {
                if ($e->status !== null && $e->status < 500) {
                    throw $e;
                }
                $failures++;
                self::pause(min(self::MAX_BACKOFF_MS, $retryMs * (2 ** min($failures - 1, 16))));
                continue;
            }
            // The gateway reads `from_sequence` as a cursor too: a connection sent with a start position keeps a real resync.
            $sentPosition = $headers !== [] || ($first && $firstQuery !== []);
            $first = false;
            try {
                if ($catchPending !== null) {
                    // The fresh connection is already open (its frames wait unread, which buffers them); catch up
                    // through the ledger now, then read the connection. Both are merged by the caller's dedupe.
                    $pending = $catchPending;
                    $catchPending = null;
                    $caught = ($internal['catchUp'])($pending);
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
                    $gotBytes = true;
                    $buf .= $chunk;
                    while (($nl = strpos($buf, "\n")) !== false) {
                        $line = rtrim(substr($buf, 0, $nl), "\r");
                        $buf = substr($buf, $nl + 1);
                        if ($line === '') {
                            if ($data === [] && $name === null) {
                                continue;
                            }
                            $payload = json_decode(implode("\n", $data), true);
                            $frameName = $name;
                            $frameId = $id;
                            $id = null;
                            $name = null;
                            $data = [];
                            if ($frameName === 'error') {
                                // The gateway ends the stream with a code only (a filter that timed out, a column that became
                                // reveal-gated). No row follows. It is the caller's error, not a dropped connection to retry.
                                $code = is_array($payload) && isset($payload['code']) && is_string($payload['code']) && $payload['code'] !== ''
                                    ? $payload['code'] : 'K9O_INTERNAL_ERROR';
                                throw new KError($code, 'The realtime stream ended with an error: ' . $code);
                            }
                            if ($frameName === 'resync') {
                                if (!$sentPosition && $framesOnConn === 0) {
                                    // A fresh connection (no Last-Event-ID, no start position) opens with an informational resync (the
                                    // live head); the events follow on the same connection. Keep reading; no callback,
                                    // no reconnect. A resync after a frame, or on a connection sent with a position, is a real one.
                                    $framesOnConn++;
                                    continue;
                                }
                                $resync = is_array($payload) ? $payload : [];
                                break 2;
                            }
                            $framesOnConn++;
                            if (isset($internal['accept'])) {
                                if (!is_array($payload)) {
                                    continue;
                                }
                                $accepted = ($internal['accept'])($payload, $frameName, $frameId);
                                if ($accepted === null) {
                                    continue;
                                }
                                [$payload, $eventId] = $accepted;
                                $resumeId = $accepted[2] ?? $eventId;
                            } else {
                                if (!is_array($payload) || !isset($payload['event_type']) || !is_string($payload['event_type'])) {
                                    continue;
                                }
                                $payload = self::liveEvent($payload);
                                $eventId = isset($payload['eventId']) && is_string($payload['eventId']) ? $payload['eventId'] : $frameId;
                                $resumeId = $eventId;
                            }
                            if ($eventId !== null && $eventId !== '') {
                                if (isset($seen[$eventId])) {
                                    continue;
                                }
                                $seen[$eventId] = true;
                                if (count($seen) > self::DEDUPE_LIMIT) {
                                    unset($seen[array_key_first($seen)]);
                                }
                                $lastId = $resumeId ?? $eventId;
                                if (!isset($internal['accept'])) {
                                    $payload['eventId'] = $eventId;
                                }
                            }
                            $failures = 0;
                            $resyncsInRow = 0;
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
                            $retryMs = (int) $value;
                        }
                    }
                }
            } finally {
                $conn->close();
            }

            if ($resync !== null) {
                $lastId = null;
                $seen = [];
                $failures = 0;
                if (is_callable($onResync)) {
                    $onResync([
                        'reason' => $resync['reason'] ?? null,
                        'action' => $resync['action'] ?? null,
                    ]);
                }
                $resyncsInRow++;
                if (isset($internal['catchUp'])) {
                    $catchPending = $resync;
                }
                // A fresh connection answered with a resync again, with no event in between: back off, never spin.
                self::pause($resyncsInRow > 1 ? min(self::MAX_BACKOFF_MS, $retryMs * (2 ** min($resyncsInRow - 1, 16))) : $retryMs);
                continue;
            }
            if (!$gotBytes) {
                $failures++;
            }
            self::pause(min(self::MAX_BACKOFF_MS, $retryMs * (2 ** min(max($failures - 1, 0), 16))));
        }
    }

    /**
     * Column names are the tenant's and stay; the operator `notIn` is `not_in` on the wire.
     *
     * @param array<string, mixed> $filter
     * @return array<string, mixed>
     */
    private static function filterToWire(array $filter): array
    {
        foreach ($filter as $column => $ops) {
            if (is_array($ops) && !array_is_list($ops)) {
                $filter[$column] = self::operatorsToWire($ops);
            }
        }
        return $filter;
    }

    /**
     * @param array<mixed> $ops
     * @return array<mixed>
     */
    private static function operatorsToWire(array $ops): array
    {
        $out = [];
        foreach ($ops as $op => $v) {
            $out[$op === 'notIn' ? 'not_in' : $op] = $op === 'not' && is_array($v) ? self::operatorsToWire($v) : $v;
        }
        return $out;
    }

    private static function pause(int $ms): void
    {
        if ($ms > 0) {
            usleep($ms * 1000);
        }
    }

    /**
     * A live frame under the SDK's names. The payload stays as sent, except the platform's own audit summary.
     *
     * @param array<string, mixed> $frame
     * @return array<string, mixed>
     */
    private static function liveEvent(array $frame): array
    {
        $names = ['event_type' => 'eventType', 'occurred_at' => 'occurredAt', 'event_id' => 'eventId'];
        $event = [];
        foreach ($frame as $key => $value) {
            $event[$names[$key] ?? $key] = $value;
        }
        if (is_string($event['topic'] ?? null) && str_starts_with($event['topic'], 'audit.') && is_array($event['payload'] ?? null)) {
            $event['payload'] = self::auditPayload($event['payload']);
        }
        return $event;
    }

    /**
     * @param array<array-key, mixed> $payload
     * @return array<array-key, mixed>
     */
    private static function auditPayload(array $payload): array
    {
        $names = ['actor_id' => 'actorId', 'actor_kind' => 'actorKind', 'target_kind' => 'targetKind', 'target_id' => 'targetId'];
        $out = [];
        foreach ($payload as $key => $value) {
            $out[$names[$key] ?? $key] = $value;
        }
        return $out;
    }
}

/**
 * One page of `realtime->replay`: `events` (each `topic`, `eventType`, `payload`, `occurredAt`, and `eventId` and
 * `sequence` when present), `nextCursor` (null when the gateway sends none), `hasMore`, and `resync` (the gateway's
 * `reread-source` for a topic with no stored events, otherwise null).
 */
final class RealtimeReplayPage
{
    /** @param list<array<string, mixed>> $events */
    public function __construct(
        public readonly array $events,
        public readonly ?string $nextCursor,
        public readonly bool $hasMore,
        public readonly ?string $resync,
        public readonly Meta $meta
    ) {}
}

/** Typed builders for the 6 closed topic families. */
final class RealtimeTopic
{
    private function __construct() {}

    public static function collection(string $collection): string { return 'collections.' . $collection . '.*'; }
    public static function workflowRuns(): string { return 'studio.workflows.runs.*'; }
    public static function queryExecuted(string $queryId): string { return 'studio.queries.executed.' . $queryId; }
    public static function dashboardRefresh(string $dashboardId): string { return 'studio.dashboards.refresh.' . $dashboardId; }
    public static function functionInvocations(string $functionId): string { return 'forge.functions.invocations.' . $functionId; }
    public static function auditOrg(string $eventFamily): string { return 'audit.org.' . $eventFamily; }
}
