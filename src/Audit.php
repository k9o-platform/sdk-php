<?php

declare(strict_types=1);

namespace K9o;

/**
 * Project-plane audit log namespace — $client->audit.
 * Distinct from $client->org->audit_log.
 *
 *   query($filters)                          GET  /@<slug>/audit-log
 *   tail($options)                           GET  /@<slug>/realtime/subscribe?topic=audit.project.*  (SSE)
 *   replay($topic, $after_audit_event_id)    POST /@<slug>/realtime/replay
 */
final class Audit
{
    public function __construct(private readonly HttpClientConfig $config) {}

    private function require_project_slug(): string
    {
        if ($this->config->project_slug === null || $this->config->project_slug === '') {
            throw new KError('K9O_MISSING_PROJECT_CONTEXT', 'audit operations require project_slug bound on the client');
        }
        return $this->config->project_slug;
    }

    private const FILTERS = [
        'event_type' => 'eventType', 'actor_id' => 'actorId', 'after' => 'after', 'before' => 'before',
        'limit' => 'limit', 'cursor' => 'cursor',
    ];

    /**
     * GET /@<slug>/audit-log — reverse-chronological; filters AND-compose. Requires the AUDIT_READER role.
     *
     * Keys: event_type (audit-event name prefix, e.g. 'data.write.access'), actor_id, after / before (ISO 8601
     * bounds: events after / before this instant), limit (page size, bounded server-side), cursor (from the prior
     * response's meta.cursor.next).
     *
     * @param array{event_type?: string, actor_id?: string, after?: string, before?: string, limit?: int, cursor?: string} $filters
     */
    public function query(array $filters = []): Envelope
    {
        $slug = $this->require_project_slug();
        $q = [];
        foreach ($filters as $k => $v) {
            if (!is_string($k) || !isset(self::FILTERS[$k])) {
                throw new KError('K9O_INVALID_FIELD_VALUE', sprintf('unknown audit filter "%s"', (string) $k), ['field' => (string) $k, 'reason' => 'unknown_option']);
            }
            if ($v !== null) $q[self::FILTERS[$k]] = (string) $v;
        }
        return HttpTransport::request($this->config, 'GET', UrlGrammar::project_path($slug, 'audit-log'), null, $q);
    }

    /**
     * Follow the project's audit log live. Yields one array per audit event with the gateway's spelling: `auditEventId`,
     * `type`, `actorType`, `occurredAt`, `outcome` (read from the frame's `payload`) and `eventId` (the frame's own id,
     * used to drop repeats; it is not the audit event id). Read the whole row with
     * `query(['event_type' => $event['type'], ...])`.
     *
     * `types` is a list of audit event types. One type follows `audit.project.<type>`; none follows every type
     * (`audit.project.*`); several follow every type and drop the others here (a replay is filtered the same way). `warden.checkpoint` events are not in
     * the live tail: `query` and `replay` carry them.
     *
     * It is the reader behind `realtime->subscribe`: it reconnects with `Last-Event-ID` (the frame's SSE `id`), drops
     * events it already delivered, ignores `:hb` heartbeats, and gives up on a connection that is silent for the idle
     * limit. A 4xx answer is thrown once as a KError (403 `K9O_RBAC_DENY` without the audit log's access; extensions
     * cannot subscribe); a 5xx answer or a network failure is retried. Access is re-checked every 60 seconds while the
     * stream is open. A new connection starts at the live head (a leading `resync` on it is informational and ignored) and may re-send the last few seconds of events; each event is yielded once. Use `replay` for history. When the position
     * is lost the gateway sends a `resync` frame with action `replay-ledger`: the tail reconnects fresh first (its
     * frames wait unread), then catches up through `replay` after the last `auditEventId` it delivered (page by page
     * while `hasMore`), yields what it missed (the same fields plus the ledger `sequence`), then the waiting and live
     * frames, each event once. Nothing is replayed before the first event has been delivered. A fresh connection
     * answered with a resync again backs off. `on_resync` is called as well, with
     * `['reason' => ..., 'action' => ...]`. Delivery is at-least-once. Stop by leaving the `foreach`.
     *
     * Who: ORG_OWNER, ORG_ADMIN, PROJECT_ADMIN and PROJECT_AUDITOR.
     *
     * @param array{types?: list<string>, on_resync?: callable(array<string, mixed>): mixed, idle_timeout_ms?: int} $options
     * @return \Generator<int, array{auditEventId: ?string, type: ?string, actorType: ?string, occurredAt: ?string, outcome: ?string, eventId?: ?string, sequence?: string}>
     */
    public function tail(array $options = []): \Generator
    {
        $slug = $this->require_project_slug();
        foreach (array_keys($options) as $k) {
            if (!in_array($k, ['types', 'on_resync', 'idle_timeout_ms'], true)) {
                throw new KError('K9O_INVALID_FIELD_VALUE', sprintf('unknown option "%s"; allowed: types, on_resync, idle_timeout_ms', (string) $k), ['option' => (string) $k]);
            }
        }
        $types = $options['types'] ?? [];
        unset($options['types']);
        if (!is_array($types) || !array_is_list($types)) {
            throw new KError('K9O_INVALID_FIELD_VALUE', 'types must be a list of audit event types', ['field' => 'types']);
        }
        foreach ($types as $t) {
            if (!is_string($t) || $t === '' || str_contains($t, '*')) {
                throw new KError('K9O_INVALID_FIELD_VALUE', 'types must hold audit event types, without wildcards', ['field' => 'types']);
            }
        }
        $topic = count($types) === 1 ? 'audit.project.' . $types[0] : 'audit.project.*';
        $only = $types !== [] ? array_flip($types) : null;

        $last_audit_id = null;
        $last_sse_id = null;
        /** @var array<string, true> $delivered audit event ids already seen (bounded) */
        $delivered = [];
        $remember = static function (string $audit_id) use (&$delivered): void {
            $delivered[$audit_id] = true;
            if (count($delivered) > 4096) {
                unset($delivered[array_key_first($delivered)]);
            }
        };
        $accept = function (array $frame, ?string $name, ?string $id) use (&$last_audit_id, &$last_sse_id, &$delivered, $remember, $only): ?array {
            $event = self::flatten($frame, $name);
            if ($event === null) {
                return null;
            }
            $audit_id = (string) $event['auditEventId'];
            if (isset($delivered[$audit_id])) {
                return null;
            }
            $remember($audit_id);
            $last_audit_id = $audit_id;
            $sse_id = $id !== null && $id !== '' ? $id : null;
            if ($sse_id !== null) {
                $last_sse_id = $sse_id;
            }
            if ($only !== null && !isset($only[$event['type'] ?? ''])) {
                return null;
            }
            $frame_id = is_string($frame['eventId'] ?? null) && $frame['eventId'] !== '' ? $frame['eventId'] : null;
            $event['eventId'] = $frame_id ?? $sse_id;
            return [$event, $frame_id ?? $sse_id ?? $audit_id, $sse_id];
        };
        $catch_up = function (array $resync) use (&$last_audit_id, &$last_sse_id, &$delivered, $remember, $only, $topic): array {
            $nothing = ['events' => [], 'last_id' => $last_sse_id, 'seen' => []];
            if (($resync['action'] ?? null) !== 'replay-ledger' || $last_audit_id === null) {
                return $nothing;
            }
            $events = [];
            $after = $last_audit_id;
            for ($round = 0; $round < 1000; $round++) {
                $page = $this->replay($topic, $after, null, 10000);
                $moved = false;
                foreach ($page->events as $e) {
                    $id = $e['auditEventId'] ?? null;
                    if (!is_string($id) || $id === '') {
                        continue;
                    }
                    $after = $id;
                    $moved = true;
                    if (isset($delivered[$id])) {
                        continue;
                    }
                    $remember($id);
                    if ($only !== null && !isset($only[$e['type'] ?? ''])) {
                        continue;
                    }
                    $events[] = $e;
                }
                if (!$moved || !$page->has_more) {
                    break;
                }
            }
            $last_audit_id = $after;
            // The connection is fresh: the old SSE id is stale and must not be sent again.
            $last_sse_id = null;
            return ['events' => $events, 'last_id' => null, 'seen' => []];
        };
        return Realtime::feed($this->config, UrlGrammar::project_path($slug, 'realtime/subscribe'), ['topic' => $topic], $options, [], ['accept' => $accept, 'catch_up' => $catch_up]);
    }

    /**
     * The five fields of an audit frame or replay event, read from its `payload` (the gateway nests them there):
     * `auditEventId`, `type` (falls back to the frame's `eventType`, then to the SSE event name), `actorType`,
     * `occurredAt` (falls back to the frame's), `outcome`. Null when there is no audit event id.
     *
     * @param array<string, mixed> $frame
     * @return array{auditEventId: string, type: ?string, actorType: ?string, occurredAt: ?string, outcome: ?string}|null
     */
    private static function flatten(array $frame, ?string $fallback_type = null): ?array
    {
        $p = $frame['payload'] ?? null;
        if (!is_array($p) || array_is_list($p) && $p !== []) {
            return null;
        }
        $audit_id = $p['auditEventId'] ?? null;
        if (!is_string($audit_id) || $audit_id === '') {
            return null;
        }
        $str = static fn (mixed $v): ?string => is_string($v) ? $v : null;
        return [
            'auditEventId' => $audit_id,
            'type' => $str($p['type'] ?? null) ?? $str($frame['eventType'] ?? null) ?? $fallback_type,
            'actorType' => $str($p['actorType'] ?? null),
            'occurredAt' => $str($p['occurredAt'] ?? null) ?? $str($frame['occurredAt'] ?? null),
            'outcome' => $str($p['outcome'] ?? null),
        ];
    }

    /**
     * POST /@<slug>/realtime/replay: events of a topic from the stored ledger. For the audit tail
     * (`audit.project.*` or `audit.project.<type>`) it reads the project's audit log in order, `warden.checkpoint`
     * included, and needs the audit log's access (403 `K9O_RBAC_DENY` otherwise). Pass `$after_audit_event_id` (the last
     * `auditEventId` you received; an id that is not in the log answers 400 `K9O_INVALID_CURSOR`; it wins over
     * `$from_sequence`) or `$from_sequence`. At most 1000 events per call unless `$limit` is given (1 to 10000).
     *
     * Each event of the page is the five fields of a live frame (`auditEventId`, `type`, `actorType`, `occurredAt`,
     * `outcome`) plus its `sequence` (a string). Page on with `has_more` and the last event's `auditEventId`.
     *
     * @param int|string|null $from_sequence
     * @param int|string|null $until_sequence
     */
    public function replay(string $topic, ?string $after_audit_event_id = null, int|string|null $from_sequence = null, ?int $limit = null, int|string|null $until_sequence = null): AuditReplayPage
    {
        $slug = $this->require_project_slug();
        if ($topic === '' || strlen($topic) > 200) {
            throw new KError('K9O_INVALID_FIELD_VALUE', 'topic must be 1 to 200 characters', ['field' => 'topic']);
        }
        $body = ['topic' => $topic];
        if ($after_audit_event_id !== null) {
            if (preg_match('/^evt_[0-9A-Za-z]{1,40}$/D', $after_audit_event_id) !== 1) {
                throw new KError('K9O_INVALID_FIELD_VALUE', 'after_audit_event_id must be an audit event id (evt_...)', ['field' => 'after_audit_event_id']);
            }
            $body['afterAuditEventId'] = $after_audit_event_id;
        }
        foreach (['fromSequence' => $from_sequence, 'untilSequence' => $until_sequence] as $wire => $v) {
            if ($v === null) {
                continue;
            }
            if ((is_int($v) && $v < 0) || (is_string($v) && preg_match('/^[0-9]+$/D', $v) !== 1)) {
                throw new KError('K9O_INVALID_FIELD_VALUE', $wire . ' must be a whole number, 0 or more', ['field' => $wire]);
            }
            $body[$wire] = $v;
        }
        $limit ??= 1000;
        if ($limit < 1 || $limit > 10000) {
            throw new KError('K9O_INVALID_FIELD_VALUE', 'limit must be 1 to 10000', ['field' => 'limit']);
        }
        $body['limit'] = $limit;
        $envelope = HttpTransport::request($this->config, 'POST', UrlGrammar::project_path($slug, 'realtime/replay'), $body);
        $d = $envelope->data;
        $raw = [];
        $next = null;
        $more = false;
        if (is_array($d) && array_is_list($d)) {
            $raw = $d;
        } elseif (is_array($d)) {
            $raw = is_array($d['events'] ?? null) ? $d['events'] : [];
            $next = isset($d['nextCursor']) && (is_string($d['nextCursor']) || is_int($d['nextCursor'])) ? (string) $d['nextCursor'] : null;
            $more = ($d['hasMore'] ?? false) === true;
        }
        $events = [];
        foreach ($raw as $r) {
            if (!is_array($r)) {
                continue;
            }
            $e = self::flatten($r);
            if ($e === null) {
                continue;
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
        return new AuditReplayPage($events, $next, $more, $envelope->meta);
    }
}

/**
 * One page of `audit->replay`: `events` (each `auditEventId`, `type`, `actorType`, `occurredAt`, `outcome`,
 * `sequence`), `next_cursor` (null when the gateway sends none) and `has_more`.
 */
final class AuditReplayPage
{
    /** @param list<array<string, mixed>> $events */
    public function __construct(
        public readonly array $events,
        public readonly ?string $next_cursor,
        public readonly bool $has_more,
        public readonly Meta $meta
    ) {}
}
