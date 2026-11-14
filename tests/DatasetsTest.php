<?php

declare(strict_types=1);

namespace K9o\Tests;

use K9o\HttpClientConfig;
use K9o\K9oClient;
use K9o\KError;
use K9o\RawBody;
use K9o\Realtime;
use PHPUnit\Framework\TestCase;

/** analytics (datasets, rollups, schedules) and rollups: wire shape of every route, client-side checks, errors, the rollup feed. */
final class DatasetsTest extends TestCase
{
    private const META = '"meta":{"requestId":"req_1","traceId":"trace_1"}';

    /** @var list<array{method:string,url:string,headers:list<string>,body:?string}> */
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

    /** @param list<array<string,mixed>>|array<string,mixed> $responses one per call; the last repeats */
    private function client(array $responses): K9oClient
    {
        $this->calls = [];
        if (isset($responses['status'])) {
            $responses = [$responses];
        }
        $transport = function (string $m, string $u, array $h, ?string $b) use ($responses): array {
            $this->calls[] = ['method' => $m, 'url' => $u, 'headers' => $h, 'body' => $b];
            $r = $responses[min(count($this->calls) - 1, count($responses) - 1)];
            return $r + ['location' => null, 'error' => ''];
        };
        $cfg = new HttpClientConfig(base_url: 'https://acme.api-de01.k9o.io', api_key: 'k', project_slug: 'portal', transport: $transport);
        $r = new \ReflectionClass(K9oClient::class);
        $c = $r->newInstanceWithoutConstructor();
        $r->getConstructor()->invoke($c, $cfg);
        return $c;
    }

    private static function ok(string $data, string $extra_meta = ''): array
    {
        return ['status' => 200, 'body' => '{"data":' . $data . ',' . self::META . ($extra_meta === '' ? '' : ',') . '}'];
    }

    private function assertSent(string $method, string $path, mixed $body = null, ?array $query = null): void
    {
        $this->assertCount(1, $this->calls);
        $call = $this->calls[0];
        $this->assertSame($method, $call['method']);
        $this->assertSame($path, parse_url($call['url'], PHP_URL_PATH));
        parse_str((string) parse_url($call['url'], PHP_URL_QUERY), $q);
        $this->assertSame($query ?? [], $q);
        $this->assertSame($body === null ? null : json_encode($body), $call['body']);
    }

    private function header(int $i, string $name): ?string
    {
        foreach ($this->calls[$i]['headers'] as $h) {
            if (stripos($h, $name . ':') === 0) {
                return trim(substr($h, strlen($name) + 1));
            }
        }
        return null;
    }

    private function assertRefused(callable $fn, string $field): void
    {
        $before = count($this->calls);
        try {
            $fn();
            $this->fail('expected KError');
        } catch (KError $e) {
            $this->assertSame('K9O_INVALID_FIELD_VALUE', $e->code);
            $this->assertSame($field, $e->context['field'] ?? null);
        }
        $this->assertCount($before, $this->calls, 'a refused call must send nothing');
    }

    // ---- datasets -------------------------------------------------------------------------------------------

    public function testList(): void
    {
        $c = $this->client(self::ok('[{"slug":"orders","displayName":"Orders","residencyClass":"shared"}]'));
        $r = $c->analytics->list();
        $this->assertSent('GET', '/@portal/analytics');
        $this->assertSame('orders', $r->data[0]['slug']);
    }

    public function testQuery(): void
    {
        $c = $this->client(self::ok('[{"city":"Berlin","total":12}]'));
        $r = $c->analytics->query('SELECT city, count(*) AS total FROM dataset.orders GROUP BY city', ['orders']);
        $this->assertSent('POST', '/@portal/analytics/query', ['sql' => 'SELECT city, count(*) AS total FROM dataset.orders GROUP BY city', 'datasets' => ['orders']]);
        $this->assertSame(12, $r->data[0]['total']);
    }

    public function testQueryChecks(): void
    {
        $c = $this->client(self::ok('[]'));
        $this->assertRefused(fn () => $c->analytics->query('', ['orders']), 'sql');
        $this->assertRefused(fn () => $c->analytics->query(str_repeat('x', 100001), ['orders']), 'sql');
        $this->assertRefused(fn () => $c->analytics->query('SELECT 1', []), 'datasets');
        $this->assertRefused(fn () => $c->analytics->query('SELECT 1', array_fill(0, 65, 'a')), 'datasets');
        $this->assertRefused(fn () => $c->analytics->query('SELECT 1', [1]), 'datasets');
    }

    public function testCreate(): void
    {
        $c = $this->client(['status' => 201, 'body' => '{"data":{"slug":"orders","endpoints":{"read":"/analytics/orders/read"}},' . self::META . '}']);
        $r = $c->analytics->create(
            'orders',
            'Orders',
            [['name' => 'city', 'type' => 'string'], ['name' => 'placed_at', 'type' => 'timestamp']],
            'shared',
            ['city', 'placed_at:day'],
            ['kind' => 'byos', 'bindingId' => 'bind_1']
        );
        $this->assertSent('POST', '/@portal/analytics/orders', [
            'displayName' => 'Orders',
            'columns' => [['name' => 'city', 'type' => 'string'], ['name' => 'placed_at', 'type' => 'timestamp']],
            'residencyClass' => 'shared',
            'partitionBy' => ['city', 'placed_at:day'],
            'storageTarget' => ['kind' => 'byos', 'bindingId' => 'bind_1'],
        ]);
        $this->assertSame('orders', $r->data['slug']);
    }

    public function testCreateMinimalBodyOmitsOptionalFields(): void
    {
        $c = $this->client(self::ok('{}'));
        $c->analytics->create('orders', 'Orders', [['name' => 'a', 'type' => 'int64']], 'per-subject');
        $this->assertSent('POST', '/@portal/analytics/orders', ['displayName' => 'Orders', 'columns' => [['name' => 'a', 'type' => 'int64']], 'residencyClass' => 'per-subject']);
    }

    public function testCreateChecks(): void
    {
        $c = $this->client(self::ok('{}'));
        $cols = [['name' => 'a', 'type' => 'string']];
        $this->assertRefused(fn () => $c->analytics->create('', 'X', $cols, 'shared'), 'dataset_slug');
        $this->assertRefused(fn () => $c->analytics->create('..', 'X', $cols, 'shared'), 'dataset_slug');
        $this->assertRefused(fn () => $c->analytics->create('o', '', $cols, 'shared'), 'display_name');
        $this->assertRefused(fn () => $c->analytics->create('o', 'X', [], 'shared'), 'columns');
        $this->assertRefused(fn () => $c->analytics->create('o', 'X', [['name' => 'a']], 'shared'), 'columns[0]');
        $this->assertRefused(fn () => $c->analytics->create('o', 'X', $cols, 'public'), 'residency_class');
        $this->assertRefused(fn () => $c->analytics->create('o', 'X', $cols, 'shared', array_fill(0, 17, 'a')), 'partition_by');
    }

    public function testGetAndDeleteEncodeTheSlug(): void
    {
        $c = $this->client(self::ok('{"slug":"orders"}'));
        $c->analytics->get('orders');
        $this->assertSent('GET', '/@portal/analytics/orders');
        $c = $this->client(self::ok('{"slug":"orders","status":"retired"}'));
        $r = $c->analytics->delete('a b/c');
        $this->assertSame('/@portal/analytics/a%20b%2Fc', parse_url($this->calls[0]['url'], PHP_URL_PATH));
        $this->assertSame('DELETE', $this->calls[0]['method']);
        $this->assertSame('retired', $r->data['status']);
    }

    public function testMaterialize(): void
    {
        $c = $this->client(self::ok('{"rowsRead":5,"ingested":5,"rejected":0}'));
        $r = $c->analytics->materialize('orders', from_collection: 'orders_live');
        $this->assertSent('POST', '/@portal/analytics/orders/materialize', ['fromCollection' => 'orders_live']);
        $this->assertSame(5, $r->data['ingested']);
        $c = $this->client(self::ok('{}'));
        $c->analytics->materialize('orders', from_query: 'qry_1');
        $this->assertSent('POST', '/@portal/analytics/orders/materialize', ['fromQuery' => 'qry_1']);
    }

    public function testMaterializeNeedsExactlyOneSource(): void
    {
        $c = $this->client(self::ok('{}'));
        $this->assertRefused(fn () => $c->analytics->materialize('orders'), 'from_collection');
        $this->assertRefused(fn () => $c->analytics->materialize('orders', 'a', 'b'), 'from_collection');
    }

    public function testReadPagesByCursor(): void
    {
        $page1 = ['status' => 200, 'body' => '{"data":[{"_k9o_row_id":"r1","city":"Berlin"}],"meta":{"schema":[{"name":"city","type":"string"}],"cursor":{"next":"cur_2"}}}'];
        $page2 = ['status' => 200, 'body' => '{"data":[{"_k9o_row_id":"r2","city":"San Francisco"}],"meta":{"cursor":{"next":null}}}'];
        $c = $this->client([$page1, $page2]);
        $r = $c->analytics->read('orders', ['city' => 'Berlin'], null, 1);
        $this->assertSame('{"partitionFilter":{"city":"Berlin"},"limit":1}', $this->calls[0]['body']);
        $this->assertSame('/@portal/analytics/orders/read', parse_url($this->calls[0]['url'], PHP_URL_PATH));
        $this->assertSame('cur_2', $r->meta->cursor->next);
        $r2 = $c->analytics->read('orders', null, $r->meta->cursor->next, 1);
        $this->assertSame('{"cursor":"cur_2","limit":1}', $this->calls[1]['body']);
        $this->assertNull($r2->meta->cursor->next);
        $this->assertSame('San Francisco', $r2->data[0]['city']);
    }

    public function testReadWithNoOptionsSendsAnEmptyObjectAndChecksLimit(): void
    {
        $c = $this->client(self::ok('[]'));
        $c->analytics->read('orders');
        $this->assertSame('{}', $this->calls[0]['body']);
        $this->assertRefused(fn () => $c->analytics->read('orders', null, null, 0), 'limit');
    }

    public function testWriteRowsAsJsonArrayAndOnError(): void
    {
        $c = $this->client(self::ok('{"ingested":2,"skipped":0,"skippedDetails":[]}'));
        $r = $c->analytics->write('orders', [['city' => 'Berlin'], ['city' => 'Tom']], 'reject');
        $this->assertSent('POST', '/@portal/analytics/orders/write', [['city' => 'Berlin'], ['city' => 'Tom']], ['onError' => 'reject']);
        $this->assertSame('application/json', $this->header(0, 'content-type'));
        $this->assertSame(2, $r->data['ingested']);
    }

    public function testWriteNdjsonStringIsSentAsGiven(): void
    {
        $c = $this->client(self::ok('{"ingested":2}'));
        $c->analytics->write('orders', "{\"city\":\"Berlin\"}\n{\"city\":\"Alice\"}\n");
        $this->assertCount(1, $this->calls);
        $this->assertSame("{\"city\":\"Berlin\"}\n{\"city\":\"Alice\"}\n", $this->calls[0]['body']);
        $this->assertSame('application/x-ndjson', $this->header(0, 'content-type'));
        $this->assertStringNotContainsString('onError', $this->calls[0]['url']);
    }

    public function testWriteChecks(): void
    {
        $c = $this->client(self::ok('{}'));
        $this->assertRefused(fn () => $c->analytics->write('orders', [['a' => 1]], 'ignore'), 'on_error');
        $this->assertRefused(fn () => $c->analytics->write('orders', ['a' => 1]), 'rows');
    }

    public function testUploadRawCsvWithOptions(): void
    {
        $c = $this->client(self::ok('{"ingested":3}'));
        $c->analytics->upload('orders', "city,total\nBerlin,1\n", 'csv', ['dry_run' => true, 'on_error' => 'skip', 'delimiter' => ';', 'encoding' => 'utf-8', 'has_header' => false]);
        $call = $this->calls[0];
        $this->assertSame('POST', $call['method']);
        $this->assertSame('/@portal/analytics/orders/upload', parse_url($call['url'], PHP_URL_PATH));
        parse_str((string) parse_url($call['url'], PHP_URL_QUERY), $q);
        $this->assertSame(['format' => 'csv', 'dryRun' => 'true', 'onError' => 'skip', 'delimiter' => ';', 'encoding' => 'utf-8', 'hasHeader' => 'false'], $q);
        $this->assertSame("city,total\nBerlin,1\n", $call['body']);
        $this->assertSame('text/csv', $this->header(0, 'content-type'));
    }

    public function testUploadJsonFromAStreamWithAManifestIsMultipart(): void
    {
        $c = $this->client(self::ok('{"ingested":1}'));
        $stream = fopen('php://memory', 'w+b');
        fwrite($stream, '[{"city":"Berlin"}]');
        rewind($stream);
        $manifest = ['displayName' => 'Orders', 'columns' => [['name' => 'city', 'type' => 'string']], 'residencyClass' => 'shared'];
        $c->analytics->upload('orders', $stream, 'json', ['manifest' => $manifest, 'file_name' => 'orders.json']);
        $ct = (string) $this->header(0, 'content-type');
        $this->assertMatchesRegularExpression('#^multipart/form-data; boundary=----k9o[0-9a-f]{32}$#', $ct);
        $body = (string) $this->calls[0]['body'];
        $this->assertStringContainsString('name="file"; filename="orders.json"', $body);
        $this->assertStringContainsString("Content-Type: application/json\r\n\r\n[{\"city\":\"Berlin\"}]\r\n", $body);
        $this->assertStringContainsString("name=\"manifest\"\r\n\r\n" . json_encode($manifest) . "\r\n", $body);
        parse_str((string) parse_url($this->calls[0]['url'], PHP_URL_QUERY), $q);
        $this->assertSame(['format' => 'json'], $q);
    }

    public function testUploadChecks(): void
    {
        $c = $this->client(self::ok('{}'));
        $this->assertRefused(fn () => $c->analytics->upload('orders', 'a', 'xml'), 'format');
        $this->assertRefused(fn () => $c->analytics->upload('orders', 42, 'csv'), 'data');
        $this->assertRefused(fn () => $c->analytics->upload('orders', 'a', 'csv', ['colour' => 'red']), 'colour');
        $this->assertRefused(fn () => $c->analytics->upload('orders', 'a', 'csv', ['on_error' => 'stop']), 'on_error');
    }

    public function testDownloadOriginalReturnsBytesAndContentType(): void
    {
        $c = $this->client(['status' => 200, 'body' => "city,total\nBerlin,1\n", 'content_type' => 'text/csv']);
        $f = $c->analytics->download_original('orders');
        $this->assertSent('GET', '/@portal/analytics/orders/upload/original');
        $this->assertInstanceOf(RawBody::class, $f);
        $this->assertSame("city,total\nBerlin,1\n", $f->content);
        $this->assertSame('text/csv', $f->content_type);
        $c = $this->client(['status' => 200, 'body' => "\x00\x01binary"]);
        $this->assertSame('application/octet-stream', $c->analytics->download_original('orders')->content_type);
    }

    public function testDownloadOriginalErrorIsAKError(): void
    {
        $c = $this->client(['status' => 404, 'body' => '{"code":"K9O_NOT_FOUND","message":"no upload stored"}']);
        try {
            $c->analytics->download_original('orders');
            $this->fail('expected KError');
        } catch (KError $e) {
            $this->assertSame('K9O_NOT_FOUND', $e->code);
            $this->assertSame(404, $e->status);
        }
    }

    // ---- rollups of a dataset -------------------------------------------------------------------------------

    public function testRollupCreateNonPersonal(): void
    {
        $c = $this->client(self::ok('{"id":"rol_1","slug":"orders-by-city","expiresAt":"2027-01-25T00:00:00.000Z","endpoints":{"read":"/rollups/orders-by-city/read"}}'));
        $r = $c->analytics->rollups->create(
            'orders',
            'orders-by-city',
            'order_events',
            [['name' => 'orders', 'agg' => 'count'], ['name' => 'revenue', 'agg' => 'sum', 'column' => 'total']],
            3600,
            ['city'],
            null,
            true,
            30
        );
        $this->assertSent('POST', '/@portal/analytics/orders/rollups', [
            'slug' => 'orders-by-city',
            'source' => 'order_events',
            'measures' => [['name' => 'orders', 'agg' => 'count'], ['name' => 'revenue', 'agg' => 'sum', 'column' => 'total']],
            'windowSeconds' => 3600,
            'dimensions' => ['city'],
            'nonPersonal' => true,
            'reattestIntervalDays' => 30,
        ]);
        $this->assertSame('rol_1', $r->data['id']);
    }

    public function testRollupCreatePerSubject(): void
    {
        $c = $this->client(self::ok('{}'));
        $c->analytics->rollups->create('orders', 'r', 'src', [['name' => 'n', 'agg' => 'count']], 60, null, 'user_id');
        $this->assertSent('POST', '/@portal/analytics/orders/rollups', ['slug' => 'r', 'source' => 'src', 'measures' => [['name' => 'n', 'agg' => 'count']], 'windowSeconds' => 60, 'subjectField' => 'user_id']);
    }

    public function testRollupCreateChecks(): void
    {
        $c = $this->client(self::ok('{}'));
        $m = [['name' => 'n', 'agg' => 'count']];
        $this->assertRefused(fn () => $c->analytics->rollups->create('orders', 'r', 'src', $m, 59, null, null, true), 'window_seconds');
        $this->assertRefused(fn () => $c->analytics->rollups->create('orders', 'r', 'src', $m, 60), 'subject_field');
        $this->assertRefused(fn () => $c->analytics->rollups->create('orders', 'r', 'src', $m, 60, null, 'u', true), 'subject_field');
        $this->assertRefused(fn () => $c->analytics->rollups->create('orders', 'r', 'src', [], 60, null, null, true), 'measures');
        $this->assertRefused(fn () => $c->analytics->rollups->create('orders', 'r', 'src', [['name' => 'n', 'agg' => 'median']], 60, null, null, true), 'measures[0]');
        $this->assertRefused(fn () => $c->analytics->rollups->create('orders', 'r', 'src', $m, 60, null, null, true, 14), 'reattest_interval_days');
        $this->assertRefused(fn () => $c->analytics->rollups->create('orders', str_repeat('a', 64), 'src', $m, 60, null, null, true), 'slug');
        $this->assertRefused(fn () => $c->analytics->rollups->create('orders', 'r', 'src', $m, 60, array_fill(0, 17, 'd'), null, true), 'dimensions');
    }

    public function testRollupListDeleteReattest(): void
    {
        $c = $this->client(self::ok('[{"id":"rol_1","attestationStatus":"expiring_soon"}]'));
        $r = $c->analytics->rollups->list('orders');
        $this->assertSent('GET', '/@portal/analytics/orders/rollups');
        $this->assertSame('expiring_soon', $r->data[0]['attestationStatus']);

        $c = $this->client(self::ok('{"id":"rol_1","deleted":true}'));
        $this->assertTrue($c->analytics->rollups->delete('orders', 'rol_1')->data['deleted']);
        $this->assertSent('DELETE', '/@portal/analytics/orders/rollups/rol_1');

        $c = $this->client(self::ok('{"id":"rol_1","expiresAt":"2027-04-01T00:00:00.000Z"}'));
        $c->analytics->rollups->reattest('orders', 'rol_1', 90);
        $this->assertSent('POST', '/@portal/analytics/orders/rollups/rol_1/reattest', ['reattestIntervalDays' => 90]);

        $c = $this->client(self::ok('{}'));
        $c->analytics->rollups->reattest('orders', 'rol_1');
        $this->assertSent('POST', '/@portal/analytics/orders/rollups/rol_1/reattest', new \stdClass());
        $this->assertRefused(fn () => $c->analytics->rollups->reattest('orders', 'rol_1', 10), 'reattest_interval_days');
    }

    public function testReattestIsHumanOnlyAndArrivesAsAKError(): void
    {
        $body = '{"code":"K9O_RBAC_DENY","message":"Only a person can re-attest","context":{"reason":"human_only"}}';
        $c = $this->client(['status' => 403, 'body' => $body]);
        foreach ([fn () => $c->analytics->rollups->reattest('orders', 'rol_1'), fn () => $c->analytics->schedules->reattest('orders', 'sch_1')] as $f) {
            try {
                $f();
                $this->fail('expected KError');
            } catch (KError $e) {
                $this->assertSame('K9O_RBAC_DENY', $e->code);
                $this->assertSame(403, $e->status);
                $this->assertSame('human_only', $e->context['reason']);
            }
        }
        $this->assertCount(2, $this->calls);
    }

    // ---- schedules ------------------------------------------------------------------------------------------

    public function testScheduleCreateListDeleteReattest(): void
    {
        $c = $this->client(self::ok('{"id":"sch_1","expiresAt":"2027-01-25T00:00:00.000Z"}'));
        $c->analytics->schedules->create('orders', 'orders_live', 3600, 7);
        $this->assertSent('POST', '/@portal/analytics/orders/schedules', ['fromCollection' => 'orders_live', 'intervalSeconds' => 3600, 'reattestIntervalDays' => 7]);

        $c = $this->client(self::ok('{}'));
        $c->analytics->schedules->create('orders', 'orders_live', 60);
        $this->assertSent('POST', '/@portal/analytics/orders/schedules', ['fromCollection' => 'orders_live', 'intervalSeconds' => 60]);

        $c = $this->client(self::ok('[{"id":"sch_1","lastRunStatus":"ok","nextRunAt":"2026-10-28T00:00:00.000Z","attestationStatus":"active"}]'));
        $this->assertSame('ok', $c->analytics->schedules->list('orders')->data[0]['lastRunStatus']);
        $this->assertSent('GET', '/@portal/analytics/orders/schedules');

        $c = $this->client(self::ok('{"id":"sch_1","deleted":true}'));
        $c->analytics->schedules->delete('orders', 'sch_1');
        $this->assertSent('DELETE', '/@portal/analytics/orders/schedules/sch_1');

        $c = $this->client(self::ok('{}'));
        $c->analytics->schedules->reattest('orders', 'sch_1', 365);
        $this->assertSent('POST', '/@portal/analytics/orders/schedules/sch_1/reattest', ['reattestIntervalDays' => 365]);
    }

    public function testScheduleChecksAndConflict(): void
    {
        $c = $this->client(self::ok('{}'));
        $this->assertRefused(fn () => $c->analytics->schedules->create('orders', 'orders_live', 59), 'interval_seconds');
        $this->assertRefused(fn () => $c->analytics->schedules->create('orders', '', 60), 'from_collection');
        $this->assertRefused(fn () => $c->analytics->schedules->create('orders', 'x', 60, 8), 'reattest_interval_days');
        $c = $this->client(['status' => 409, 'body' => '{"code":"K9O_PENDING_CHANGE_ALREADY_EXISTS","message":"exists"}']);
        try {
            $c->analytics->schedules->create('orders', 'orders_live', 60);
            $this->fail('expected KError');
        } catch (KError $e) {
            $this->assertSame('K9O_PENDING_CHANGE_ALREADY_EXISTS', $e->code);
            $this->assertSame(409, $e->status);
        }
    }

    // ---- top-level rollups ----------------------------------------------------------------------------------

    public function testRollupsListAndRead(): void
    {
        $c = $this->client(self::ok('[{"slug":"orders-by-city","endpoints":{"read":"/rollups/orders-by-city/read"}}]'));
        $this->assertSame('orders-by-city', $c->rollups->list()->data[0]['slug']);
        $this->assertSent('GET', '/@portal/rollups');

        $c = $this->client(self::ok('{"cells":[{"windowStart":"2026-10-27T10:00:00.000Z","city":"Berlin","orders":4},{"status":"suppressed","reason":"cohort_below_k"}],"coverage":{"complete":true}}'));
        $r = $c->rollups->read('orders-by-city', '2026-10-27T00:00:00Z', '2026-10-28T00:00:00Z', ['city', 'region']);
        $this->assertSent('GET', '/@portal/rollups/orders-by-city/read', null, ['from' => '2026-10-27T00:00:00Z', 'to' => '2026-10-28T00:00:00Z', 'dims' => 'city,region']);
        $this->assertSame('cohort_below_k', $r->data['cells'][1]['reason']);

        $c = $this->client(self::ok('{}'));
        $c->rollups->read('orders-by-city');
        $this->assertSent('GET', '/@portal/rollups/orders-by-city/read');
        $c->rollups->read('x', null, null, 'city');
        parse_str((string) parse_url($this->calls[1]['url'], PHP_URL_QUERY), $q);
        $this->assertSame(['dims' => 'city'], $q);
    }

    public function testRollupReadErrorsArriveAsKError(): void
    {
        foreach ([[400, 'K9O_INVALID_FIELD_VALUE'], [409, 'K9O_STATE_CONFLICT'], [503, 'K9O_ANALYTICS_UNAVAILABLE']] as [$status, $code]) {
            $c = $this->client(['status' => $status, 'body' => '{"code":"' . $code . '","message":"x"}']);
            try {
                $c->rollups->read('r');
                $this->fail('expected KError');
            } catch (KError $e) {
                $this->assertSame($code, $e->code);
                $this->assertSame($status, $e->status);
            }
        }
    }

    /** A real `cell` frame: the SSE id is the resume cursor (here "cur_<n>"), the frame's eventId is what repeats share. */
    private static function cell(string $id, int $orders): string
    {
        $data = json_encode(['topic' => 'rollups.orders-by-city', 'eventType' => 'cell', 'payload' => ['cellKey' => 'k' . $orders, 'bucket' => '2026-10-27T10:00:00.000Z', 'dims' => ['city' => 'Berlin'], 'final' => true, 'measures' => ['orders' => $orders]], 'occurredAt' => '2026-10-27T10:00:05.000Z', 'eventId' => $id]);
        return "id: cur_$orders\nevent: cell\ndata: $data\n\n";
    }

    public function testSubscribeYieldsCellsAndResumesWithLastEventId(): void
    {
        $sent = [];
        $responses = [
            ['status' => 200, 'body' => "retry: 1\n:ok\n\n" . self::cell('evt_a', 1) . ":hb\n\n" . self::cell('evt_b', 2), 'error' => '', 'location' => null],
            ['status' => 200, 'body' => self::cell('evt_b', 2) . self::cell('evt_c', 3), 'error' => '', 'location' => null],
        ];
        $c = $this->clientWithHeaders($responses, $sent);
        $out = [];
        foreach ($c->rollups->subscribe('orders-by-city', ['idle_timeout_ms' => 1000]) as $cell) {
            $out[] = $cell;
            if (count($out) === 3) {
                break;
            }
        }
        $this->assertSame(['evt_a', 'evt_b', 'evt_c'], array_column($out, 'eventId'));
        $this->assertSame([['orders' => 1], ['orders' => 2], ['orders' => 3]], array_column($out, 'measures'));
        $this->assertSame(['city' => 'Berlin'], $out[0]['dims']);
        $this->assertSame('k1', $out[0]['cellKey']);
        $this->assertSame('2026-10-27T10:00:00.000Z', $out[0]['bucket']);
        $this->assertTrue($out[0]['final']);
        $this->assertFalse($out[0]['suppressed']);
        $this->assertArrayNotHasKey('topic', $out[0]);
        $this->assertStringContainsString('/@portal/rollups/orders-by-city/subscribe', $sent[0]['url']);
        // The resume cursor is the SSE id, not the eventId; the resent evt_b is dropped by eventId.
        $this->assertSame('cur_2', $this->lastEventId($sent[1]['headers']));
    }

    public function testSubscribeYieldsASuppressedCellAsATypedField(): void
    {
        $sent = [];
        $data = json_encode(['topic' => 'rollups.lookout-kanon', 'eventType' => 'cell', 'payload' => ['cellKey' => 'kx', 'bucket' => '2026-10-27T10:00:00.000Z', 'status' => 'suppressed', 'reason' => 'cohort_below_k'], 'occurredAt' => '2026-10-27T10:00:05.000Z', 'eventId' => 'evt_s']);
        $c = $this->clientWithHeaders([['status' => 200, 'body' => "id: cur_7\nevent: cell\ndata: $data\n\n", 'error' => '', 'location' => null]], $sent);
        foreach ($c->rollups->subscribe('lookout-kanon') as $cell) {
            break;
        }
        $this->assertTrue($cell['suppressed']);
        $this->assertSame('suppressed', $cell['status']);
        $this->assertSame('cohort_below_k', $cell['reason']);
        $this->assertNull($cell['dims']);
        $this->assertNull($cell['measures']);
        $this->assertSame('evt_s', $cell['eventId']);
    }

    public function testSubscribeFromSequenceIsSentOnTheFirstConnectionOnlyAndResyncIsReported(): void
    {
        $sent = [];
        $responses = [
            ['status' => 200, 'body' => "event: resync\ndata: {\"reason\":\"cursor-unknown\",\"action\":\"reread-source\"}\n\n", 'error' => '', 'location' => null],
            ['status' => 200, 'body' => self::cell('evt_x', 9), 'error' => '', 'location' => null],
        ];
        $c = $this->clientWithHeaders($responses, $sent);
        $resyncs = [];
        $cell = null;
        foreach ($c->rollups->subscribe('r', ['from_sequence' => 40, 'on_resync' => function (array $r) use (&$resyncs): void {
            $resyncs[] = $r;
        }]) as $cell) {
            break;
        }
        $this->assertSame([['reason' => 'cursor-unknown', 'action' => 'reread-source']], $resyncs);
        $this->assertSame('evt_x', $cell['eventId']);
        $this->assertStringContainsString('fromSequence=40', $sent[0]['url']);
        $this->assertStringNotContainsString('fromSequence', $sent[1]['url']);
    }

    public function testSubscribeIgnoresOtherFramesAndThrowsFourXXOnce(): void
    {
        $sent = [];
        $c = $this->clientWithHeaders([['status' => 200, 'body' => "event: other\ndata: {\"a\":1}\n\n" . self::cell('evt_a', 1), 'error' => '', 'location' => null]], $sent);
        foreach ($c->rollups->subscribe('r') as $cell) {
            $this->assertSame('evt_a', $cell['eventId']);
            break;
        }
        $sent = [];
        $c = $this->clientWithHeaders([['status' => 429, 'body' => '{"code":"K9O_SUBSCRIPTION_LIMIT_EXCEEDED","message":"too many"}', 'error' => '', 'location' => null]], $sent);
        try {
            foreach ($c->rollups->subscribe('r') as $_) {
            }
            $this->fail('expected KError');
        } catch (KError $e) {
            $this->assertSame('K9O_SUBSCRIPTION_LIMIT_EXCEEDED', $e->code);
        }
        $this->assertCount(1, $sent);
    }

    public function testSubscribeChecksItsOptions(): void
    {
        $c = $this->client(self::ok('{}'));
        foreach ([['from_sequence' => -1], ['nope' => 1]] as $opts) {
            try {
                $c->rollups->subscribe('r', $opts);
                $this->fail('expected KError');
            } catch (KError $e) {
                $this->assertSame('K9O_INVALID_FIELD_VALUE', $e->code);
            }
        }
        $this->assertSame([], $this->calls);
    }

    // ---- shared ---------------------------------------------------------------------------------------------

    public function testNeedsAProjectOnTheClient(): void
    {
        $cfg = new HttpClientConfig(base_url: 'https://acme.api-de01.k9o.io', api_key: 'k', transport: function (): array {
            $this->fail('no request expected');
        });
        $r = new \ReflectionClass(K9oClient::class);
        $c = $r->newInstanceWithoutConstructor();
        $r->getConstructor()->invoke($c, $cfg);
        foreach ([fn () => $c->analytics->list(), fn () => $c->rollups->list(), fn () => $c->analytics->rollups->list('a')] as $f) {
            try {
                $f();
                $this->fail('expected KError');
            } catch (KError $e) {
                $this->assertSame('K9O_MISSING_PROJECT_CONTEXT', $e->code);
            }
        }
    }

    /** @param list<array<string,mixed>> $responses @param list<array{url:string,headers:list<string>}> $sent */
    private function clientWithHeaders(array $responses, array &$sent): K9oClient
    {
        $transport = function (string $m, string $u, array $h, ?string $b) use ($responses, &$sent): array {
            $sent[] = ['url' => $u, 'headers' => $h];
            return $responses[min(count($sent) - 1, count($responses) - 1)];
        };
        $cfg = new HttpClientConfig(base_url: 'https://acme.api-de01.k9o.io', api_key: 'k', project_slug: 'portal', transport: $transport);
        $r = new \ReflectionClass(K9oClient::class);
        $c = $r->newInstanceWithoutConstructor();
        $r->getConstructor()->invoke($c, $cfg);
        return $c;
    }

    /** @param list<string> $headers */
    private function lastEventId(array $headers): ?string
    {
        foreach ($headers as $h) {
            if (stripos($h, 'last-event-id:') === 0) {
                return trim(substr($h, 14));
            }
        }
        return null;
    }
}
