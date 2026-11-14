<?php

declare(strict_types=1);

namespace K9o\Tests;

use K9o\HttpClientConfig;
use K9o\K9oClient;
use K9o\KError;
use K9o\Realtime;
use PHPUnit\Framework\TestCase;

/** audit->tail over a scripted event stream, and audit->replay. */
final class AuditTailTest extends TestCase
{
    private int $saved_retry;
    /** @var list<array{method:string,url:string,headers:list<string>,body:?string}> */
    private array $calls = [];

    protected function setUp(): void
    {
        $this->saved_retry = Realtime::$default_retry_ms;
        Realtime::$default_retry_ms = 1;
    }

    protected function tearDown(): void
    {
        Realtime::$default_retry_ms = $this->saved_retry;
    }

    /** A live frame in the real wire shape: the SSE id/eventId are the publisher's ("pub_<id>"), the audit id is in the payload. */
    private static function frame(string $id, string $type = 'data.write.access', array $payload = []): string
    {
        $sse = 'pub_' . $id;
        $data = json_encode([
            'topic' => 'audit.project.' . $type,
            'eventType' => $type,
            'payload' => $payload + ['auditEventId' => $id, 'type' => $type, 'actorType' => 'user', 'occurredAt' => '2026-10-27T10:20:38.969Z', 'outcome' => null],
            'occurredAt' => '2026-10-27T10:20:38.969Z',
            'eventId' => $sse,
        ]);
        return "id: $sse\nevent: $type\ndata: $data\n\n";
    }

    private static function stream(string ...$frames): array
    {
        return ['status' => 200, 'body' => "retry: 1000\n:ok\n\n" . implode('', $frames), 'error' => '', 'location' => null];
    }

    /** @return array<string, mixed> one ledger event of a replay answer */
    private static function ledger(string $id, string $type = 'data.write.access', string $sequence = '1'): array
    {
        return ['sequence' => $sequence, 'topic' => 'audit.project.' . $type, 'eventType' => $type, 'payload' => ['auditEventId' => $id, 'type' => $type, 'actorType' => 'user', 'occurredAt' => '2026-10-27T10:20:38.969Z', 'outcome' => null], 'occurredAt' => '2026-10-27T10:20:38.969Z'];
    }

    /** @param list<array<string,mixed>> $events */
    private static function page(array $events, bool $more = false, ?string $cursor = null): array
    {
        return ['status' => 200, 'body' => json_encode(['data' => ['topic' => 'audit.project.*', 'events' => $events, 'nextCursor' => $cursor, 'hasMore' => $more], 'meta' => new \stdClass()]), 'error' => '', 'location' => null];
    }

    private static function replay_answer(array ...$events): array
    {
        return self::page($events);
    }

    /**
     * @param list<array<string,mixed>> $streams one per GET connection; the last repeats
     * @param list<array<string,mixed>> $replays one per POST replay call; the last repeats
     */
    private function client(array $streams, array $replays = []): K9oClient
    {
        $this->calls = [];
        $gets = 0;
        $posts = 0;
        $transport = function (string $m, string $u, array $h, ?string $b) use ($streams, $replays, &$gets, &$posts): array {
            $this->calls[] = ['method' => $m, 'url' => $u, 'headers' => $h, 'body' => $b];
            if ($m === 'POST') {
                return $replays[min($posts++, count($replays) - 1)];
            }
            return $streams[min($gets++, count($streams) - 1)];
        };
        $cfg = new HttpClientConfig(base_url: 'https://acme.api-de01.k9o.io', api_key: 'k', project_slug: 'portal', transport: $transport);
        $r = new \ReflectionClass(K9oClient::class);
        $c = $r->newInstanceWithoutConstructor();
        $r->getConstructor()->invoke($c, $cfg);
        return $c;
    }

    /** @return list<array<string,mixed>> */
    private function take(\Generator $g, int $n): array
    {
        $out = [];
        foreach ($g as $e) {
            $out[] = $e;
            if (count($out) >= $n) {
                break;
            }
        }
        return $out;
    }

    private function gets(): array
    {
        return array_values(array_filter($this->calls, static fn (array $c): bool => $c['method'] === 'GET'));
    }

    private static function last_event_id(array $call): ?string
    {
        foreach ($call['headers'] as $h) {
            if (stripos($h, 'last-event-id:') === 0) {
                return trim(substr($h, 14));
            }
        }
        return null;
    }

    private static function query(array $call): array
    {
        parse_str((string) parse_url($call['url'], PHP_URL_QUERY), $q);
        return $q;
    }

    public function testEventCarriesTheFiveFieldsFlattenedFromThePayload(): void
    {
        // A frame captured live from the gateway.
        $raw = "retry: 1000\n:ok\n\nid: evt_TqfKnZdBRtggfnwJvuvroU\nevent: data.write.forge.scheduled_trigger.created\ndata: {\"topic\":\"audit.project.data.write.forge.scheduled_trigger.created\",\"eventType\":\"data.write.forge.scheduled_trigger.created\",\"payload\":{\"auditEventId\":\"evt_UNs3pW7TSadU\",\"type\":\"data.write.forge.scheduled_trigger.created\",\"actorType\":\"user\",\"occurredAt\":\"2026-10-27T19:31:40.636Z\",\"outcome\":null},\"occurredAt\":\"2026-10-27T19:31:40.636Z\",\"eventId\":\"evt_TqfKnZdBRtggfnwJvuvroU\"}\n\n";
        $c = $this->client([['status' => 200, 'body' => $raw, 'error' => '', 'location' => null]]);
        $e = $this->take($c->audit->tail(), 1)[0];
        $this->assertSame(['auditEventId', 'type', 'actorType', 'occurredAt', 'outcome', 'eventId'], array_keys($e));
        $this->assertSame('evt_UNs3pW7TSadU', $e['auditEventId'], 'the audit id comes from the payload, not the SSE id');
        $this->assertSame('data.write.forge.scheduled_trigger.created', $e['type']);
        $this->assertSame('user', $e['actorType']);
        $this->assertSame('2026-10-27T19:31:40.636Z', $e['occurredAt']);
        $this->assertNull($e['outcome']);
        $this->assertSame('evt_TqfKnZdBRtggfnwJvuvroU', $e['eventId']);
        $call = $this->calls[0];
        $this->assertSame('GET', $call['method']);
        $this->assertSame('/@portal/realtime/subscribe', parse_url($call['url'], PHP_URL_PATH));
        $this->assertSame(['topic' => 'audit.project.*'], self::query($call));
        $this->assertNull(self::last_event_id($call));
    }

    public function testExtraFieldsOfTheFrameAndPayloadAreNotPassedOn(): void
    {
        $c = $this->client([self::stream(self::frame('evt_a1', 'data.write.access', ['secret' => 1, 'outcome' => 'success']))]);
        $e = $this->take($c->audit->tail(), 1)[0];
        $this->assertSame(['auditEventId', 'type', 'actorType', 'occurredAt', 'outcome', 'eventId'], array_keys($e));
        $this->assertSame('success', $e['outcome']);
    }

    public function testOneTypeSubscribesToItsTopic(): void
    {
        $c = $this->client([self::stream(self::frame('evt_a1', 'auth.sign_in'))]);
        $this->take($c->audit->tail(['types' => ['auth.sign_in']]), 1);
        $this->assertSame(['topic' => 'audit.project.auth.sign_in'], self::query($this->calls[0]));
    }

    public function testSeveralTypesUseTheWildcardTopicAndFilterHere(): void
    {
        $c = $this->client([self::stream(self::frame('evt_a', 'auth.sign_in'), self::frame('evt_b', 'data.write.access'), self::frame('evt_c', 'vault.secret.read'), self::frame('evt_d', 'auth.sign_in'))]);
        $events = $this->take($c->audit->tail(['types' => ['auth.sign_in', 'vault.secret.read']]), 3);
        $this->assertSame(['evt_a', 'evt_c', 'evt_d'], array_column($events, 'auditEventId'));
        $this->assertSame(['topic' => 'audit.project.*'], self::query($this->calls[0]));
    }

    public function testReconnectsWithLastEventIdAndDropsDuplicatesAndHeartbeats(): void
    {
        $c = $this->client([
            self::stream(self::frame('evt_a'), ":hb\n\n", self::frame('evt_b')),
            self::stream(self::frame('evt_a'), self::frame('evt_b'), self::frame('evt_c')),
        ]);
        $events = $this->take($c->audit->tail(), 3);
        $this->assertSame(['evt_a', 'evt_b', 'evt_c'], array_column($events, 'auditEventId'));
        $gets = $this->gets();
        $this->assertCount(2, $gets);
        // Last-Event-ID is the frame's SSE id, never the audit event id.
        $this->assertSame('pub_evt_b', self::last_event_id($gets[1]));
    }

    public function testFramesWithoutAnAuditEventIdAreSkipped(): void
    {
        $c = $this->client([['status' => 200, 'body' => "data: {\"x\":1}\n\ndata: {\"type\":\"t\"}\n\n" . self::frame('evt_a'), 'error' => '', 'location' => null]]);
        $this->assertSame(['evt_a'], array_column($this->take($c->audit->tail(), 1), 'auditEventId'));
    }

    public function testResyncReplayLedgerCatchesUpThroughReplayThenContinues(): void
    {
        $resync = ['status' => 200, 'body' => "event: resync\ndata: {\"reason\":\"cursor-unknown\",\"action\":\"replay-ledger\"}\n\n", 'error' => '', 'location' => null];
        $c = $this->client(
            [self::stream(self::frame('evt_a'), self::frame('evt_b')), $resync, self::stream(self::frame('evt_d'), self::frame('evt_e'))],
            [
                self::page([self::ledger('evt_c', 'data.write.access', '3'), self::ledger('evt_d', 'warden.checkpoint', '4')], true, '4'),
                self::page([], false, null),
            ]
        );
        $calls = [];
        $events = $this->take($c->audit->tail(['on_resync' => function (array $r) use (&$calls): void {
            $calls[] = $r;
        }]), 5);
        // evt_d came by replay first; the live copy of it and the live evt_e are not delivered twice.
        $this->assertSame(['evt_a', 'evt_b', 'evt_c', 'evt_d', 'evt_e'], array_column($events, 'auditEventId'));
        $this->assertSame('warden.checkpoint', $events[3]['type']);
        $this->assertSame(['auditEventId', 'type', 'actorType', 'occurredAt', 'outcome', 'sequence'], array_keys($events[2]));
        $this->assertSame('3', $events[2]['sequence']);
        $this->assertSame([['reason' => 'cursor-unknown', 'action' => 'replay-ledger']], $calls);

        $posts = array_values(array_filter($this->calls, static fn (array $x): bool => $x['method'] === 'POST'));
        $this->assertCount(2, $posts, 'paged while hasMore');
        $this->assertSame('/@portal/realtime/replay', parse_url($posts[0]['url'], PHP_URL_PATH));
        $this->assertSame('{"topic":"audit.project.*","afterAuditEventId":"evt_b","limit":10000}', $posts[0]['body']);
        $this->assertSame('{"topic":"audit.project.*","afterAuditEventId":"evt_d","limit":10000}', $posts[1]['body']);
        // After a resync the tail reconnects fresh (no Last-Event-ID), before the replay runs.
        $gets = $this->gets();
        $this->assertCount(3, $gets);
        $this->assertSame('pub_evt_b', self::last_event_id($gets[1]));
        $this->assertNull(self::last_event_id($gets[2]));
        $methods = array_column($this->calls, 'method');
        $this->assertSame(['GET', 'GET', 'GET', 'POST', 'POST'], $methods);
    }

    public function testResyncCatchUpHonoursTheTypeFilterAndTheTopic(): void
    {
        $resync = ['status' => 200, 'body' => "event: resync\ndata: {\"reason\":\"cursor-unknown\",\"action\":\"replay-ledger\"}\n\n", 'error' => '', 'location' => null];
        $c = $this->client(
            [self::stream(self::frame('evt_a', 'auth.sign_in')), $resync, self::stream(self::frame('evt_z', 'auth.sign_in'))],
            [self::replay_answer(self::ledger('evt_b', 'data.write.access'), self::ledger('evt_c', 'auth.sign_in'))]
        );
        $events = $this->take($c->audit->tail(['types' => ['auth.sign_in']]), 3);
        $this->assertSame(['evt_a', 'evt_c', 'evt_z'], array_column($events, 'auditEventId'));
        $posts = array_values(array_filter($this->calls, static fn (array $x): bool => $x['method'] === 'POST'));
        $this->assertStringContainsString('"topic":"audit.project.auth.sign_in"', (string) $posts[0]['body']);
    }

    public function testReplayAnswerWithoutCursorFieldsIsAccepted(): void
    {
        $resync = ['status' => 200, 'body' => "event: resync\ndata: {\"action\":\"replay-ledger\"}\n\n", 'error' => '', 'location' => null];
        $wrapped = ['status' => 200, 'body' => json_encode(['data' => ['events' => [self::ledger('evt_b')]], 'meta' => new \stdClass()]), 'error' => '', 'location' => null];
        $c = $this->client([self::stream(self::frame('evt_a')), $resync, self::stream(self::frame('evt_c'))], [$wrapped]);
        $this->assertSame(['evt_a', 'evt_b', 'evt_c'], array_column($this->take($c->audit->tail(), 3), 'auditEventId'));
    }

    public function testResyncOtherThanReplayLedgerDoesNotReplay(): void
    {
        $resync = ['status' => 200, 'body' => "event: resync\ndata: {\"reason\":\"x\",\"action\":\"reread-source\"}\n\n", 'error' => '', 'location' => null];
        $c = $this->client([self::stream(self::frame('evt_a')), $resync, self::stream(self::frame('evt_b'))]);
        $this->assertSame(['evt_a', 'evt_b'], array_column($this->take($c->audit->tail(), 2), 'auditEventId'));
        $this->assertSame([], array_filter($this->calls, static fn (array $x): bool => $x['method'] === 'POST'));
    }

    public function testResyncBeforeAnyEventHasNothingToReplayFrom(): void
    {
        $resync = ['status' => 200, 'body' => "event: resync\ndata: {\"action\":\"replay-ledger\"}\n\n", 'error' => '', 'location' => null];
        $c = $this->client([$resync, self::stream(self::frame('evt_a'))]);
        $this->assertSame(['evt_a'], array_column($this->take($c->audit->tail(), 1), 'auditEventId'));
        $this->assertSame([], array_filter($this->calls, static fn (array $x): bool => $x['method'] === 'POST'));
    }

    public function testReplayErrorDuringCatchUpIsThrown(): void
    {
        $resync = ['status' => 200, 'body' => "event: resync\ndata: {\"action\":\"replay-ledger\"}\n\n", 'error' => '', 'location' => null];
        $c = $this->client([self::stream(self::frame('evt_a')), $resync], [['status' => 400, 'body' => '{"code":"K9O_INVALID_CURSOR","message":"unknown id"}', 'error' => '', 'location' => null]]);
        try {
            $this->take($c->audit->tail(), 3);
            $this->fail('expected KError');
        } catch (KError $e) {
            $this->assertSame('K9O_INVALID_CURSOR', $e->code);
        }
    }

    private static function resync(): array
    {
        return ['status' => 200, 'body' => "event: resync\ndata: {\"reason\":\"cursor-unknown\",\"action\":\"replay-ledger\"}\n\n", 'error' => '', 'location' => null];
    }

    public function testEventPublishedAfterTheReplayEndsButBeforeTheFreshStreamIsNotLostAndComesOnce(): void
    {
        // evt_e happened after the replay's last event (evt_c); the fresh stream was opened first and its backlog has it.
        $c = $this->client(
            [self::stream(self::frame('evt_a')), self::resync(), self::stream(self::frame('evt_b'), self::frame('evt_c'), self::frame('evt_e'), self::frame('evt_f'))],
            [self::replay_answer(self::ledger('evt_b', 'data.write.access', '2'), self::ledger('evt_c', 'data.write.access', '3'))]
        );
        $events = $this->take($c->audit->tail(), 5);
        $this->assertSame(['evt_a', 'evt_b', 'evt_c', 'evt_e', 'evt_f'], array_column($events, 'auditEventId'));
        $this->assertSame(['GET', 'GET', 'GET', 'POST'], array_column($this->calls, 'method'), 'the fresh stream opens before the replay');
    }

    public function testFramesBufferedDuringReplayComeAfterTheReplayEventsDeduped(): void
    {
        $c = $this->client(
            [self::stream(self::frame('evt_a')), self::resync(), self::stream(self::frame('evt_c'), self::frame('evt_d'))],
            [self::replay_answer(self::ledger('evt_b', 'data.write.access', '2'), self::ledger('evt_c', 'data.write.access', '3'))]
        );
        $events = $this->take($c->audit->tail(), 4);
        $this->assertSame(['evt_a', 'evt_b', 'evt_c', 'evt_d'], array_column($events, 'auditEventId'));
        $this->assertArrayHasKey('sequence', $events[2]);
        $this->assertArrayNotHasKey('sequence', $events[3]);
    }

    public function testDoubleResyncBacksOffAndDoesNotSpin(): void
    {
        $saved = Realtime::$default_retry_ms;
        Realtime::$default_retry_ms = 30;
        try {
            $c = $this->client(
                [self::stream(self::frame('evt_a')), self::resync(), self::resync(), self::resync(), self::stream(self::frame('evt_b'))],
                [self::replay_answer()]
            );
            $t = microtime(true);
            $events = $this->take($c->audit->tail(), 2);
            $elapsed = microtime(true) - $t;
        } finally {
            Realtime::$default_retry_ms = $saved;
        }
        $this->assertSame(['evt_a', 'evt_b'], array_column($events, 'auditEventId'));
        $this->assertCount(5, $this->gets());
        // pauses: 30 (first resync) + 60 + 120 (repeats) = at least 200 ms; a spin would take almost nothing.
        $this->assertGreaterThan(0.18, $elapsed);
    }

    public function testReplayDefaultLimitIs1000AndBoundsAreChecked(): void
    {
        $c = $this->client([], [self::replay_answer()]);
        $c->audit->replay('audit.project.*', 'evt_b');
        $this->assertSame('{"topic":"audit.project.*","afterAuditEventId":"evt_b","limit":1000}', $this->calls[0]['body']);
        $c->audit->replay('audit.project.*', null, null, 10000);
        $this->assertSame('{"topic":"audit.project.*","limit":10000}', $this->calls[1]['body']);
        $n = count($this->calls);
        foreach ([10001, 0] as $bad) {
            try {
                $c->audit->replay('audit.project.*', null, null, $bad);
                $this->fail('expected KError');
            } catch (KError $e) {
                $this->assertSame('K9O_INVALID_FIELD_VALUE', $e->code);
            }
        }
        $this->assertCount($n, $this->calls);
    }

    public function testLeadingHeadResyncOnAFreshConnectionIsInformational(): void
    {
        $head = "event: resync\ndata: {\"reason\":\"cursor-evicted\",\"head\":75,\"action\":\"replay-ledger\"}\n\n";
        $c = $this->client([['status' => 200, 'body' => "retry: 1000\n:ok\n\n" . $head . self::frame('evt_a') . self::frame('evt_b'), 'error' => '', 'location' => null]]);
        $calls = [];
        $events = $this->take($c->audit->tail(['on_resync' => function (array $r) use (&$calls): void {
            $calls[] = $r;
        }]), 2);
        $this->assertSame(['evt_a', 'evt_b'], array_column($events, 'auditEventId'));
        $this->assertSame([], $calls);
        $this->assertCount(1, $this->gets());
        $this->assertSame([], array_filter($this->calls, static fn (array $x): bool => $x['method'] === 'POST'));
    }

    public function testNoAccessIsThrownOnce(): void
    {
        $c = $this->client([['status' => 403, 'body' => '{"code":"K9O_RBAC_DENY","message":"no audit access"}', 'error' => '', 'location' => null]]);
        try {
            $this->take($c->audit->tail(), 1);
            $this->fail('expected KError');
        } catch (KError $e) {
            $this->assertSame('K9O_RBAC_DENY', $e->code);
            $this->assertSame(403, $e->status);
        }
        $this->assertCount(1, $this->calls);
    }

    public function testServerErrorsAreRetried(): void
    {
        $c = $this->client([
            ['status' => 503, 'body' => '{"code":"K9O_UPSTREAM_UNAVAILABLE","message":"x"}', 'error' => '', 'location' => null],
            ['status' => 0, 'body' => '', 'error' => 'boom', 'location' => null],
            self::stream(self::frame('evt_a')),
        ]);
        $this->assertSame(['evt_a'], array_column($this->take($c->audit->tail(), 1), 'auditEventId'));
        $this->assertCount(3, $this->calls);
    }

    public function testOptionChecks(): void
    {
        $c = $this->client([self::stream(self::frame('evt_a'))]);
        foreach ([['types' => 'auth.sign_in'], ['types' => ['']], ['types' => ['auth.*']], ['types' => [1]], ['signal' => 1]] as $opts) {
            try {
                $c->audit->tail($opts);
                $this->fail('expected KError');
            } catch (KError $e) {
                $this->assertSame('K9O_INVALID_FIELD_VALUE', $e->code);
            }
        }
        $this->assertSame([], $this->calls);
    }

    public function testTailNeedsAProject(): void
    {
        $cfg = new HttpClientConfig(base_url: 'https://acme.api-de01.k9o.io', api_key: 'k');
        $r = new \ReflectionClass(K9oClient::class);
        $c = $r->newInstanceWithoutConstructor();
        $r->getConstructor()->invoke($c, $cfg);
        $this->expectException(KError::class);
        $c->audit->tail();
    }

    // ---- replay ---------------------------------------------------------------------------------------------

    public function testReplayWire(): void
    {
        $c = $this->client([], [self::page([self::ledger('evt_c', 'data.write.pulse_stream.created', '12')], true, '12'), self::page([])]);
        $r = $c->audit->replay('audit.project.*', 'evt_b', null, 500);
        $this->assertSame('POST', $this->calls[0]['method']);
        $this->assertSame('/@portal/realtime/replay', parse_url($this->calls[0]['url'], PHP_URL_PATH));
        $this->assertSame('{"topic":"audit.project.*","afterAuditEventId":"evt_b","limit":500}', $this->calls[0]['body']);
        $this->assertInstanceOf(\K9o\AuditReplayPage::class, $r);
        $this->assertSame([['auditEventId' => 'evt_c', 'type' => 'data.write.pulse_stream.created', 'actorType' => 'user', 'occurredAt' => '2026-10-27T10:20:38.969Z', 'outcome' => null, 'sequence' => '12']], $r->events);
        $this->assertSame('12', $r->next_cursor);
        $this->assertTrue($r->has_more);

        $r2 = $c->audit->replay('audit.project.*', null, 0, 3, '200');
        $this->assertSame('{"topic":"audit.project.*","fromSequence":0,"untilSequence":"200","limit":3}', $this->calls[1]['body']);
        $this->assertSame([], $r2->events);
        $this->assertNull($r2->next_cursor);
        $this->assertFalse($r2->has_more);
    }

    public function testReplayDecodesTheRealAnswerShape(): void
    {
        $body = '{"data":{"topic":"audit.project.*","events":[{"sequence":"1","topic":"audit.project.data.write.pulse_stream.created","eventType":"data.write.pulse_stream.created","payload":{"auditEventId":"evt_UGgF77wit3Xx","type":"data.write.pulse_stream.created","actorType":"user","occurredAt":"2026-10-27T18:02:11.120Z","outcome":null},"occurredAt":"2026-10-27T18:02:11.120Z"}],"nextCursor":null,"hasMore":true},"meta":{}}';
        $c = $this->client([], [['status' => 200, 'body' => $body, 'error' => '', 'location' => null]]);
        $r = $c->audit->replay('audit.project.*', null, 0, 3);
        $this->assertSame('{"topic":"audit.project.*","fromSequence":0,"limit":3}', $this->calls[0]['body']);
        $this->assertSame('evt_UGgF77wit3Xx', $r->events[0]['auditEventId']);
        $this->assertSame('data.write.pulse_stream.created', $r->events[0]['type']);
        $this->assertSame('1', $r->events[0]['sequence']);
        $this->assertTrue($r->has_more);
    }

    public function testReplayChecks(): void
    {
        $c = $this->client([], [self::replay_answer()]);
        foreach ([
            fn () => $c->audit->replay(''),
            fn () => $c->audit->replay('audit.project.*', 'bad id'),
            fn () => $c->audit->replay('audit.project.*', null, -1),
            fn () => $c->audit->replay('audit.project.*', null, 'abc'),
            fn () => $c->audit->replay('audit.project.*', null, null, 10001),
        ] as $f) {
            try {
                $f();
                $this->fail('expected KError');
            } catch (KError $e) {
                $this->assertSame('K9O_INVALID_FIELD_VALUE', $e->code);
            }
        }
        $this->assertSame([], $this->calls);
    }

    public function testReplayUnknownCursorAndNoAccessAreKErrors(): void
    {
        foreach ([[400, 'K9O_INVALID_CURSOR'], [403, 'K9O_RBAC_DENY']] as [$status, $code]) {
            $c = $this->client([], [['status' => $status, 'body' => '{"code":"' . $code . '","message":"x"}', 'error' => '', 'location' => null]]);
            try {
                $c->audit->replay('audit.project.*', 'evt_zzz');
                $this->fail('expected KError');
            } catch (KError $e) {
                $this->assertSame($code, $e->code);
            }
        }
    }

    // ---- idle timeout -----------------------------------------------------------------------------------------

    public function testIdleConnectionIsAbandonedAndResumedFromTheLastEvent(): void
    {
        if (!function_exists('proc_open')) {
            $this->markTestSkipped('proc_open unavailable');
        }
        $dir = sys_get_temp_dir() . '/k9o-audit-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir . '/server.php', <<<'PHP'
<?php
$port = (int) $argv[1];
$dir = $argv[2];
$srv = stream_socket_server("tcp://127.0.0.1:$port");
file_put_contents("$dir/ready", "1");
$n = 0;
$held = [];
$frame = fn (string $id) => "id: pub_$id\nevent: auth.sign_in\ndata: {\"topic\":\"audit.project.auth.sign_in\",\"eventType\":\"auth.sign_in\",\"payload\":{\"auditEventId\":\"$id\",\"type\":\"auth.sign_in\",\"actorType\":\"user\",\"occurredAt\":\"x\",\"outcome\":null},\"occurredAt\":\"x\",\"eventId\":\"pub_$id\"}\n\n";
while (true) {
    $c = stream_socket_accept($srv, 60);
    if ($c === false) {
        exit(0);
    }
    $req = '';
    while (!str_contains($req, "\r\n\r\n")) {
        $chunk = fread($c, 8192);
        if ($chunk === '' || $chunk === false) {
            break;
        }
        $req .= $chunk;
    }
    $n++;
    $last = preg_match('/^last-event-id:\s*(\S+)/mi', $req, $m) ? $m[1] : '';
    file_put_contents("$dir/last-id-$n", $last);
    fwrite($c, "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nConnection: close\r\n\r\nretry: 1\n:ok\n\n");
    if ($n === 1) {
        fwrite($c, $frame('evt_a'));
        $held[] = $c; // then silence
    } else {
        fwrite($c, $frame('evt_b'));
        fclose($c);
    }
}
PHP);
        $sock = stream_socket_server('tcp://127.0.0.1:0', $en, $es);
        $port = (int) substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
        fclose($sock);
        $proc = proc_open([PHP_BINARY, $dir . '/server.php', (string) $port, $dir], [1 => ['file', (PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null'), 'w'], 2 => ['file', (PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null'), 'w']], $pipes);
        try {
            for ($i = 0; $i < 100 && !file_exists($dir . '/ready'); $i++) {
                usleep(50000);
            }
            $cfg = new HttpClientConfig(base_url: "http://127.0.0.1:$port", api_key: 'k', project_slug: 'portal');
            $c = new \K9o\Audit($cfg);
            $t0 = microtime(true);
            $events = $this->take($c->tail(['idle_timeout_ms' => 500]), 2);
            $this->assertSame(['evt_a', 'evt_b'], array_column($events, 'auditEventId'));
            $this->assertLessThan(5.0, microtime(true) - $t0);
            $this->assertSame('pub_evt_a', file_get_contents($dir . '/last-id-2'));
        } finally {
            proc_terminate($proc);
            proc_close($proc);
            foreach (glob($dir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
    }
}
