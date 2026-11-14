<?php

declare(strict_types=1);

namespace K9o\Tests;

use K9o\HttpClientConfig;
use K9o\K9oClient;
use K9o\KError;
use K9o\RealtimeReplayPage;
use PHPUnit\Framework\TestCase;

/** client->realtime->replay: wire, validation, decoding, errors. */
final class RealtimeReplayTest extends TestCase
{
    /** @var list<array{method:string,url:string,body:?string}> */
    private array $calls = [];

    /** @param array<string,mixed> $answer */
    private function client(array $answer, bool $project = true): K9oClient
    {
        $this->calls = [];
        $transport = function (string $m, string $u, array $h, ?string $b) use ($answer): array {
            $this->calls[] = ['method' => $m, 'url' => $u, 'body' => $b];
            return $answer + ['error' => '', 'location' => null];
        };
        $cfg = new HttpClientConfig(base_url: 'https://acme.example.test', api_key: 'k', project_slug: $project ? 'portal' : null, transport: $transport);
        $r = new \ReflectionClass(K9oClient::class);
        $c = $r->newInstanceWithoutConstructor();
        $r->getConstructor()->invoke($c, $cfg);
        return $c;
    }

    /** @param array<string,mixed> $data */
    private static function ok(array $data): array
    {
        return ['status' => 200, 'body' => json_encode(['data' => $data, 'meta' => new \stdClass()])];
    }

    public function testWire(): void
    {
        $c = $this->client(self::ok(['topic' => 'audit.project.*', 'events' => [], 'nextCursor' => null, 'hasMore' => false]));
        $c->realtime->replay('audit.project.*', ['from_sequence' => 0, 'until_sequence' => '200', 'limit' => 3, 'after_audit_event_id' => 'evt_b']);
        $this->assertSame('POST', $this->calls[0]['method']);
        $this->assertSame('/@portal/realtime/replay', parse_url($this->calls[0]['url'], PHP_URL_PATH));
        $this->assertSame('{"topic":"audit.project.*","fromSequence":0,"untilSequence":"200","afterAuditEventId":"evt_b","limit":3}', $this->calls[0]['body']);
    }

    public function testTopicOnlySendsNoLimit(): void
    {
        $c = $this->client(self::ok(['topic' => 'collections.docs.*', 'events' => [], 'nextCursor' => null, 'hasMore' => false]));
        $c->realtime->replay('collections.docs.*');
        $this->assertSame('{"topic":"collections.docs.*"}', $this->calls[0]['body']);
    }

    public function testDecodesEventsInTheSubscribeShape(): void
    {
        $c = $this->client(self::ok(['topic' => 'audit.project.*', 'hasMore' => true, 'nextCursor' => '12', 'events' => [
            ['sequence' => '12', 'topic' => 'audit.project.auth.sign_in', 'eventType' => 'auth.sign_in', 'payload' => ['auditEventId' => 'evt_c'], 'occurredAt' => '2026-10-27T10:20:38.969Z'],
            ['sequence' => 13, 'topic' => 'collections.docs.row_inserted', 'eventType' => 'row_inserted', 'payload' => ['id' => 'r1'], 'occurredAt' => '2026-10-27T10:20:39.000Z', 'eventId' => 'pub_1'],
            ['payload' => 'no event type'],
            'junk',
        ]]));
        $page = $c->realtime->replay('audit.project.*');
        $this->assertInstanceOf(RealtimeReplayPage::class, $page);
        $this->assertSame([
            ['topic' => 'audit.project.auth.sign_in', 'eventType' => 'auth.sign_in', 'payload' => ['auditEventId' => 'evt_c'], 'occurredAt' => '2026-10-27T10:20:38.969Z', 'eventId' => 'evt_c', 'sequence' => '12'],
            ['topic' => 'collections.docs.row_inserted', 'eventType' => 'row_inserted', 'payload' => ['id' => 'r1'], 'occurredAt' => '2026-10-27T10:20:39.000Z', 'eventId' => 'pub_1', 'sequence' => '13'],
        ], $page->events);
        $this->assertSame('12', $page->next_cursor);
        $this->assertTrue($page->has_more);
        $this->assertNull($page->resync);
    }

    public function testNonAuditTopicAnswersResync(): void
    {
        $c = $this->client(self::ok(['topic' => 'collections.docs.*', 'events' => [], 'nextCursor' => null, 'hasMore' => false, 'resync' => 'reread-source']));
        $page = $c->realtime->replay('collections.docs.*');
        $this->assertSame([], $page->events);
        $this->assertNull($page->next_cursor);
        $this->assertFalse($page->has_more);
        $this->assertSame('reread-source', $page->resync);
    }

    /** @return array<string, array{0: string, 1: array<string,mixed>, 2: string}> */
    public static function badInputs(): array
    {
        return [
            'empty topic' => ['', [], 'topic'],
            'long topic' => [str_repeat('a', 201), [], 'topic'],
            'limit 0' => ['t', ['limit' => 0], 'limit'],
            'limit 10001' => ['t', ['limit' => 10001], 'limit'],
            'limit string' => ['t', ['limit' => '5'], 'limit'],
            'negative from' => ['t', ['from_sequence' => -1], 'from_sequence'],
            'bad until' => ['t', ['until_sequence' => '1x'], 'until_sequence'],
            'float from' => ['t', ['from_sequence' => 1.5], 'from_sequence'],
            'bad after id' => ['t', ['after_audit_event_id' => 'pub_1'], 'after_audit_event_id'],
            'unknown option' => ['t', ['cursor' => 'x'], 'cursor'],
        ];
    }

    /** @param array<string,mixed> $options */
    #[\PHPUnit\Framework\Attributes\DataProvider('badInputs')]
    public function testBadInputIsRefusedBeforeSending(string $topic, array $options, string $field): void
    {
        $c = $this->client(self::ok([]));
        try {
            $c->realtime->replay($topic, $options);
            $this->fail('expected KError');
        } catch (KError $e) {
            $this->assertSame('K9O_INVALID_FIELD_VALUE', $e->code);
            $this->assertSame($field, $e->context['field'] ?? null);
        }
        $this->assertSame([], $this->calls);
    }

    public function testLimitBoundsAreAccepted(): void
    {
        $c = $this->client(self::ok(['events' => []]));
        $c->realtime->replay('t', ['limit' => 1]);
        $c->realtime->replay('t', ['limit' => 10000]);
        $this->assertCount(2, $this->calls);
    }

    public function testNeedsAProject(): void
    {
        $c = $this->client(self::ok([]), false);
        try {
            $c->realtime->replay('audit.project.*');
            $this->fail('expected KError');
        } catch (KError $e) {
            $this->assertSame('K9O_MISSING_PROJECT_CONTEXT', $e->code);
        }
        $this->assertSame([], $this->calls);
    }

    public function testGatewayErrorsArriveAsKError(): void
    {
        foreach ([[403, 'K9O_RBAC_DENY'], [400, 'K9O_INVALID_CURSOR']] as [$status, $code]) {
            $c = $this->client(['status' => $status, 'body' => json_encode(['code' => $code, 'message' => 'no', 'context' => new \stdClass()])]);
            try {
                $c->realtime->replay('audit.project.*');
                $this->fail('expected KError');
            } catch (KError $e) {
                $this->assertSame($code, $e->code);
                $this->assertSame($status, $e->status);
            }
        }
    }

    public function testAnswerWithoutAnObjectIsAnInternalError(): void
    {
        $this->expectException(KError::class);
        $c = $this->client(['status' => 200, 'body' => json_encode(['data' => [1, 2], 'meta' => new \stdClass()])]);
        $c->realtime->replay('audit.project.*');
    }
}
