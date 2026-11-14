<?php

declare(strict_types=1);

namespace K9o\Tests;

use K9o\HttpClientConfig;
use K9o\K9oClient;
use K9o\KError;
use PHPUnit\Framework\TestCase;

/** vectors->nearest and vectors->upsert: wire shape, client-side checks and error decoding. */
final class VectorsTest extends TestCase
{
    private const META = '"meta":{"cost":{},"timing":{},"context":{"requestId":"req_1"}}';
    private const UPSERT = '{"data":{"upserted":3,"collection":"_vec_example"},' . self::META . '}';
    private const NEAREST = '{"data":{"results":['
        . '{"id":"p1","score":1,"_source":{"handle":"probe","chunkIndex":0},"contentHash":null,"text":"x axis","metadata":{"lang":"en"},"model":null,"chunk":0},'
        . '{"id":"p2","score":0.8,"_source":{"handle":"probe","chunkIndex":1},"contentHash":null,"text":null,"metadata":{},"model":null,"chunk":1}'
        . '],"collection":"_vec_example"},' . self::META . '}';

    /** @var list<array{method:string,url:string,body:?string}> */
    private array $calls = [];

    private function client(string $body, int $status = 200): K9oClient
    {
        $this->calls = [];
        $transport = function (string $m, string $u, array $h, ?string $b) use ($body, $status): array {
            $this->calls[] = ['method' => $m, 'url' => $u, 'body' => $b];
            return ['status' => $status, 'body' => $body, 'location' => null, 'error' => ''];
        };
        $cfg = new HttpClientConfig(base_url: 'https://acme.api-de01.k9o.io', api_key: 'k', project_slug: 'portal', transport: $transport);
        $r = new \ReflectionClass(K9oClient::class);
        $c = $r->newInstanceWithoutConstructor();
        $r->getConstructor()->invoke($c, $cfg);
        return $c;
    }

    private function assertSent(string $path, string $body): void
    {
        $this->assertCount(1, $this->calls);
        $call = $this->calls[0];
        $this->assertSame('POST', $call['method']);
        $this->assertSame($path, parse_url($call['url'], PHP_URL_PATH));
        $this->assertSame($body, $call['body']);
    }

    private function assertInvalid(callable $fn): void
    {
        try {
            $fn();
            $this->fail('expected KError');
        } catch (KError $e) {
            $this->assertSame('K9O_INVALID_FIELD_VALUE', $e->code);
            $this->assertSame([], $this->calls, 'a refused call must send nothing');
        }
    }

    public function testNearestSendsBodyAndDecodesResults(): void
    {
        $c = $this->client(self::NEAREST);
        $r = $c->vectors->nearest('_vec_example', [1, 0, 0], ['top_k' => 2]);
        $this->assertSent('/@portal/vectors/_vec_example/search', '{"queryVector":[1,0,0],"topK":2}');
        $this->assertSame('_vec_example', $r->data['collection']);
        $this->assertSame('p1', $r->data['results'][0]['id']);
        $this->assertEquals(1, $r->data['results'][0]['score']);
        $this->assertSame(0.8, $r->data['results'][1]['score']);
        $this->assertNull($r->data['results'][0]['contentHash']);
        $this->assertNull($r->data['results'][0]['model']);
        $this->assertNull($r->data['results'][1]['text']);
        $this->assertSame(1, $r->data['results'][1]['chunk']);
        $this->assertSame(['handle' => 'probe', 'chunkIndex' => 0], $r->data['results'][0]['_source']);
    }

    public function testNearestAllOptionsUseWireKeys(): void
    {
        $c = $this->client(self::NEAREST);
        $c->vectors->nearest('_vec_example', [0.5, 0.25], ['top_k' => 5, 'min_score' => 0.1, 'metric' => 'dot', 'filters' => ['metadata.lang' => 'en', 'id' => 'p1']]);
        $this->assertSent('/@portal/vectors/_vec_example/search', '{"queryVector":[0.5,0.25],"topK":5,"minScore":0.1,"metric":"dot","filters":{"metadata.lang":"en","id":"p1"}}');
    }

    public function testNearestWithoutOptionsSendsOnlyTheVector(): void
    {
        $c = $this->client(self::NEAREST);
        $c->vectors->nearest('_vec_example', [1, 0, 0]);
        $this->assertSent('/@portal/vectors/_vec_example/search', '{"queryVector":[1,0,0]}');
    }

    public function testNearestValidationSendsNothing(): void
    {
        $c = $this->client(self::NEAREST);
        $this->assertInvalid(fn () => $c->vectors->nearest('notes', [1, 0, 0]));
        $this->assertInvalid(fn () => $c->vectors->nearest('_n', []));
        $this->assertInvalid(fn () => $c->vectors->nearest('_n', array_fill(0, 16001, 0.5)));
        $this->assertInvalid(fn () => $c->vectors->nearest('_n', [1, NAN]));
        $this->assertInvalid(fn () => $c->vectors->nearest('_n', [1, INF]));
        $this->assertInvalid(fn () => $c->vectors->nearest('_n', [1, '2']));
        $this->assertInvalid(fn () => $c->vectors->nearest('_n', [1], ['top_k' => 0]));
        $this->assertInvalid(fn () => $c->vectors->nearest('_n', [1], ['top_k' => 1001]));
        $this->assertInvalid(fn () => $c->vectors->nearest('_n', [1], ['top_k' => 1.5]));
        $this->assertInvalid(fn () => $c->vectors->nearest('_n', [1], ['min_score' => 'high']));
        $this->assertInvalid(fn () => $c->vectors->nearest('_n', [1], ['metric' => 'manhattan']));
        $this->assertInvalid(fn () => $c->vectors->nearest('_n', [1], ['filters' => ['a', 'b']]));
        $this->assertInvalid(fn () => $c->vectors->nearest('_n', [1], ['topK' => 2]));
        $this->assertSame([], $this->calls);
    }

    public function testNearestAcceptsBounds(): void
    {
        $c = $this->client(self::NEAREST);
        $c->vectors->nearest('_n', array_fill(0, 16000, 0), ['top_k' => 1000]);
        $this->assertCount(1, $this->calls);
    }

    public function testUpsertSendsRowsWithWireKeys(): void
    {
        $c = $this->client(self::UPSERT);
        $r = $c->vectors->upsert('_vec_example', [
            ['id' => 'php-1', 'vector' => [0, 0, 1], '_source' => ['handle' => 'probe', 'chunk_index' => 0], 'content_hash' => 'h1', 'text' => 'z axis', 'metadata' => [], 'subject_ids' => ['eu_YmGE3Z6nkv5i']],
            ['vector' => [1, 0, 0], '_source' => ['handle' => 'probe', 'chunkIndex' => 1]],
        ]);
        $this->assertSent(
            '/@portal/vectors/_vec_example/upsert',
            '{"rows":[{"id":"php-1","vector":[0,0,1],"_source":{"handle":"probe","chunkIndex":0},"contentHash":"h1","text":"z axis","metadata":{},"subjectIds":["eu_YmGE3Z6nkv5i"]},'
            . '{"vector":[1,0,0],"_source":{"handle":"probe","chunkIndex":1}}]}',
        );
        $this->assertSame(3, $r->data['upserted']);
        $this->assertSame('_vec_example', $r->data['collection']);
    }

    public function testUpsertValidationSendsNothing(): void
    {
        $c = $this->client(self::UPSERT);
        $row = ['vector' => [1], '_source' => ['handle' => 'h', 'chunk_index' => 0]];
        $this->assertInvalid(fn () => $c->vectors->upsert('notes', [$row]));
        $this->assertInvalid(fn () => $c->vectors->upsert('_n', []));
        $this->assertInvalid(fn () => $c->vectors->upsert('_n', array_fill(0, 1001, $row)));
        $this->assertInvalid(fn () => $c->vectors->upsert('_n', ['x' => $row]));
        $this->assertInvalid(fn () => $c->vectors->upsert('_n', ['nope']));
        $this->assertInvalid(fn () => $c->vectors->upsert('_n', [['_source' => $row['_source']]]));
        $this->assertInvalid(fn () => $c->vectors->upsert('_n', [['vector' => [], '_source' => $row['_source']]]));
        $this->assertInvalid(fn () => $c->vectors->upsert('_n', [['vector' => [NAN], '_source' => $row['_source']]]));
        $this->assertInvalid(fn () => $c->vectors->upsert('_n', [['vector' => [1]]]));
        $this->assertInvalid(fn () => $c->vectors->upsert('_n', [$row + ['subjectIds' => ['eu_a']]]));
        $this->assertSame([], $this->calls);
    }

    public function testMissingCollectionDecodesTo404(): void
    {
        $c = $this->client('{"code":"K9O_COLLECTION_NOT_FOUND","message":"derived vector collection \'_vec_example\' does not exist","context":{},"recommendation":null}', 404);
        try {
            $c->vectors->nearest('_vec_example', [1, 0, 0]);
            $this->fail('expected KError');
        } catch (KError $e) {
            $this->assertSame('K9O_COLLECTION_NOT_FOUND', $e->code);
            $this->assertSame(404, $e->status);
            $this->assertStringContainsString('does not exist', $e->getMessage());
        }
    }

    public function testWrongDimensionDecodesTo400(): void
    {
        $c = $this->client('{"code":"K9O_INVALID_VECTOR_DIMENSION","message":"query vector dimension does not match collection \'_vec_example\'","context":{"collection":"_vec_example","queryDim":2},"recommendation":null}', 400);
        try {
            $c->vectors->nearest('_vec_example', [1, 0]);
            $this->fail('expected KError');
        } catch (KError $e) {
            $this->assertSame('K9O_INVALID_VECTOR_DIMENSION', $e->code);
            $this->assertSame(400, $e->status);
            $this->assertSame(['collection' => '_vec_example', 'queryDim' => 2], $e->context);
        }
    }
}
