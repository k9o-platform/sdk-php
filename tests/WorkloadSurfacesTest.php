<?php

declare(strict_types=1);

namespace K9o\Tests;

use K9o\HttpClientConfig;
use K9o\K9oClient;
use K9o\KError;
use K9o\QueuedChange;
use PHPUnit\Framework\TestCase;

/** requireApproval writes, function triggers, schedules, end users and role grants: wire shape and client-side checks. */
final class WorkloadSurfacesTest extends TestCase
{
    private const QUEUED = '{"data":{"id":"apr_5oLshD2MVT27","status":"pending_approval","collection":"conformance_kv","operation":"insert","makerId":"usr_conformance0001","proposedPayload":{"id":"contract2-probe-0001","val":"contract2-probe"},"targetRecordId":null},"meta":{"cost":{},"timing":{},"context":{"requestId":"req_1","traceId":"req_1","projectId":"proj_1"},"approval":{"status":"pending_approval"}}}';
    private const APPLIED = '{"data":{"id":"k1","val":"v"},"meta":{"cost":{},"timing":{},"context":{"requestId":"req_2"}}}';

    /** @var list<array{method:string,url:string,body:?string}> */
    private array $calls = [];

    private function client(string $body = '{"data":{},"meta":{}}', int $status = 200): K9oClient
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

    private function assertSent(string $method, string $path, array $query = [], ?string $body = null): void
    {
        $call = end($this->calls);
        $this->assertNotFalse($call, 'no request was sent');
        $u = parse_url($call['url']);
        parse_str($u['query'] ?? '', $q);
        $this->assertSame([$method, $path], [$call['method'], $u['path']]);
        $this->assertEquals($query, $q);
        if ($body === null) {
            $this->assertNull($call['body']);
        } else {
            $this->assertSame($body, $call['body']);
        }
    }

    private function assertInvalid(callable $fn): void
    {
        try {
            $fn();
            $this->fail('expected KError');
        } catch (KError $e) {
            $this->assertSame('K9O_INVALID_FIELD_VALUE', $e->code);
        }
    }

    // ---- requireApproval -------------------------------------------------------------------------------------

    public function testInsertWithoutFlagSendsNoQuery(): void
    {
        $c = $this->client(self::APPLIED, 201);
        $c->from('conformance_kv')->insert(['id' => 'k1']);
        $this->assertSent('POST', '/@portal/data/conformance_kv', [], '{"id":"k1"}');
    }

    public function testInsertRequireApprovalQueued202(): void
    {
        $c = $this->client(self::QUEUED, 202);
        $r = $c->from('conformance_kv')->require_approval()->insert(['id' => 'contract2-probe-0001', 'val' => 'contract2-probe']);
        $this->assertSent('POST', '/@portal/data/conformance_kv', ['requireApproval' => 'true'], '{"id":"contract2-probe-0001","val":"contract2-probe"}');
        $this->assertTrue(QueuedChange::is_queued_write($r));
        $q = QueuedChange::from_envelope($r);
        $this->assertSame('apr_5oLshD2MVT27', $q->id);
        $this->assertSame('pending_approval', $q->status);
        $this->assertSame('insert', $q->operation);
        $this->assertSame('usr_conformance0001', $q->maker_id);
        $this->assertSame('conformance_kv', $q->collection);
        $this->assertNull($q->target_record_id);
        $this->assertSame(['id' => 'contract2-probe-0001', 'val' => 'contract2-probe'], $q->proposed_payload);
        $this->assertSame('pending_approval', $r->meta->approval->status);
    }

    public function testAutoApprovedWriteIsNotQueued(): void
    {
        $c = $this->client(self::APPLIED, 201);
        $r = $c->from('conformance_kv')->require_approval()->insert(['id' => 'k1']);
        $this->assertSent('POST', '/@portal/data/conformance_kv', ['requireApproval' => 'true'], '{"id":"k1"}');
        $this->assertFalse(QueuedChange::is_queued_write($r));
        $this->assertSame('k1', $r->data['id']);
        $this->expectException(KError::class);
        QueuedChange::from_envelope($r);
    }

    public function testRowWithStatusFieldIsNotQueuedWithoutMetaApproval(): void
    {
        $c = $this->client('{"data":{"id":"o1","status":"pending_approval"},"meta":{}}', 201);
        $this->assertFalse(QueuedChange::is_queued_write($c->from('orders')->require_approval()->insert(['id' => 'o1'])));
    }

    public function testUpdateRequireApproval(): void
    {
        $body = '{"data":{"id":"apr_2","status":"pending_approval","collection":"orders","operation":"update","makerId":"usr_1","proposedPayload":{"total":5},"targetRecordId":"o 1"},"meta":{"approval":{"status":"pending_approval"}}}';
        $c = $this->client($body, 202);
        $r = $c->from('orders')->update(['total' => 5])->eq('id', 'o 1')->require_approval()->execute();
        $this->assertSent('PATCH', '/@portal/data/orders/o%201', ['requireApproval' => 'true'], '{"total":5}');
        $this->assertSame('o 1', QueuedChange::from_envelope($r)->target_record_id);
        $c->from('orders')->require_approval()->update(['total' => 6])->eq('id', 'o1')->execute();
        $this->assertSent('PATCH', '/@portal/data/orders/o1', ['requireApproval' => 'true'], '{"total":6}');
        $c->from('orders')->update(['total' => 7])->eq('id', 'o1')->execute();
        $this->assertSent('PATCH', '/@portal/data/orders/o1', [], '{"total":7}');
    }

    public function testDeleteRequireApproval(): void
    {
        $body = '{"data":{"id":"apr_3","status":"pending_approval","collection":"orders","operation":"delete","makerId":"usr_1","proposedPayload":{},"targetRecordId":"o1"},"meta":{"approval":{"status":"pending_approval"}}}';
        $c = $this->client($body, 202);
        $r = $c->from('orders')->delete()->eq('id', 'o1')->require_approval()->execute();
        $this->assertSent('DELETE', '/@portal/data/orders/o1', ['requireApproval' => 'true']);
        $q = QueuedChange::from_envelope($r);
        $this->assertSame('delete', $q->operation);
        $this->assertSame([], $q->proposed_payload);
        $c->from('orders')->require_approval()->delete()->eq('id', 'o1')->execute();
        $this->assertSent('DELETE', '/@portal/data/orders/o1', ['requireApproval' => 'true']);
        $c->from('orders')->delete()->eq('id', 'o1')->execute();
        $this->assertSent('DELETE', '/@portal/data/orders/o1', []);
    }

    // ---- triggers --------------------------------------------------------------------------------------------

    public function testTriggersListEmpty(): void
    {
        $c = $this->client('{"data":[],"meta":{"cost":{},"timing":{}}}');
        $r = $c->functions->triggers->list('w4c-probe');
        $this->assertSent('GET', '/@portal/functions/w4c-probe/triggers');
        $this->assertSame([], $r->data);
    }

    public function testTriggersCreate(): void
    {
        $row = '{"id":"0b8f6a52-3f0e-4c8e-9a47-5d2b0f1c7e11","functionName":"fn","collection":"orders","events":["insert","update"],"filter":null,"enabled":true,"logOkInvocations":false,"createdAt":"2026-10-26T17:59:56.815Z"}';
        $c = $this->client('{"data":' . $row . ',"meta":{}}', 201);
        $r = $c->functions->triggers->create('fn', ['collection' => 'orders', 'events' => ['insert', 'update'], 'filter' => ['eq' => ['resource.status', 'paid']], 'enabled' => true, 'log_ok_invocations' => false]);
        $this->assertSent('POST', '/@portal/functions/fn/triggers', [], '{"collection":"orders","events":["insert","update"],"filter":{"eq":["resource.status","paid"]},"enabled":true,"logOkInvocations":false}');
        $this->assertSame(['insert', 'update'], $r->data['events']);
        $c->functions->triggers->create('fn', ['collection' => 'orders', 'events' => ['upsert']]);
        $this->assertSent('POST', '/@portal/functions/fn/triggers', [], '{"collection":"orders","events":["upsert"]}');
    }

    public function testTriggersCreateValidation(): void
    {
        $c = $this->client();
        $t = $c->functions->triggers;
        $this->assertInvalid(fn () => $t->create('fn', ['collection' => '1bad', 'events' => ['insert']]));
        $this->assertInvalid(fn () => $t->create('fn', ['events' => ['insert']]));
        $this->assertInvalid(fn () => $t->create('fn', ['collection' => 'orders', 'events' => []]));
        $this->assertInvalid(fn () => $t->create('fn', ['collection' => 'orders', 'events' => ['insert', 'update', 'delete', 'upsert', 'insert']]));
        $this->assertInvalid(fn () => $t->create('fn', ['collection' => 'orders', 'events' => ['read']]));
        $this->assertInvalid(fn () => $t->create('fn', ['collection' => 'orders', 'events' => ['insert'], 'enabled' => 'yes']));
        $this->assertInvalid(fn () => $t->create('fn', ['collection' => 'orders', 'events' => ['insert'], 'trigger_kind' => 'scheduled']));
        $this->assertInvalid(fn () => $t->create('', ['collection' => 'orders', 'events' => ['insert']]));
        $this->assertSame([], $this->calls);
    }

    public function testTriggersUpdateAndNullFilter(): void
    {
        $c = $this->client();
        $c->functions->triggers->update('fn', 'tid-1', ['events' => ['delete'], 'enabled' => false]);
        $this->assertSent('PATCH', '/@portal/functions/fn/triggers/tid-1', [], '{"events":["delete"],"enabled":false}');
        $c->functions->triggers->update('fn', 'tid-1', ['filter' => null]);
        $this->assertSent('PATCH', '/@portal/functions/fn/triggers/tid-1', [], '{"filter":null}');
        $this->assertInvalid(fn () => $c->functions->triggers->update('fn', 'tid-1', []));
        $this->assertInvalid(fn () => $c->functions->triggers->update('fn', 'tid-1', ['collection' => 'x']));
        $this->assertInvalid(fn () => $c->functions->triggers->update('fn', 'tid-1', ['events' => []]));
    }

    public function testTriggersDelete204(): void
    {
        $c = $this->client('', 204);
        $r = $c->functions->triggers->delete('fn', 'tid-1');
        $this->assertSent('DELETE', '/@portal/functions/fn/triggers/tid-1');
        $this->assertNull($r->data);
    }

    // ---- schedules -------------------------------------------------------------------------------------------

    public function testSchedulesListEmpty(): void
    {
        $c = $this->client('{"data":[],"meta":{"cost":{},"timing":{},"cursor":{"next":null}}}');
        $r = $c->schedules->list(limit: 2);
        $this->assertSent('GET', '/@portal/forge/schedules', ['limit' => '2']);
        $this->assertSame([], $r->data);
        $this->assertNull($r->meta->cursor->next);
        $c->schedules->list('paused', 'nightly', 10, 'abc');
        $this->assertSent('GET', '/@portal/forge/schedules', ['status' => 'paused', 'function_name' => 'nightly', 'limit' => '10', 'cursor' => 'abc']);
        $c->schedules->list();
        $this->assertSent('GET', '/@portal/forge/schedules');
        $this->assertInvalid(fn () => $c->schedules->list(limit: 0));
        $this->assertInvalid(fn () => $c->schedules->list('bogus'));
    }

    public function testSchedulesGetCreateUpdateDelete(): void
    {
        $c = $this->client();
        $c->schedules->get('s-1');
        $this->assertSent('GET', '/@portal/forge/schedules/s-1');
        $c->schedules->create(['function_name' => 'nightly-report', 'schedule_expression' => '@daily', 'schedule_timezone' => 'Europe/Berlin', 'catchup_policy' => 'run_once', 'collection' => 'orders', 'enabled' => true, 'log_ok_invocations' => true]);
        $this->assertSent('POST', '/@portal/forge/schedules', [], '{"functionName":"nightly-report","scheduleExpression":"@daily","scheduleTimezone":"Europe\/Berlin","catchupPolicy":"run_once","collection":"orders","enabled":true,"logOkInvocations":true}');
        $c->schedules->update('s-1', ['status' => 'paused']);
        $this->assertSent('PATCH', '/@portal/forge/schedules/s-1', [], '{"status":"paused"}');
        $this->assertInvalid(fn () => $c->schedules->update('s-1', []));
        $this->assertInvalid(fn () => $c->schedules->update('s-1', ['function_name' => 'x']));
        $this->assertInvalid(fn () => $c->schedules->update('s-1', ['status' => 'gone']));
        $this->assertInvalid(fn () => $c->schedules->create(['function_name' => 'f']));
        $this->assertInvalid(fn () => $c->schedules->create(['function_name' => 'f', 'schedule_expression' => '@daily', 'catchup_policy' => 'all']));

        $d = $this->client('', 204);
        $r = $d->schedules->delete('s-1');
        $this->assertSent('DELETE', '/@portal/forge/schedules/s-1');
        $this->assertNull($r->data);
    }

    public function testSchedulesRunsAndRunNow(): void
    {
        $c = $this->client();
        $c->schedules->runs('s-1');
        $this->assertSent('GET', '/@portal/forge/schedules/s-1/runs');
        $c->schedules->runs('s-1', 5, 'cur');
        $this->assertSent('GET', '/@portal/forge/schedules/s-1/runs', ['limit' => '5', 'cursor' => 'cur']);
        $this->assertInvalid(fn () => $c->schedules->runs('s-1', 201));

        $d = $this->client('{"data":[{"runId":"r1"}],"meta":{}}', 202);
        $r = $d->schedules->run_now('s-1');
        $this->assertSent('POST', '/@portal/forge/schedules/s-1/run-now');
        $this->assertSame([['runId' => 'r1']], $r->data);
    }

    // ---- end users -------------------------------------------------------------------------------------------

    public function testEndUsersListAndGet(): void
    {
        $c = $this->client();
        $c->end_users->list();
        $this->assertSent('GET', '/@portal/end-users');
        $c->end_users->list('all', 'ann', 20, 'cur');
        $this->assertSent('GET', '/@portal/end-users', ['status' => 'all', 'q' => 'ann', 'limit' => '20', 'cursor' => 'cur']);
        $c->end_users->get('eu_1');
        $this->assertSent('GET', '/@portal/end-users/eu_1');
        $this->assertInvalid(fn () => $c->end_users->list('bogus'));
        $this->assertInvalid(fn () => $c->end_users->get(''));
    }

    public function testRoleGrantsListUnwrapsGrants(): void
    {
        $c = $this->client('{"data":{"grants":[]},"meta":{"cost":{}}}');
        $r = $c->end_users->role_grants->list();
        $this->assertSent('GET', '/@portal/end-user-role-grants');
        $this->assertSame([], $r->data);
        $g = '{"id":"eurg_1","endUserId":"eu_1","role":"billing-manager","grantedAt":"2026-10-26T17:59:56.815Z","grantedBy":"usr_1"}';
        $d = $this->client('{"data":{"grants":[' . $g . ']},"meta":{}}');
        $r = $d->end_users->role_grants->list('eu_1');
        $this->assertSent('GET', '/@portal/end-user-role-grants', ['endUserId' => 'eu_1']);
        $this->assertSame('eurg_1', $r->data[0]['id']);
    }

    public function testRoleGrantsGrantUnwrapsGrant(): void
    {
        $g = '{"id":"eurg_1","endUserId":"eu_1","role":"billing-manager","grantedAt":"t","grantedBy":"usr_1"}';
        $c = $this->client('{"data":{"grant":' . $g . '},"meta":{}}');
        $r = $c->end_users->role_grants->grant('eu_1', 'billing-manager');
        $this->assertSent('POST', '/@portal/end-user-role-grants', [], '{"endUserId":"eu_1","role":"billing-manager"}');
        $this->assertSame('eurg_1', $r->data['id']);
        $this->assertInvalid(fn () => $c->end_users->role_grants->grant('', 'r'));
        $this->assertInvalid(fn () => $c->end_users->role_grants->grant('eu_1', str_repeat('r', 129)));
    }

    public function testRoleGrantsRevoke(): void
    {
        $c = $this->client('{"data":{"revoked":true,"revokedAt":"2026-10-26T18:00:00.000Z"},"meta":{}}');
        $r = $c->end_users->role_grants->revoke('eurg_1');
        $this->assertSent('DELETE', '/@portal/end-user-role-grants/eurg_1');
        $this->assertTrue($r->data['revoked']);
        $this->assertSame('2026-10-26T18:00:00.000Z', $r->data['revokedAt']);
        $d = $this->client('{"data":{"revoked":false,"revokedAt":null},"meta":{}}');
        $r = $d->end_users->role_grants->revoke('eurg_nope');
        $this->assertFalse($r->data['revoked']);
        $this->assertNull($r->data['revokedAt']);
    }

    public function testProjectSlugRequired(): void
    {
        $cfg = new HttpClientConfig(base_url: 'https://acme.api-de01.k9o.io', api_key: 'k', transport: fn () => []);
        foreach ([fn () => (new \K9o\Schedules($cfg))->list(), fn () => (new \K9o\EndUsers($cfg))->list(), fn () => (new \K9o\FunctionTriggers($cfg))->list('fn')] as $fn) {
            try {
                $fn();
                $this->fail('expected KError');
            } catch (KError $e) {
                $this->assertSame('K9O_MISSING_PROJECT_CONTEXT', $e->code);
            }
        }
    }
}
