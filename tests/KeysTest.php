<?php

declare(strict_types=1);

namespace K9o\Tests;

use K9o\HttpClientConfig;
use K9o\K9oClient;
use K9o\KError;
use PHPUnit\Framework\TestCase;

/** keys: list, get and rotate, with the fields and every refusal of the rotate route. */
final class KeysTest extends TestCase
{
    /** @var list<array{method:string,url:string,body:?string}> */
    private array $calls = [];

    /** @param list<array<string,mixed>> $responses one per call; the last repeats */
    private function client(array $responses): K9oClient
    {
        $this->calls = [];
        $transport = function (string $m, string $u, array $h, ?string $b) use ($responses): array {
            $this->calls[] = ['method' => $m, 'url' => $u, 'body' => $b, 'headers' => $h];
            return $responses[min(count($this->calls) - 1, count($responses) - 1)] + ['location' => null, 'error' => ''];
        };
        $cfg = new HttpClientConfig(base_url: 'https://acme.api-de01.k9o.io', api_key: 'k', project_slug: 'portal', transport: $transport);
        $r = new \ReflectionClass(K9oClient::class);
        $c = $r->newInstanceWithoutConstructor();
        $r->getConstructor()->invoke($c, $cfg);
        return $c;
    }

    private const PLATFORM_KEY = '{"id":"vkey_0b1c","version":3,"status":"active","custodyMode":"PLATFORM_MANAGED","createdAt":"2026-09-01T08:00:00.000Z","rotatedAt":"2026-10-01T08:00:00.000Z","byokRef":null,"hyokRef":null}';
    private const BYOK_KEY = '{"id":"vkey_7d2e","version":2,"status":"revoked","custodyMode":"BYOK","createdAt":"2026-06-01T08:00:00.000Z","rotatedAt":null,"byokRef":{"provider":"aws-kms","region":"eu-central-1","externalKeyFingerprint":"Zm9vYmFyYmF6cXV4"},"hyokRef":null}';
    private const HYOK_KEY = '{"id":"vkey_9a4f","version":1,"status":"rotating","custodyMode":"HYOK","createdAt":"2026-05-01T08:00:00.000Z","rotatedAt":null,"byokRef":null,"hyokRef":{"clusterId":"hsm_1","clusterName":"berlin-hsm","externalKeyFingerprint":"cXV4YmF6Zm9vYmFy"}}';

    private const STEP_UP_BODY = '{"code":"K9O_STEP_UP_REQUIRED","message":"Fresh MFA required","context":{"stepUp":{"scopeSetRoot":"ssr_abc123","nonce":"n_9f8e7d","minTier":"T3_KEY_POSSESSION","methods":["webauthn","dpop","mtls"],"maxAgeSec":120,"singleUse":true,"rpId":"acme.k9o.io"}}}';
    private const ROTATED = '{"data":{"keyId":"vkey_0b1c","previousVersion":3,"newVersion":4,"status":"rotated"},"meta":{}}';

    /** @param array{headers:list<string>} $call */
    private static function proof_header(array $call): ?string
    {
        foreach ($call['headers'] as $h) {
            if (stripos($h, 'x-k9o-step-up-proof:') === 0) {
                return trim(substr($h, 20));
            }
        }
        return null;
    }

    private function assertSent(string $method, string $path, ?string $query = null, ?string $body = null): void
    {
        $this->assertCount(1, $this->calls);
        $this->assertSame($method, $this->calls[0]['method']);
        $this->assertSame($path, parse_url($this->calls[0]['url'], PHP_URL_PATH));
        $this->assertSame($query, parse_url($this->calls[0]['url'], PHP_URL_QUERY));
        $this->assertSame($body, $this->calls[0]['body']);
    }

    public function testListDefaultsToTheActiveKey(): void
    {
        $c = $this->client([['status' => 200, 'body' => '{"data":{"items":[' . self::PLATFORM_KEY . '],"nextCursor":null},"meta":{}}']]);
        $r = $c->keys->list();
        $this->assertSent('GET', '/@portal/vault/keys');
        $key = $r->data['items'][0];
        $this->assertSame('vkey_0b1c', $key['id']);
        $this->assertSame(3, $key['version']);
        $this->assertSame('active', $key['status']);
        $this->assertSame('PLATFORM_MANAGED', $key['custodyMode']);
        $this->assertSame('2026-09-01T08:00:00.000Z', $key['createdAt']);
        $this->assertSame('2026-10-01T08:00:00.000Z', $key['rotatedAt']);
        $this->assertNull($key['byokRef']);
        $this->assertNull($key['hyokRef']);
        $this->assertArrayNotHasKey('nextCursor', $r->data);
    }

    public function testListAllSendsStatusAndDecodesByokAndHyokRefs(): void
    {
        $c = $this->client([['status' => 200, 'body' => '{"data":{"items":[' . self::PLATFORM_KEY . ',' . self::BYOK_KEY . ',' . self::HYOK_KEY . '],"nextCursor":"cur_2"},"meta":{}}']]);
        $r = $c->keys->list('all');
        $this->assertSent('GET', '/@portal/vault/keys', 'status=all');
        $this->assertSame(['provider' => 'aws-kms', 'region' => 'eu-central-1', 'externalKeyFingerprint' => 'Zm9vYmFyYmF6cXV4'], $r->data['items'][1]['byokRef']);
        $this->assertSame(['clusterId' => 'hsm_1', 'clusterName' => 'berlin-hsm', 'externalKeyFingerprint' => 'cXV4YmF6Zm9vYmFy'], $r->data['items'][2]['hyokRef']);
        $this->assertSame('revoked', $r->data['items'][1]['status']);
        $this->assertArrayNotHasKey('nextCursor', $r->data, 'the list is unpaged: a cursor the gateway sends is not exposed');
        foreach ($r->data['items'] as $key) {
            $this->assertArrayNotHasKey('keyMaterial', $key);
        }
    }

    public function testListRefusesAnUnknownStatusBeforeSending(): void
    {
        $c = $this->client([['status' => 200, 'body' => '{}']]);
        try {
            $c->keys->list('revoked');
            $this->fail('expected KError');
        } catch (KError $e) {
            $this->assertSame('K9O_INVALID_FIELD_VALUE', $e->code);
        }
        $this->assertSame([], $this->calls);
    }

    public function testGet(): void
    {
        $c = $this->client([['status' => 200, 'body' => '{"data":' . self::BYOK_KEY . ',"meta":{}}']]);
        $r = $c->keys->get('vkey_7d2e');
        $this->assertSent('GET', '/@portal/vault/keys/vkey_7d2e');
        $this->assertSame('BYOK', $r->data['custodyMode']);
        $this->assertNull($r->data['rotatedAt']);
    }

    public function testKeyIdIsEncodedAndChecked(): void
    {
        $c = $this->client([['status' => 200, 'body' => '{"data":{},"meta":{}}']]);
        $c->keys->get('a/b');
        $this->assertSame('/@portal/vault/keys/a%2Fb', parse_url($this->calls[0]['url'], PHP_URL_PATH));
        foreach (['', '..'] as $bad) {
            try {
                $c->keys->rotate($bad);
                $this->fail('expected KError');
            } catch (KError $e) {
                $this->assertSame('K9O_INVALID_FIELD_VALUE', $e->code);
            }
        }
        $this->assertCount(1, $this->calls);
    }

    public function testRotate(): void
    {
        $c = $this->client([['status' => 200, 'body' => '{"data":{"keyId":"vkey_0b1c","previousVersion":3,"newVersion":4,"status":"rotated"},"meta":{}}']]);
        $r = $c->keys->rotate('vkey_0b1c');
        $this->assertSent('POST', '/@portal/vault/keys/vkey_0b1c/rotate');
        $this->assertSame(['keyId' => 'vkey_0b1c', 'previousVersion' => 3, 'newVersion' => 4, 'status' => 'rotated'], $r->data);
    }

    /** @return array<string, array{int, string, string, ?string}> */
    public static function refusals(): array
    {
        return [
            'step-up required' => [401, 'K9O_STEP_UP_REQUIRED', self::STEP_UP_BODY, null],
            'rotation in flight' => [409, 'K9O_STATE_CONFLICT', '{"code":"K9O_STATE_CONFLICT","message":"busy","context":{"reason":"rotation_in_flight"}}', 'rotation_in_flight'],
            'key not active' => [409, 'K9O_STATE_CONFLICT', '{"code":"K9O_STATE_CONFLICT","message":"not active","context":{"reason":"key_not_active"}}', 'key_not_active'],
            'trust zone' => [403, 'K9O_TRUST_ZONE_VIOLATION', '{"code":"K9O_TRUST_ZONE_VIOLATION","message":"person only"}', null],
            'audit write failed' => [500, 'K9O_INTERNAL_ERROR', '{"code":"K9O_INTERNAL_ERROR","message":"x","context":{"reason":"vault_audit_write_failed"}}', 'vault_audit_write_failed'],
            'key service down' => [502, 'K9O_UPSTREAM_UNAVAILABLE', '{"code":"K9O_UPSTREAM_UNAVAILABLE","message":"x"}', null],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusals')]
    public function testRotateRefusalsAreTypedAndNotRetried(int $status, string $code, string $body, ?string $reason): void
    {
        $c = $this->client([['status' => $status, 'body' => $body]]);
        try {
            $c->keys->rotate('vkey_0b1c');
            $this->fail('expected KError');
        } catch (KError $e) {
            $this->assertSame($code, $e->code);
            $this->assertSame($status, $e->status);
            if ($reason !== null) {
                $this->assertSame($reason, $e->context['reason']);
            }
        }
        $this->assertCount(1, $this->calls, 'a rotation is never retried');
    }

    public function testStepUpChallengeIsReachableOnTheErrorWithoutAHook(): void
    {
        $c = $this->client([['status' => 401, 'body' => self::STEP_UP_BODY]]);
        try {
            $c->keys->rotate('vkey_0b1c');
            $this->fail('expected KError');
        } catch (KError $e) {
            $this->assertSame('K9O_STEP_UP_REQUIRED', $e->code);
            $ch = $e->step_up();
            $this->assertSame('ssr_abc123', $ch->scope_set_root);
            $this->assertSame('n_9f8e7d', $ch->nonce);
            $this->assertSame(['webauthn', 'dpop', 'mtls'], $ch->methods);
            $this->assertSame(120, $ch->max_age_sec);
            $this->assertSame('T3_KEY_POSSESSION', $ch->min_tier);
            $this->assertTrue($ch->single_use);
            $this->assertSame('acme.k9o.io', $ch->rp_id);
            $this->assertSame('ssr_abc123', $e->context['stepUp']['scopeSetRoot']);
        }
        $this->assertCount(1, $this->calls);
        $this->assertNull(self::proof_header($this->calls[0]));
    }

    public function testStepUpHookMakesTheProofAndTheRequestIsRetriedOnceWithTheHeader(): void
    {
        $c = $this->client([['status' => 401, 'body' => self::STEP_UP_BODY], ['status' => 200, 'body' => self::ROTATED]]);
        $seen = [];
        $r = $c->keys->rotate('vkey_0b1c', ['step_up' => function (\K9o\StepUpChallenge $ch, string $method, string $url) use (&$seen): array {
            $seen = [$ch->scope_set_root, $ch->nonce, $ch->methods, $ch->max_age_sec, $ch->rp_id, $method, $url];
            return ['method' => 'dpop', 'proof' => 'eyJ.proof+/=='];
        }]);
        $this->assertSame('rotated', $r->data['status']);
        $this->assertSame(['ssr_abc123', 'n_9f8e7d', ['webauthn', 'dpop', 'mtls'], 120, 'acme.k9o.io', 'POST', 'https://acme.api-de01.k9o.io/@portal/vault/keys/vkey_0b1c/rotate'], $seen);
        $this->assertCount(2, $this->calls);
        $this->assertNull(self::proof_header($this->calls[0]));
        $this->assertSame($this->calls[0]['url'], $this->calls[1]['url']);
        $this->assertSame('POST', $this->calls[1]['method']);
        $header = self::proof_header($this->calls[1]);
        $this->assertNotNull($header);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/D', $header, 'base64url without padding');
        $decoded = json_decode(base64_decode(strtr($header, '-_', '+/')), true);
        $this->assertSame(['scopeSetRoot' => 'ssr_abc123', 'nonce' => 'n_9f8e7d', 'method' => 'dpop', 'proof' => 'eyJ.proof+/=='], $decoded);
    }

    public function testStepUpHookThatThrowsPropagatesAndNothingIsRetried(): void
    {
        $c = $this->client([['status' => 401, 'body' => self::STEP_UP_BODY], ['status' => 200, 'body' => self::ROTATED]]);
        try {
            $c->keys->rotate('vkey_0b1c', ['step_up' => function (): array {
                throw new \RuntimeException('user cancelled');
            }]);
            $this->fail('expected the hook exception');
        } catch (\RuntimeException $e) {
            $this->assertSame('user cancelled', $e->getMessage());
        }
        $this->assertCount(1, $this->calls);
    }

    public function testASecondStepUp401IsNotRetried(): void
    {
        foreach ([self::STEP_UP_BODY, '{"code":"K9O_STEP_UP_PROOF_MALFORMED","message":"bad proof"}'] as $second) {
            $c = $this->client([['status' => 401, 'body' => self::STEP_UP_BODY], ['status' => 401, 'body' => $second], ['status' => 200, 'body' => self::ROTATED]]);
            $calls = 0;
            try {
                $c->keys->rotate('vkey_0b1c', ['step_up' => function () use (&$calls): array {
                    $calls++;
                    return ['method' => 'webauthn', 'proof' => 'p'];
                }]);
                $this->fail('expected KError');
            } catch (KError $e) {
                $this->assertSame(401, $e->status);
            }
            $this->assertSame(1, $calls);
            $this->assertCount(2, $this->calls);
        }
    }

    public function testStepUpHookAnswerIsChecked(): void
    {
        foreach ([['method' => 'sms', 'proof' => 'p'], ['method' => 'dpop'], 'proof', ['method' => '', 'proof' => 'p']] as $answer) {
            $c = $this->client([['status' => 401, 'body' => self::STEP_UP_BODY], ['status' => 200, 'body' => self::ROTATED]]);
            try {
                $c->keys->rotate('vkey_0b1c', ['step_up' => fn () => $answer]);
                $this->fail('expected KError');
            } catch (KError $e) {
                $this->assertSame('K9O_INVALID_FIELD_VALUE', $e->code);
            }
            $this->assertCount(1, $this->calls);
        }
    }

    public function testStepUpHookIsNotCalledForOtherRefusalsOrWithoutAChallenge(): void
    {
        foreach ([['status' => 403, 'body' => '{"code":"K9O_TRUST_ZONE_VIOLATION","message":"x"}'], ['status' => 401, 'body' => '{"code":"K9O_STEP_UP_REQUIRED","message":"x"}']] as $first) {
            $c = $this->client([$first]);
            $called = false;
            try {
                $c->keys->rotate('vkey_0b1c', ['step_up' => function () use (&$called): array {
                    $called = true;
                    return ['method' => 'dpop', 'proof' => 'p'];
                }]);
                $this->fail('expected KError');
            } catch (KError $e) {
                $this->assertNull($e->step_up());
            }
            $this->assertFalse($called);
            $this->assertCount(1, $this->calls);
        }
    }

    public function testRotateChecksItsOptions(): void
    {
        $c = $this->client([['status' => 200, 'body' => self::ROTATED]]);
        foreach ([['nope' => 1], ['step_up' => 'not-callable-xyz']] as $opts) {
            try {
                $c->keys->rotate('vkey_0b1c', $opts);
                $this->fail('expected KError');
            } catch (KError $e) {
                $this->assertSame('K9O_INVALID_FIELD_VALUE', $e->code);
            }
        }
        $this->assertSame([], $this->calls);
    }

    public function testRateCapSurfacesRetryAfterFromTheHeader(): void
    {
        $body = '{"code":"K9O_RATE_LIMITED","message":"cap","context":{"reason":"rotation_rate_cap"}}';
        $c = $this->client([['status' => 429, 'body' => $body, 'retry_after' => '5400']]);
        try {
            $c->keys->rotate('vkey_0b1c');
            $this->fail('expected KError');
        } catch (KError $e) {
            $this->assertSame('K9O_RATE_LIMITED', $e->code);
            $this->assertSame(429, $e->status);
            $this->assertSame('rotation_rate_cap', $e->context['reason']);
            $this->assertSame(5400.0, $e->retry_after_sec);
        }
        $this->assertCount(1, $this->calls);
    }

    public function testRateCapPrefersTheBodysRetryAfterSec(): void
    {
        $body = '{"code":"K9O_RATE_LIMITED","message":"cap","context":{"reason":"rotation_rate_cap"},"recommendation":{"action":"wait","retryAfterSec":120}}';
        $c = $this->client([['status' => 429, 'body' => $body, 'retry_after' => '5400']]);
        try {
            $c->keys->rotate('vkey_0b1c');
            $this->fail('expected KError');
        } catch (KError $e) {
            $this->assertSame(120.0, $e->retry_after_sec);
        }
    }

    public function testReadRefusalsForNonPersonCredentials(): void
    {
        $c = $this->client([['status' => 403, 'body' => '{"code":"K9O_TRUST_ZONE_VIOLATION","message":"x"}']]);
        foreach ([fn () => $c->keys->list(), fn () => $c->keys->get('vkey_1')] as $f) {
            try {
                $f();
                $this->fail('expected KError');
            } catch (KError $e) {
                $this->assertSame('K9O_TRUST_ZONE_VIOLATION', $e->code);
            }
        }
    }
}
