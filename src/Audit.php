<?php

declare(strict_types=1);

namespace K9o;

/**
 * Project-plane audit log namespace — $client->audit.
 * Distinct from $client->org->auditLog.
 *
 *   query($filters)                          GET  /@<slug>/audit-log
 *   tail($options)                           GET  /@<slug>/realtime/subscribe?topic=audit.project.*  (SSE)
 *   replay($topic, $afterAuditEventId)    POST /@<slug>/realtime/replay
 */
final class Audit
{
    public function __construct(private readonly HttpClientConfig $config) {}

    private function requireProjectSlug(): string
    {
        if ($this->config->projectSlug === null || $this->config->projectSlug === '') {
            throw new KError('K9O_MISSING_PROJECT_CONTEXT', 'audit operations require projectSlug bound on the client');
        }
        return $this->config->projectSlug;
    }

    private const FILTERS = [
        'type' => 'type', 'actorId' => 'actor_id', 'actorKind' => 'actor_kind', 'outcome' => 'outcome',
        'targetKind' => 'target_kind', 'targetId' => 'target_id', 'after' => 'after', 'before' => 'before',
        'limit' => 'limit', 'cursor' => 'cursor',
    ];

    /**
     * GET /@<slug>/audit-log — reverse-chronological; filters AND-compose. Requires the AUDIT_READER role.
     *
     * Keys: type (a literal prefix of the audit-event name, e.g. 'data.write.access'), actorId, actorKind ('user', 'service_account',
     * 'extension', 'agent', 'end_user' or 'platform'), outcome ('ok', 'fail' or 'denied'), targetKind, targetId, after / before (ISO 8601
     * bounds: events after / before this instant), limit (page size, bounded server-side), cursor (from the prior
     * response's meta.cursor.next).
     *
     * @param array{type?: string, actorId?: string, actorKind?: string, outcome?: string, targetKind?: string, targetId?: string, after?: string, before?: string, limit?: int, cursor?: string} $filters
     */
    public function query(array $filters = []): Envelope
    {
        $slug = $this->requireProjectSlug();
        return HttpTransport::request($this->config, 'GET', UrlGrammar::projectPath($slug, 'audit-log'), null, self::queryParams($filters));
    }

    /**
     * The query string of an audit-log filter array (shared with the org audit log); unknown keys throw.
     *
     * @param array<string, mixed> $filters
     * @return array<string, string>
     */
    public static function queryParams(array $filters): array
    {
        $q = [];
        foreach ($filters as $k => $v) {
            if (!is_string($k) || !isset(self::FILTERS[$k])) {
                throw new KError('K9O_INVALID_FIELD_VALUE', sprintf('unknown audit filter "%s"', (string) $k), ['field' => (string) $k, 'reason' => 'unknown_option']);
            }
            if ($v !== null) $q[self::FILTERS[$k]] = (string) $v;
        }
        return $q;
    }

    /**
     * Follow the project's audit log live. Yields one array per audit event with the gateway's spelling: `auditEventId`,
     * `type`, `actorType`, `occurredAt`, `outcome` (read from the frame's `payload`) and `eventId` (the frame's own id,
     * used to drop repeats; it is not the audit event id). Read the whole row with
     * `query(['type' => $event['type'], ...])`.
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
     * answered with a resync again backs off. `onResync` is called as well, with
     * `['reason' => ..., 'action' => ...]`. Delivery is at-least-once. Stop by leaving the `foreach`.
     *
     * Who: ORG_OWNER, ORG_ADMIN, PROJECT_ADMIN and PROJECT_AUDITOR.
     *
     * @param array{types?: list<string>, onResync?: callable(array<string, mixed>): mixed, idleTimeoutMs?: int} $options
     * @return \Generator<int, array{auditEventId: ?string, type: ?string, actorType: ?string, occurredAt: ?string, outcome: ?string, eventId?: ?string, sequence?: string}>
     */
    public function tail(array $options = []): \Generator
    {
        $slug = $this->requireProjectSlug();
        foreach (array_keys($options) as $k) {
            if (!in_array($k, ['types', 'onResync', 'idleTimeoutMs'], true)) {
                throw new KError('K9O_INVALID_FIELD_VALUE', sprintf('unknown option "%s"; allowed: types, onResync, idleTimeoutMs', (string) $k), ['option' => (string) $k]);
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

        $lastAuditId = null;
        $lastSseId = null;
        /** @var array<string, true> $delivered audit event ids already seen (bounded) */
        $delivered = [];
        $remember = static function (string $auditId) use (&$delivered): void {
            $delivered[$auditId] = true;
            if (count($delivered) > 4096) {
                unset($delivered[array_key_first($delivered)]);
            }
        };
        $accept = function (array $frame, ?string $name, ?string $id) use (&$lastAuditId, &$lastSseId, &$delivered, $remember, $only): ?array {
            $event = self::flatten($frame, $name);
            if ($event === null) {
                return null;
            }
            $auditId = (string) $event['auditEventId'];
            if (isset($delivered[$auditId])) {
                return null;
            }
            $remember($auditId);
            $lastAuditId = $auditId;
            $sseId = $id !== null && $id !== '' ? $id : null;
            if ($sseId !== null) {
                $lastSseId = $sseId;
            }
            if ($only !== null && !isset($only[$event['type'] ?? ''])) {
                return null;
            }
            $frameId = is_string($frame['event_id'] ?? null) && $frame['event_id'] !== '' ? $frame['event_id'] : null;
            $event['eventId'] = $frameId ?? $sseId;
            return [$event, $frameId ?? $sseId ?? $auditId, $sseId];
        };
        $catchUp = function (array $resync) use (&$lastAuditId, &$lastSseId, &$delivered, $remember, $only, $topic): array {
            $nothing = ['events' => [], 'lastId' => $lastSseId, 'seen' => []];
            if (($resync['action'] ?? null) !== 'replay-ledger' || $lastAuditId === null) {
                return $nothing;
            }
            $events = [];
            $after = $lastAuditId;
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
                if (!$moved || !$page->hasMore) {
                    break;
                }
            }
            $lastAuditId = $after;
            // The connection is fresh: the old SSE id is stale and must not be sent again.
            $lastSseId = null;
            return ['events' => $events, 'lastId' => null, 'seen' => []];
        };
        return Realtime::feed($this->config, UrlGrammar::projectPath($slug, 'realtime/subscribe'), ['topic' => $topic], $options, [], ['accept' => $accept, 'catchUp' => $catchUp]);
    }

    /**
     * The five fields of an audit frame or replay event, read from the gateway's audit summary in its `payload`
     * (`id`, `type`, `actor_kind`, `ts`, `outcome`): `auditEventId`, `type`
     * (falls back to the frame's event type, then to the SSE event name), `actorType`, `occurredAt` (falls back to the
     * frame's), `outcome`. Null when there is no audit event id.
     *
     * @param array<string, mixed> $frame
     * @return array{auditEventId: string, type: ?string, actorType: ?string, occurredAt: ?string, outcome: ?string}|null
     */
    private static function flatten(array $frame, ?string $fallbackType = null): ?array
    {
        $p = $frame['payload'] ?? null;
        if (!is_array($p) || array_is_list($p) && $p !== []) {
            return null;
        }
        $auditId = $p['id'] ?? null;
        if (!is_string($auditId) || $auditId === '') {
            return null;
        }
        $str = static fn (mixed $v): ?string => is_string($v) ? $v : null;
        return [
            'auditEventId' => $auditId,
            'type' => $str($p['type'] ?? null) ?? $str($frame['event_type'] ?? null) ?? $fallbackType,
            'actorType' => $str($p['actor_kind'] ?? null),
            'occurredAt' => $str($p['ts'] ?? null) ?? $str($frame['occurred_at'] ?? null),
            'outcome' => $str($p['outcome'] ?? null),
        ];
    }

    /**
     * POST /@<slug>/realtime/replay: events of a topic from the stored ledger. For the audit tail
     * (`audit.project.*` or `audit.project.<type>`) it reads the project's audit log in order, `warden.checkpoint`
     * included, and needs the audit log's access (403 `K9O_RBAC_DENY` otherwise). Pass `$afterAuditEventId` (the last
     * `auditEventId` you received; an id that is not in the log answers 400 `K9O_INVALID_CURSOR`; it wins over
     * `$fromSequence`) or `$fromSequence`. At most 1000 events per call unless `$limit` is given (1 to 10000).
     *
     * Each event of the page is the five fields of a live frame (`auditEventId`, `type`, `actorType`, `occurredAt`,
     * `outcome`) plus its `sequence` (a string). Page on with `hasMore` and the last event's `auditEventId`.
     *
     * @param int|string|null $fromSequence
     * @param int|string|null $untilSequence
     */
    public function replay(string $topic, ?string $afterAuditEventId = null, int|string|null $fromSequence = null, ?int $limit = null, int|string|null $untilSequence = null): AuditReplayPage
    {
        $slug = $this->requireProjectSlug();
        if ($topic === '' || strlen($topic) > 200) {
            throw new KError('K9O_INVALID_FIELD_VALUE', 'topic must be 1 to 200 characters', ['field' => 'topic']);
        }
        $body = ['topic' => $topic];
        if ($afterAuditEventId !== null) {
            if (preg_match('/^evt_[0-9A-Za-z]{1,40}$/D', $afterAuditEventId) !== 1) {
                throw new KError('K9O_INVALID_FIELD_VALUE', 'afterAuditEventId must be an audit event id (evt_...)', ['field' => 'afterAuditEventId']);
            }
            $body['after_audit_event_id'] = $afterAuditEventId;
        }
        foreach (['from_sequence' => ['fromSequence', $fromSequence], 'until_sequence' => ['untilSequence', $untilSequence]] as $wire => [$name, $v]) {
            if ($v === null) {
                continue;
            }
            if ((is_int($v) && $v < 0) || (is_string($v) && preg_match('/^[0-9]+$/D', $v) !== 1)) {
                throw new KError('K9O_INVALID_FIELD_VALUE', $name . ' must be a whole number, 0 or more', ['field' => $name]);
            }
            $body[$wire] = $v;
        }
        $limit ??= 1000;
        if ($limit < 1 || $limit > 10000) {
            throw new KError('K9O_INVALID_FIELD_VALUE', 'limit must be 1 to 10000', ['field' => 'limit']);
        }
        $body['limit'] = $limit;
        $envelope = HttpTransport::request($this->config, 'POST', UrlGrammar::projectPath($slug, 'realtime/replay'), $body);
        $d = $envelope->data;
        $raw = [];
        $next = null;
        $more = false;
        if (is_array($d) && array_is_list($d)) {
            $raw = $d;
        } elseif (is_array($d)) {
            $raw = is_array($d['events'] ?? null) ? $d['events'] : [];
            $next = isset($d['next_cursor']) && (is_string($d['next_cursor']) || is_int($d['next_cursor'])) ? (string) $d['next_cursor'] : null;
            $more = ($d['has_more'] ?? false) === true;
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
 * `sequence`), `nextCursor` (null when the gateway sends none) and `hasMore`.
 */
final class AuditReplayPage
{
    /** @param list<array<string, mixed>> $events */
    public function __construct(
        public readonly array $events,
        public readonly ?string $nextCursor,
        public readonly bool $hasMore,
        public readonly Meta $meta
    ) {}
}
