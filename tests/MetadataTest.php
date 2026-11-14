<?php

declare(strict_types=1);

namespace K9o\Tests;

use K9o\HttpClientConfig;
use K9o\K9oClient;
use K9o\KError;
use K9o\Realtime;
use PHPUnit\Framework\TestCase;

/** metadata: wire shape, prefixing, client-side checks, error decoding and the live feed. */
final class MetadataTest extends TestCase
{
    private const META = '"meta":{"requestId":"req_1","traceId":"trace_1","cursor":{"next":null}}';
    private const ROWS = '{"data":['
        . '{"surface":"collection:posts","scope":"posts","recordId":"p1","metadata":{"title":"Quarterly report","tags":["pinned","finance"],"priority":3,"embedding":"[1,0,0]"}},'
        . '{"surface":"collection:posts","scope":"posts","recordId":"p3","metadata":{"title":"Budget draft"}}'
        . '],' . self::META . '}';

    /** @var list<array{method:string,url:string,body:?string}> */
    private array $calls = [];
    private int $saved_retry;

    protected function setUp(): void
    {
        $this->saved_retry = Realtime::$default_retry_ms;
        Realtime::$default_retry_ms = 1;
    }

    protected function tearDown(): void
    {
        Realtime::$default_retry_ms = $this->saved_retry;
    }

    private function client(string $body, int $status = 200): K9oClient
    {
        $this->calls = [];
        $transport = function (string $m, string $u, array $h, ?string $b) use ($body, $status): array {
            $this->calls[] = ['method' => $m, 'url' => $u, 'body' => $b];
            return ['status' => $status, 'body' => $body, 'location' => null, 'error' => ''];
        };
        return $this->build(new HttpClientConfig(base_url: 'https://acme.api-de01.k9o.io', api_key: 'k', project_slug: 'portal', transport: $transport));
    }

    private function build(HttpClientConfig $cfg): K9oClient
    {
        $r = new \ReflectionClass(K9oClient::class);
        $c = $r->newInstanceWithoutConstructor();
        $r->getConstructor()->invoke($c, $cfg);
        return $c;
    }

    /** @param array<string, mixed>|null $body */
    private function assertSent(string $method, string $path, ?array $body, ?array $query = null): void
    {
        $this->assertCount(1, $this->calls);
        $call = $this->calls[0];
        $this->assertSame($method, $call['method']);
        $this->assertSame($path, parse_url($call['url'], PHP_URL_PATH));
        if ($query !== null) {
            parse_str((string) parse_url($call['url'], PHP_URL_QUERY), $q);
            $this->assertSame($query, $q);
        }
        $this->assertSame($body, $call['body'] === null ? null : json_decode($call['body'], true));
    }

    private function assertRefused(string $code, callable $fn): void
    {
        try {
            $fn();
            $this->fail('expected KError');
        } catch (KError $e) {
            $this->assertSame($code, $e->code);
            $this->assertSame([], $this->calls, 'a refused call must send nothing');
        }
    }

    // filter ------------------------------------------------------------------------------------------------------

    public function testFilterPostsQueryPrefixesFieldsAndDecodesRows(): void
    {
        $c = $this->client(self::ROWS);
        $r = $c->metadata->filter(['collection:posts'], [['field' => 'priority', 'op' => 'gte', 'value' => 3], ['field' => 'metadata.tags', 'op' => 'contains', 'value' => 'finance']], 50);
        $this->assertSent('POST', '/@portal/metadata/query', [
            'surfaces' => ['collection:posts'],
            'where' => [['field' => 'metadata.priority', 'op' => 'gte', 'value' => 3], ['field' => 'metadata.tags', 'op' => 'contains', 'value' => 'finance']],
            'limit' => 50,
        ]);
        $this->assertSame('p1', $r->data[0]['recordId']);
        $this->assertSame(['pinned', 'finance'], $r->data[0]['metadata']['tags']);
        $this->assertNull($r->meta->cursor->next);
    }

    public function testFilterSendsOnlyWhatWasGivenAndPagesWithCursor(): void
    {
        $c = $this->client('{"data":[],"meta":{"cursor":{"next":"cGdfMg"}}}');
        $r = $c->metadata->filter(['collection:posts']);
        $this->assertSent('POST', '/@portal/metadata/query', ['surfaces' => ['collection:posts']]);
        $this->assertSame('cGdfMg', $r->meta->cursor->next);

        $c = $this->client('{"data":[],"meta":{"cursor":{"next":null}}}');
        $c->metadata->filter(['collection:posts'], null, null, 'cGdfMg');
        $this->assertSent('POST', '/@portal/metadata/query', ['surfaces' => ['collection:posts'], 'cursor' => 'cGdfMg']);
    }

    public function testTelemetryFieldsStayBareAndOthersAreStillPrefixed(): void
    {
        $c = $this->client(self::ROWS);
        $c->metadata->filter(['telemetry:collection.metadata_index_declared'], [
            ['field' => 'createdAt', 'op' => 'gt', 'value' => '2026-10-26T00:00:00Z'],
            ['field' => 'actorId', 'op' => 'eq', 'value' => 'usr_1'],
            ['field' => 'kind', 'op' => 'eq', 'value' => 'x'],
        ]);
        $body = json_decode($this->calls[0]['body'], true);
        $this->assertSame(['createdAt', 'actorId', 'metadata.kind'], array_column($body['where'], 'field'));

        // createdAt is only bare when a telemetry surface is requested.
        $c = $this->client(self::ROWS);
        $c->metadata->filter(['collection:posts'], [['field' => 'createdAt', 'op' => 'gt', 'value' => 'x']]);
        $this->assertSame('metadata.createdAt', json_decode($this->calls[0]['body'], true)['where'][0]['field']);
    }

    public function testFilterAcceptsStorageSurfacesAndTheGatewayAnswers501(): void
    {
        $c = $this->client('{"code":"K9O_NOT_IMPLEMENTED","message":"storage surfaces are not available","context":{"surface":"storage:avatars"}}', 501);
        try {
            $c->metadata->filter(['storage:avatars']);
            $this->fail('expected KError');
        } catch (KError $e) {
            $this->assertSame('K9O_NOT_IMPLEMENTED', $e->code);
            $this->assertSame(501, $e->status);
            $this->assertSame('storage:avatars', $e->context['surface']);
        }
        $this->assertSame(['surfaces' => ['storage:avatars']], json_decode($this->calls[0]['body'], true));
    }

    public function testFilterDecodes413AndNotIndexed(): void
    {
        $c = $this->client('{"code":"K9O_QUERY_RESULT_TOO_LARGE","message":"too many rows","context":{"cap":10000,"surfaces":["collection:a","collection:b"]}}', 413);
        try {
            $c->metadata->filter(['collection:a', 'collection:b'], null, 1000);
            $this->fail('expected KError');
        } catch (KError $e) {
            $this->assertSame('K9O_QUERY_RESULT_TOO_LARGE', $e->code);
            $this->assertSame(413, $e->status);
            $this->assertSame(10000, $e->context['cap']);
        }
        $c = $this->client('{"code":"K9O_METADATA_FIELD_NOT_INDEXED","message":"not declared","context":{"surface":"collection:posts","field":"metadata.secret"},"recommendation":{"declare":"PUT /metadata/index/posts"}}', 400);
        try {
            $c->metadata->filter(['collection:posts'], [['field' => 'secret', 'op' => 'eq', 'value' => 1]]);
            $this->fail('expected KError');
        } catch (KError $e) {
            $this->assertSame('K9O_METADATA_FIELD_NOT_INDEXED', $e->code);
            $this->assertSame(400, $e->status);
            $this->assertSame('metadata.secret', $e->context['field']);
        }
    }

    public function testFilterRefusesBadArgumentsAndSendsNothing(): void
    {
        $c = $this->client(self::ROWS);
        foreach ([[], 'collection:posts', [5]] as $s) {
            $this->assertRefused('K9O_INVALID_FIELD_VALUE', fn () => $c->metadata->filter($s));
        }
        foreach ([['posts'], ['table:posts'], ['collection:'], ['collection:a b'], ['collection:9x'], ['telemetry:']] as $s) {
            $this->assertRefused('K9O_UNKNOWN_SURFACE', fn () => $c->metadata->filter($s));
        }
        foreach ([0, 1001, 1.5, '10', -1] as $limit) {
            $this->assertRefused('K9O_INVALID_FIELD_VALUE', fn () => $c->metadata->filter(['collection:posts'], null, $limit));
        }
        $this->assertRefused('K9O_INVALID_FIELD_VALUE', fn () => $c->metadata->filter(['collection:a', 'collection:b'], null, null, 'cur'));
        $this->assertRefused('K9O_INVALID_FIELD_VALUE', fn () => $c->metadata->filter(['collection:a'], null, null, ''));
        $this->assertRefused('K9O_INVALID_FIELD_VALUE', fn () => $c->metadata->filter(['collection:a'], 'x'));
        $this->assertRefused('K9O_INVALID_FIELD_VALUE', fn () => $c->metadata->filter(['collection:a'], [['field' => 'a', 'op' => 'like', 'value' => 1]]));
        $this->assertRefused('K9O_INVALID_FIELD_VALUE', fn () => $c->metadata->filter(['collection:a'], [['field' => 'a', 'value' => 1]]));
        $this->assertRefused('K9O_INVALID_FIELD_VALUE', fn () => $c->metadata->filter(['collection:a'], [['field' => '', 'op' => 'eq']]));
        $this->assertRefused('K9O_INVALID_FIELD_VALUE', fn () => $c->metadata->filter(['collection:a'], [['eq', 'a', 1]]));
    }

    public function testEveryDocumentedOperatorIsAccepted(): void
    {
        foreach (['eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'contains', 'startsWith', 'endsWith', 'in', 'notIn', 'and', 'or', 'not'] as $op) {
            $c = $this->client(self::ROWS);
            $c->metadata->filter(['collection:posts'], [['field' => 'a', 'op' => $op, 'value' => 1]]);
            $this->assertSame($op, json_decode($this->calls[0]['body'], true)['where'][0]['op']);
        }
    }

    public function testNeedsAProjectSlug(): void
    {
        $cfg = new HttpClientConfig(base_url: 'https://acme.api-de01.k9o.io', api_key: 'k', transport: function () {
            $this->fail('nothing should be sent');
        });
        $c = $this->build($cfg);
        $this->expectException(KError::class);
        $this->expectExceptionMessageMatches('/project_slug/');
        $c->metadata->filter(['collection:posts']);
    }

    // set ---------------------------------------------------------------------------------------------------------

    public function testSetPatchesAndStripsAMetadataPrefix(): void
    {
        $c = $this->client('{"data":{"id":"p2","title":"Team offsite 2027","priority":9,"secret":"s2"},"meta":{"requestId":"req_2"}}');
        $r = $c->metadata->set('posts', 'p/2', ['title' => 'Team offsite 2027', 'metadata.priority' => 9]);
        $this->assertSent('PATCH', '/@portal/metadata/collection/posts/p%2F2', ['metadata' => ['title' => 'Team offsite 2027', 'priority' => 9]]);
        $this->assertSame('s2', $r->data['secret']);
        $this->assertNull($r->meta->cursor);
    }

    public function testSetRefusesBadArgumentsAndSendsNothing(): void
    {
        $c = $this->client('{}');
        $this->assertRefused('K9O_INVALID_FIELD_VALUE', fn () => $c->metadata->set('po sts', 'p1', ['a' => 1]));
        $this->assertRefused('K9O_INVALID_FIELD_VALUE', fn () => $c->metadata->set('posts', '', ['a' => 1]));
        $this->assertRefused('K9O_INVALID_FIELD_VALUE', fn () => $c->metadata->set('posts', 'p1', []));
        $this->assertRefused('K9O_INVALID_FIELD_VALUE', fn () => $c->metadata->set('posts', 'p1', ['a', 'b']));
        $this->assertRefused('K9O_INVALID_FIELD_VALUE', fn () => $c->metadata->set('posts', 'p1', 'x'));
    }

    public function testSetDecodesNotFoundAndNotIndexed(): void
    {
        $c = $this->client('{"code":"K9O_METADATA_FIELD_NOT_INDEXED","message":"not declared","context":{"field":"metadata.nope"}}', 400);
        try {
            $c->metadata->set('posts', 'p1', ['nope' => 1]);
            $this->fail('expected KError');
        } catch (KError $e) {
            $this->assertSame('K9O_METADATA_FIELD_NOT_INDEXED', $e->code);
        }
    }

    // search ------------------------------------------------------------------------------------------------------

    public function testSearchPostsPrefixedFieldAndOptionalLimit(): void
    {
        $c = $this->client(self::ROWS);
        $r = $c->metadata->search('collection:posts', 'body', 'budget', 5);
        $this->assertSent('POST', '/@portal/metadata/search', ['surface' => 'collection:posts', 'field' => 'metadata.body', 'q' => 'budget', 'limit' => 5]);
        $this->assertSame('p3', $r->data[1]['recordId']);

        $c = $this->client(self::ROWS);
        $c->metadata->search('collection:posts', 'metadata.body', 'budget');
        $this->assertSent('POST', '/@portal/metadata/search', ['surface' => 'collection:posts', 'field' => 'metadata.body', 'q' => 'budget']);
    }

    public function testSearchRefusesBadArgumentsAndSendsNothing(): void
    {
        $c = $this->client(self::ROWS);
        $this->assertRefused('K9O_INVALID_FIELD_VALUE', fn () => $c->metadata->search('telemetry:x', 'body', 'q'));
        $this->assertRefused('K9O_INVALID_FIELD_VALUE', fn () => $c->metadata->search('storage:b', 'body', 'q'));
        $this->assertRefused('K9O_UNKNOWN_SURFACE', fn () => $c->metadata->search('posts', 'body', 'q'));
        $this->assertRefused('K9O_INVALID_FIELD_VALUE', fn () => $c->metadata->search('collection:posts', '', 'q'));
        $this->assertRefused('K9O_INVALID_FIELD_VALUE', fn () => $c->metadata->search('collection:posts', 'metadata.', 'q'));
        $this->assertRefused('K9O_INVALID_FIELD_VALUE', fn () => $c->metadata->search('collection:posts', 'body', ''));
        $this->assertRefused('K9O_INVALID_FIELD_VALUE', fn () => $c->metadata->search('collection:posts', 'body', 'q', 0));
        $this->assertRefused('K9O_INVALID_FIELD_VALUE', fn () => $c->metadata->search('collection:posts', 'body', 'q', 1001));
    }

    public function testSearchDecodesEncryptedColumnRefusal(): void
    {
        $c = $this->client('{"code":"K9O_ENCRYPTED_COLUMN_OPERATION_UNSUPPORTED","message":"no search on an encrypted column","context":{"column":"secret","op":"textSearch"}}', 400);
        try {
            $c->metadata->search('collection:posts', 'secret', 'q');
            $this->fail('expected KError');
        } catch (KError $e) {
            $this->assertSame('K9O_ENCRYPTED_COLUMN_OPERATION_UNSUPPORTED', $e->code);
            $this->assertSame('textSearch', $e->context['op']);
        }
    }

    // vectors->nearest --------------------------------------------------------------------------------------------

    public function testNearestPostsEmbeddingAndOptions(): void
    {
        $c = $this->client('{"data":[{"surface":"collection:posts","scope":"posts","recordId":"p1","metadata":{"title":"Quarterly report","embedding":"[1,0,0]"}}],"meta":{"cursor":{"next":null}}}');
        $r = $c->metadata->vectors->nearest('collection:posts', 'embedding', [1, 0.5, 0], 3, 'dot', [['field' => 'priority', 'op' => 'gt', 'value' => 1]]);
        $this->assertSent('POST', '/@portal/metadata/vectors/nearest', [
            'surface' => 'collection:posts', 'column' => 'metadata.embedding', 'embedding' => [1, 0.5, 0],
            'k' => 3, 'metric' => 'dot', 'where' => [['field' => 'metadata.priority', 'op' => 'gt', 'value' => 1]],
        ]);
        $this->assertSame('p1', $r->data[0]['recordId']);
        $this->assertArrayNotHasKey('score', $r->data[0]);

        $c = $this->client('{"data":[],"meta":{}}');
        $c->metadata->vectors->nearest('collection:posts', 'metadata.embedding', [1, 0, 0]);
        $this->assertSent('POST', '/@portal/metadata/vectors/nearest', ['surface' => 'collection:posts', 'column' => 'metadata.embedding', 'embedding' => [1, 0, 0]]);
    }

    public function testNearestRefusesBadArgumentsAndSendsNothing(): void
    {
        $c = $this->client('{}');
        $this->assertRefused('K9O_INVALID_FIELD_VALUE', fn () => $c->metadata->vectors->nearest('telemetry:x', 'e', [1]));
        $this->assertRefused('K9O_INVALID_FIELD_VALUE', fn () => $c->metadata->vectors->nearest('collection:posts', 'e', []));
        $this->assertRefused('K9O_INVALID_FIELD_VALUE', fn () => $c->metadata->vectors->nearest('collection:posts', 'e', 'x'));
        $this->assertRefused('K9O_INVALID_FIELD_VALUE', fn () => $c->metadata->vectors->nearest('collection:posts', 'e', [1, NAN]));
        $this->assertRefused('K9O_INVALID_FIELD_VALUE', fn () => $c->metadata->vectors->nearest('collection:posts', 'e', [1, INF]));
        $this->assertRefused('K9O_INVALID_FIELD_VALUE', fn () => $c->metadata->vectors->nearest('collection:posts', 'e', [1, '2']));
        $this->assertRefused('K9O_INVALID_FIELD_VALUE', fn () => $c->metadata->vectors->nearest('collection:posts', 'e', [1], 0));
        $this->assertRefused('K9O_INVALID_FIELD_VALUE', fn () => $c->metadata->vectors->nearest('collection:posts', 'e', [1], 1001));
        $this->assertRefused('K9O_INVALID_FIELD_VALUE', fn () => $c->metadata->vectors->nearest('collection:posts', 'e', [1], null, 'manhattan'));
        $this->assertRefused('K9O_INVALID_FIELD_VALUE', fn () => $c->metadata->vectors->nearest('collection:posts', 'e', [1], null, null, [['field' => 'a', 'op' => 'bad']]));
        $this->assertRefused('K9O_INVALID_FIELD_VALUE', fn () => $c->metadata->vectors->nearest('collection:posts', '', [1]));
    }

    // index -------------------------------------------------------------------------------------------------------

    public function testIndexGetAndDeclare(): void
    {
        $decl = '{"data":{"collection":"posts","columns":[{"column":"body","indexed":false},{"column":"tags","indexed":true}]},"meta":{"requestId":"req_3"}}';
        $c = $this->client($decl);
        $r = $c->metadata->index->get('posts');
        $this->assertSent('GET', '/@portal/metadata/index/posts', null);
        $this->assertSame('tags', $r->data['columns'][1]['column']);
        $this->assertTrue($r->data['columns'][1]['indexed']);

        $c = $this->client($decl);
        $c->metadata->index->declare('posts', [['column' => 'body'], ['column' => 'tags', 'indexed' => true]]);
        $this->assertSent('PUT', '/@portal/metadata/index/posts', ['columns' => [['column' => 'body'], ['column' => 'tags', 'indexed' => true]]]);

        $c = $this->client($decl);
        $c->metadata->index->declare('posts', []);
        $this->assertSent('PUT', '/@portal/metadata/index/posts', ['columns' => []]);
    }

    public function testDeclareAllowsSixtyFourColumnsAndRefusesMore(): void
    {
        $cols = array_map(fn (int $i) => ['column' => "c$i"], range(1, 64));
        $c = $this->client('{"data":{"collection":"posts","columns":[]},"meta":{}}');
        $c->metadata->index->declare('posts', $cols);
        $this->assertCount(64, json_decode($this->calls[0]['body'], true)['columns']);

        $c = $this->client('{}');
        $this->assertRefused('K9O_INVALID_FIELD_VALUE', fn () => $c->metadata->index->declare('posts', [...$cols, ['column' => 'c65']]));
    }

    public function testDeclareAndGetRefuseBadArgumentsAndSendNothing(): void
    {
        $c = $this->client('{}');
        $this->assertRefused('K9O_INVALID_FIELD_VALUE', fn () => $c->metadata->index->declare('posts', 'body'));
        $this->assertRefused('K9O_INVALID_FIELD_VALUE', fn () => $c->metadata->index->declare('posts', ['body']));
        $this->assertRefused('K9O_INVALID_FIELD_VALUE', fn () => $c->metadata->index->declare('posts', [['column' => 'id']]));
        $this->assertRefused('K9O_INVALID_FIELD_VALUE', fn () => $c->metadata->index->declare('posts', [['column' => 'a b']]));
        $this->assertRefused('K9O_INVALID_FIELD_VALUE', fn () => $c->metadata->index->declare('posts', [['column' => 'a', 'indexed' => 'yes']]));
        $this->assertRefused('K9O_INVALID_FIELD_VALUE', fn () => $c->metadata->index->declare('posts', [['column' => 'a'], ['column' => 'a']]));
        $this->assertRefused('K9O_INVALID_FIELD_VALUE', fn () => $c->metadata->index->declare('bad name', []));
        $this->assertRefused('K9O_INVALID_FIELD_VALUE', fn () => $c->metadata->index->get('../x'));
    }

    public function testDeclareDecodes403And404(): void
    {
        $c = $this->client('{"code":"K9O_COLLECTION_NOT_FOUND","message":"no such collection","context":{}}', 404);
        try {
            $c->metadata->index->declare('ghosts', [['column' => 'a']]);
            $this->fail('expected KError');
        } catch (KError $e) {
            $this->assertSame('K9O_COLLECTION_NOT_FOUND', $e->code);
            $this->assertSame(404, $e->status);
        }
        $c = $this->client('{"code":"K9O_EXTENSION_PERMISSION_DENIED","message":"grant absent","context":{"domain":"documents","reason":"grant_absent"}}', 403);
        try {
            $c->metadata->filter(['collection:posts']);
            $this->fail('expected KError');
        } catch (KError $e) {
            $this->assertSame('K9O_EXTENSION_PERMISSION_DENIED', $e->code);
            $this->assertSame(403, $e->status);
            $this->assertSame('grant_absent', $e->context['reason']);
        }
    }

    // subscribe ---------------------------------------------------------------------------------------------------

    private static function frame(string $id, string $rec = 'p1'): string
    {
        $data = json_encode([
            'topic' => 'collections.posts.row_updated', 'eventType' => 'row_updated',
            'payload' => ['collection' => 'posts', 'id' => $rec], 'occurredAt' => '2026-10-27T10:20:38.969Z', 'eventId' => $id,
        ]);
        return "id: $id\nevent: row_updated\ndata: $data\n\n";
    }

    private static function ok(string ...$frames): array
    {
        return ['status' => 200, 'body' => "retry: 1\n:ok\n\n" . implode('', $frames), 'error' => ''];
    }

    /**
     * @param list<array<string,mixed>> $responses one per connection; the last repeats
     * @param list<array{url:string,headers:list<string>}> $sent
     */
    private function feed_client(array $responses, array &$sent): K9oClient
    {
        $transport = function (string $m, string $u, array $h, ?string $b) use ($responses, &$sent): array {
            $sent[] = ['method' => $m, 'url' => $u, 'headers' => $h];
            return $responses[min(count($sent) - 1, count($responses) - 1)] + ['location' => null];
        };
        return $this->build(new HttpClientConfig(base_url: 'https://acme.api-de01.k9o.io', api_key: 'k', project_slug: 'portal', transport: $transport));
    }

    private static function last_event_id(array $headers): ?string
    {
        foreach ($headers as $h) {
            if (stripos($h, 'last-event-id:') === 0) {
                return trim(substr($h, 14));
            }
        }
        return null;
    }

    private static function query_of(string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        return $q;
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

    public function testSubscribeSendsSurfaceAndYieldsIdOnlyEvents(): void
    {
        $sent = [];
        $c = $this->feed_client([self::ok(self::frame('evt_a', 'p2'))], $sent);
        $e = $this->take($c->metadata->subscribe('collection:posts'), 1)[0];
        $this->assertSame('GET', $sent[0]['method']);
        $this->assertSame('/@portal/metadata/subscribe', parse_url($sent[0]['url'], PHP_URL_PATH));
        $this->assertSame(['surface' => 'collection:posts'], self::query_of($sent[0]['url']));
        $this->assertSame('row_updated', $e['eventType']);
        $this->assertSame(['collection' => 'posts', 'id' => 'p2'], $e['payload']);
        $this->assertSame('evt_a', $e['eventId']);
    }

    public function testSubscribeReconnectsWithLastEventIdAndDropsDuplicates(): void
    {
        $sent = [];
        $c = $this->feed_client([
            self::ok(self::frame('evt_a'), self::frame('evt_b')),
            self::ok(self::frame('evt_a'), self::frame('evt_b'), self::frame('evt_c', 'p3')),
        ], $sent);
        $events = $this->take($c->metadata->subscribe('collection:posts'), 3);
        $this->assertSame(['evt_a', 'evt_b', 'evt_c'], array_column($events, 'eventId'));
        $this->assertNull(self::last_event_id($sent[0]['headers']));
        $this->assertSame('evt_b', self::last_event_id($sent[1]['headers']));
    }

    public function testFromSequenceIsSentOnTheFirstConnectionOnly(): void
    {
        $sent = [];
        $c = $this->feed_client([self::ok(self::frame('evt_a')), self::ok(self::frame('evt_b'))], $sent);
        $this->take($c->metadata->subscribe('collection:posts', ['from_sequence' => 0]), 2);
        $this->assertSame(['surface' => 'collection:posts', 'fromSequence' => '0'], self::query_of($sent[0]['url']));
        $this->assertSame(['surface' => 'collection:posts'], self::query_of($sent[1]['url']));
    }

    public function testResyncCallsHandlerAndTheNextConnectionStartsFresh(): void
    {
        $resync = "event: resync\ndata: {\"reason\":\"cursor-evicted\",\"action\":\"reread-source\"}\n\n";
        $sent = [];
        $c = $this->feed_client([
            self::ok(self::frame('evt_a')),
            ['status' => 200, 'body' => "retry: 1\n" . $resync, 'error' => ''],
            self::ok(self::frame('evt_z')),
        ], $sent);
        $calls = [];
        $events = $this->take($c->metadata->subscribe('collection:posts', ['from_sequence' => 7, 'on_resync' => function (array $r) use (&$calls) {
            $calls[] = $r;
        }]), 2);
        $this->assertSame([['reason' => 'cursor-evicted', 'action' => 'reread-source']], $calls);
        $this->assertSame(['evt_a', 'evt_z'], array_column($events, 'eventId'));
        $this->assertSame('7', self::query_of($sent[0]['url'])['fromSequence']);
        $this->assertArrayNotHasKey('fromSequence', self::query_of($sent[2]['url']));
        $this->assertSame('evt_a', self::last_event_id($sent[1]['headers']));
        $this->assertNull(self::last_event_id($sent[2]['headers']));
    }

    public function testOpeningResyncOnFreshConnectionIsInformational(): void
    {
        $resync = "event: resync\ndata: {\"reason\":\"cursor-evicted\",\"head\":7,\"action\":\"reread-source\"}\n\n";
        $sent = [];
        $c = $this->feed_client([self::ok($resync, self::frame('evt_a'))], $sent);
        $calls = [];
        $events = $this->take($c->metadata->subscribe('collection:posts', ['on_resync' => function (array $r) use (&$calls) {
            $calls[] = $r;
        }]), 1);
        $this->assertSame(['evt_a'], array_column($events, 'eventId'));
        $this->assertSame([], $calls);
        $this->assertCount(1, $sent, 'no reconnect');
    }

    public function testOpeningResyncOnAConnectionSentWithFromSequenceIsStillAResync(): void
    {
        $resync = "event: resync\ndata: {\"reason\":\"cursor-evicted\",\"head\":7,\"action\":\"reread-source\"}\n\n";
        $sent = [];
        $c = $this->feed_client([self::ok($resync), self::ok($resync, self::frame('evt_a'))], $sent);
        $calls = [];
        $events = $this->take($c->metadata->subscribe('collection:posts', ['from_sequence' => 7, 'on_resync' => function (array $r) use (&$calls) {
            $calls[] = $r;
        }]), 1);
        $this->assertSame(['evt_a'], array_column($events, 'eventId'));
        $this->assertSame([['reason' => 'cursor-evicted', 'action' => 'reread-source']], $calls);
        $this->assertSame('7', self::query_of($sent[0]['url'])['fromSequence']);
        $this->assertArrayNotHasKey('fromSequence', self::query_of($sent[1]['url']));
        $this->assertCount(2, $sent);
    }

    public function testSubscribeThrowsA4xxOnceAndRefusesBadArgumentsBeforeConnecting(): void
    {
        $sent = [];
        $c = $this->feed_client([['status' => 403, 'body' => '{"code":"K9O_ACCESS_DENIED","message":"no"}', 'error' => '']], $sent);
        try {
            $this->take($c->metadata->subscribe('collection:posts'), 1);
            $this->fail('expected KError');
        } catch (KError $e) {
            $this->assertSame('K9O_ACCESS_DENIED', $e->code);
        }
        $this->assertCount(1, $sent);

        $sent = [];
        $c = $this->feed_client([self::ok(self::frame('evt_a'))], $sent);
        foreach ([
            ['telemetry:x', [], 'K9O_INVALID_FIELD_VALUE'],
            ['storage:b', [], 'K9O_INVALID_FIELD_VALUE'],
            ['posts', [], 'K9O_UNKNOWN_SURFACE'],
            ['collection:posts', ['from_sequence' => -1], 'K9O_INVALID_FIELD_VALUE'],
            ['collection:posts', ['from_sequence' => '3'], 'K9O_INVALID_FIELD_VALUE'],
            ['collection:posts', ['filter' => 1], 'K9O_INVALID_FIELD_VALUE'],
        ] as [$surface, $options, $code]) {
            try {
                $c->metadata->subscribe($surface, $options);
                $this->fail('expected KError');
            } catch (KError $e) {
                $this->assertSame($code, $e->code);
            }
        }
        $this->assertSame([], $sent, 'a refused subscription must not connect');
    }
}
