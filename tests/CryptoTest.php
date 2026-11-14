<?php

declare(strict_types=1);

namespace K9o\Tests;

use K9o\HttpClientConfig;
use K9o\K9oClient;
use K9o\KError;
use PHPUnit\Framework\TestCase;

/** crypto: encrypt, decrypt and rewrap over a stubbed transport. */
final class CryptoTest extends TestCase
{
    /** @var list<array{method:string,url:string,body:?string}> */
    private array $calls = [];

    /** @param list<array<string,mixed>> $responses one per call; the last repeats */
    private function client(array $responses, ?array $expectedKeyRefs = null): K9oClient
    {
        $this->calls = [];
        $transport = function (string $m, string $u, array $h, ?string $b) use ($responses): array {
            $this->calls[] = ['method' => $m, 'url' => $u, 'body' => $b];
            return $responses[min(count($this->calls) - 1, count($responses) - 1)] + ['location' => null, 'error' => ''];
        };
        $cfg = new HttpClientConfig(base_url: 'https://acme.api-de01.k9o.io', api_key: 'k', project_slug: 'portal', transport: $transport, expected_key_refs: $expectedKeyRefs);
        $r = new \ReflectionClass(K9oClient::class);
        $c = $r->newInstanceWithoutConstructor();
        $r->getConstructor()->invoke($c, $cfg);
        return $c;
    }

    private static function ok(array $items): array
    {
        return ['status' => 200, 'body' => json_encode(['data' => ['items' => $items], 'meta' => new \stdClass()])];
    }

    private static function mode(string $m = 'PLATFORM_MANAGED', string $epoch = 'e1'): array
    {
        return ['status' => 200, 'body' => json_encode(['data' => ['custodyMode' => $m, 'epoch' => $epoch], 'meta' => new \stdClass()])];
    }

    private static function modeR(string $m, array $extra): array
    {
        return ['status' => 200, 'body' => json_encode(['data' => ['custodyMode' => $m] + $extra, 'meta' => new \stdClass()])];
    }

    private static function flow(string $route, string $mode = 'BYOK', string $epoch = 'e2'): array
    {
        return ['status' => 409, 'body' => json_encode(['code' => 'K9O_ZK_STORE_FLOW_REQUIRED', 'message' => 'client route', 'context' => ['custodyMode' => $mode, 'route' => $route, 'epoch' => $epoch]])];
    }

    /** @return list<string> the "METHOD /path" of each recorded call */
    private function paths(): array
    {
        return array_map(fn ($c) => $c['method'] . ' ' . parse_url($c['url'], PHP_URL_PATH), $this->calls);
    }

    private function sentBody(int $i = 0): array
    {
        return json_decode((string) $this->calls[$i]['body'], true);
    }

    public function testEncryptModeCheckNamesTheCryptAndPublicModeDoesNot(): void
    {
        $c = $this->client([self::mode(), self::ok([['ciphertext' => 'x']]), self::mode()]);
        $c->crypto->encrypt('customer-notes', ['p']);
        $this->assertSame('crypt=customer-notes', parse_url($this->calls[0]['url'], PHP_URL_QUERY));
        $this->calls = [];
        $c->crypto->mode();
        $this->assertCount(1, $this->calls);
        $this->assertNull(parse_url($this->calls[0]['url'], PHP_URL_QUERY));
    }

    public function testModeReturnsTheRouteTheGatewaySent(): void
    {
        foreach (['server', 'client'] as $route) {
            $c = $this->client([self::modeR('HYOK', ['epoch' => 'e1', 'route' => $route]), self::modeR('HYOK', ['epoch' => 'e1', 'route' => $route])]);
            $this->assertSame($route, $c->crypto->mode()->route);
            $this->assertSame($route, $c->crypto->mode('customer-notes')->route);
        }
    }

    public function testModeRouteIsNullWhenAbsentOrUnknown(): void
    {
        foreach ([[], ['route' => 'edge'], ['route' => null], ['route' => 7]] as $extra) {
            $a = self::modeR('HYOK', ['epoch' => 'e1'] + $extra);
            $c = $this->client([$a, $a, $a]);
            $this->assertNull($c->crypto->mode()->route, json_encode($extra));
            $this->assertNull($c->crypto->mode('customer-notes')->route, json_encode($extra));
            $this->assertSame('HYOK', $c->crypto->mode()->custodyMode);
        }
    }

    public function testPublicModeTakesAnOptionalCrypt(): void
    {
        $c = $this->client([self::mode(), self::mode()]);
        $this->assertSame('PLATFORM_MANAGED', $c->crypto->mode('customer-notes')->custodyMode);
        $this->assertCount(1, $this->calls);
        $this->assertSame('crypt=customer-notes', parse_url($this->calls[0]['url'], PHP_URL_QUERY));
        $this->calls = [];
        $c->crypto->mode();
        $this->assertNull(parse_url($this->calls[0]['url'], PHP_URL_QUERY));
        $this->calls = [];
        foreach (['', 'actions', 'Upper', 'a b', str_repeat('x', 65)] as $bad) {
            try {
                $c->crypto->mode($bad);
                $this->fail('expected K9O_INVALID_FIELD_VALUE');
            } catch (KError $e) {
                $this->assertSame('K9O_INVALID_FIELD_VALUE', $e->code);
            }
        }
        $this->assertSame([], $this->calls);
    }

    public function testEncryptSendsBase64PlaintextAndContextInOrder(): void
    {
        $c = $this->client([self::mode(), self::ok([['ciphertext' => 'Y3QxAA=='], ['ciphertext' => 'Y3QyAA==']])]);
        $r = $c->crypto->encrypt('payments', ['hello', ['plaintext' => "\x00\xff bytes", 'context' => 'order:42']]);
        $this->assertSame(['GET /@portal/crypto/mode', 'POST /@portal/crypto/encrypt'], $this->paths());
        $this->assertSame(['crypt' => 'payments', 'items' => [['plaintext' => base64_encode('hello')], ['plaintext' => base64_encode("\x00\xff bytes"), 'context' => 'order:42']], 'custodyEpoch' => 'e1'], $this->sentBody(1));
        $this->assertCount(2, $r->items);
        $this->assertSame('Y3QxAA==', $r->items[0]->ciphertext);
        $this->assertSame('Y3QyAA==', $r->items[1]->ciphertext);
        $this->assertTrue($r->items[0]->ok());
        $this->assertNull($r->items[0]->plaintext);
    }

    public function testDecryptDecodesPlaintextAndKeepsPerItemFailuresInOrder(): void
    {
        $c = $this->client([self::ok([
            ['plaintext' => base64_encode("\x00\x01raw")],
            ['code' => 'K9O_ENVELOPE_INTEGRITY_FAILURE', 'message' => 'cannot open'],
            ['plaintext' => base64_encode('third'), 'note' => 'extra'],
        ])]);
        $r = $c->crypto->decrypt('payments', ['Y3Qx', ['ciphertext' => 'Y3Qy', 'context' => 'order:42'], 'Y3Qz']);
        $this->assertSame('/@portal/crypto/decrypt', parse_url($this->calls[0]['url'], PHP_URL_PATH));
        $this->assertSame(['crypt' => 'payments', 'items' => [['ciphertext' => 'Y3Qx'], ['ciphertext' => 'Y3Qy', 'context' => 'order:42'], ['ciphertext' => 'Y3Qz']]], $this->sentBody());
        $this->assertSame("\x00\x01raw", $r->items[0]->plaintext);
        $this->assertFalse($r->items[1]->ok());
        $this->assertSame('K9O_ENVELOPE_INTEGRITY_FAILURE', $r->items[1]->code);
        $this->assertSame('cannot open', $r->items[1]->message);
        $this->assertNull($r->items[1]->plaintext);
        $this->assertSame('third', $r->items[2]->plaintext);
        $this->assertSame(['note' => 'extra'], $r->items[2]->extra);
    }

    public function testRewrapReturnsNewCiphertext(): void
    {
        $c = $this->client([self::ok([['ciphertext' => 'bmV3']])]);
        $r = $c->crypto->rewrap('payments', [['ciphertext' => 'b2xk', 'context' => 'c']]);
        $this->assertSame('/@portal/crypto/rewrap', parse_url($this->calls[0]['url'], PHP_URL_PATH));
        $this->assertSame(['crypt' => 'payments', 'items' => [['ciphertext' => 'b2xk', 'context' => 'c']]], $this->sentBody());
        $this->assertSame('bmV3', $r->items[0]->ciphertext);
    }

    public function testValidationHappensBeforeAnythingIsSent(): void
    {
        $c = $this->client([self::mode(), self::ok([['ciphertext' => 'x']])]);
        $big = str_repeat('a', 65537);
        $cases = [
            'K9O_INVALID_FIELD_VALUE' => [
                fn () => $c->crypto->encrypt('', ['a']),
                fn () => $c->crypto->encrypt('Payments', ['a']),
                fn () => $c->crypto->encrypt('under_score', ['a']),
                fn () => $c->crypto->encrypt(str_repeat('a', 65), ['a']),
                fn () => $c->crypto->encrypt('k', []),
                fn () => $c->crypto->encrypt('k', array_fill(0, 101, 'a')),
                fn () => $c->crypto->encrypt('k', ['a' => 'x']),
                fn () => $c->crypto->encrypt('k', [5]),
                fn () => $c->crypto->encrypt('k', [['plaintext' => 'a', 'context' => str_repeat('c', 257)]]),
                fn () => $c->crypto->encrypt('k', [['plaintext' => 'a', 'context' => '']]),
                fn () => $c->crypto->encrypt('k', [['plaintext' => 'a', 'context' => "\xff"]]),
                fn () => $c->crypto->encrypt('k', [['plaintext' => 'a', 'keyId' => 'k1']]),
                fn () => $c->crypto->decrypt('k', ['']),
                fn () => $c->crypto->decrypt('k', ['not base64!']),
                fn () => $c->crypto->rewrap('k', [['plaintext' => 'a']]),
            ],
            'K9O_PAYLOAD_TOO_LARGE' => [
                fn () => $c->crypto->encrypt('k', [$big]),
                fn () => $c->crypto->encrypt('k', array_fill(0, 17, str_repeat('a', 65536))),
            ],
        ];
        foreach ($cases as $code => $fs) {
            foreach ($fs as $n => $f) {
                try {
                    $f();
                    $this->fail("expected $code for case $n");
                } catch (KError $e) {
                    $this->assertSame($code, $e->code, "case $n");
                }
            }
        }
        $this->assertSame([], $this->calls);
        // The limits themselves are accepted: 64 KiB per item, 1 MiB per call, 256-byte context, 100 items.
        $c = $this->client([self::mode(), self::ok(array_fill(0, 16, ['ciphertext' => 'x']))]);
        $c->crypto->encrypt('k', array_fill(0, 16, str_repeat('a', 65536)));
        $c = $this->client([self::mode(), self::ok([['ciphertext' => 'x']])]);
        $c->crypto->encrypt('k', [['plaintext' => 'a', 'context' => str_repeat('c', 256)]]);
        $c = $this->client([self::mode(), self::ok(array_fill(0, 100, ['ciphertext' => 'x']))]);
        $c->crypto->encrypt(str_repeat('a', 64), array_fill(0, 100, 'a'));
    }

    public function testTheNameActionsIsRefusedWithNoRequestAndActions2IsAccepted(): void
    {
        $c = $this->client([self::ok([['ciphertext' => 'x']])]);
        foreach (['encrypt' => ['a'], 'decrypt' => ['Y3Qx'], 'rewrap' => ['Y3Qx']] as $op => $items) {
            try {
                $c->crypto->$op('actions', $items);
                $this->fail("expected K9O_INVALID_FIELD_VALUE for $op");
            } catch (KError $e) {
                $this->assertSame('K9O_INVALID_FIELD_VALUE', $e->code);
                $this->assertSame('crypt must be 1 to 64 characters of a-z, 0-9 and -, and not "actions"', $e->getMessage());
            }
        }
        try {
            $c->crypto->federatedToken('actions', 'encrypt');
            $this->fail('expected K9O_INVALID_FIELD_VALUE for federatedToken');
        } catch (KError $e) {
            $this->assertSame('K9O_INVALID_FIELD_VALUE', $e->code);
        }
        $this->assertSame([], $this->calls);
        $c = $this->client([self::mode(), self::ok([['ciphertext' => 'x']])]);
        $c->crypto->encrypt('actions-2', ['a']);
        $this->assertSame('actions-2', $this->sentBody(1)['crypt']);
    }

    public function testEncryptCryptNotFoundPassesThroughUnchanged(): void
    {
        $c = $this->client([self::mode(), ['status' => 404, 'body' => json_encode(['code' => 'K9O_CRYPT_NOT_FOUND', 'message' => 'no', 'context' => new \stdClass()])]]);
        try {
            $c->crypto->encrypt('nope', ['a']);
            $this->fail('expected KError');
        } catch (KError $e) {
            $this->assertSame(\K9o\Crypto::CODE_CRYPT_NOT_FOUND, $e->code);
            $this->assertSame('K9O_CRYPT_NOT_FOUND', $e->code);
            $this->assertSame(404, $e->status);
        }
        $this->assertCount(2, $this->calls);
    }

    public function testEncryptCryptRetiredPassesThroughUnchanged(): void
    {
        $c = $this->client([self::mode(), ['status' => 409, 'body' => json_encode(['code' => 'K9O_CRYPT_RETIRED', 'message' => 'no', 'context' => new \stdClass()])]]);
        try {
            $c->crypto->encrypt('old', ['a']);
            $this->fail('expected KError');
        } catch (KError $e) {
            $this->assertSame(\K9o\Crypto::CODE_CRYPT_RETIRED, $e->code);
            $this->assertSame('K9O_CRYPT_RETIRED', $e->code);
            $this->assertSame(409, $e->status);
        }
        $this->assertCount(2, $this->calls);
    }

    public function testNeedsAProject(): void
    {
        $cfg = new HttpClientConfig(base_url: 'https://acme.api-de01.k9o.io', api_key: 'k');
        $r = new \ReflectionClass(K9oClient::class);
        $c = $r->newInstanceWithoutConstructor();
        $r->getConstructor()->invoke($c, $cfg);
        $this->expectException(KError::class);
        $c->crypto->encrypt('k', ['a']);
    }

    /** @return array<string, array{int, string, string, ?string}> */
    public static function errors(): array
    {
        return [
            'integrity' => [400, 'K9O_ENVELOPE_INTEGRITY_FAILURE', '{"code":"K9O_ENVELOPE_INTEGRITY_FAILURE","message":"cannot open","context":{}}', null],
            'retired' => [409, 'K9O_SEALED_UNDER_RETIRED_KEY', '{"code":"K9O_SEALED_UNDER_RETIRED_KEY","message":"retired","context":{"resealableUntil":"2026-11-03T00:00:00.000Z"}}', null],
            'too large' => [413, 'K9O_PAYLOAD_TOO_LARGE', '{"code":"K9O_PAYLOAD_TOO_LARGE","message":"big"}', null],
            'rate' => [429, 'K9O_RATE_LIMITED', '{"code":"K9O_RATE_LIMITED","message":"slow down"}', '7'],
            'key service' => [503, 'K9O_KEY_SERVICE_UNAVAILABLE', '{"code":"K9O_KEY_SERVICE_UNAVAILABLE","message":"down"}', null],
            'byok' => [503, 'K9O_BYOK_KEY_UNREACHABLE', '{"code":"K9O_BYOK_KEY_UNREACHABLE","message":"x"}', null],
            'hyok' => [503, 'K9O_HYOK_CLUSTER_UNREACHABLE', '{"code":"K9O_HYOK_CLUSTER_UNREACHABLE","message":"x"}', null],
            'not live yet' => [404, 'K9O_NOT_FOUND', '{"code":"K9O_NOT_FOUND","message":"no route"}', null],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('errors')]
    public function testEveryErrorIsTypedAndNeverRetried(int $status, string $code, string $body, ?string $retry_after): void
    {
        foreach (['encrypt' => ['a'], 'decrypt' => ['Y3Qx'], 'rewrap' => ['Y3Qx']] as $op => $items) {
            $failure = ['status' => $status, 'body' => $body, 'retry_after' => $retry_after];
            $c = $this->client($op === 'encrypt' ? [self::mode(), $failure, self::ok([['ciphertext' => 'x']])] : [$failure, self::ok([['ciphertext' => 'x']])]);
            try {
                $c->crypto->$op('k', $items);
                $this->fail('expected KError');
            } catch (KError $e) {
                $this->assertSame($code, $e->code);
                $this->assertSame($status, $e->status);
                if ($retry_after !== null) {
                    $this->assertSame(7.0, $e->retry_after_sec);
                }
                if ($code === 'K9O_SEALED_UNDER_RETIRED_KEY') {
                    $this->assertSame('2026-11-03T00:00:00.000Z', $e->context['resealableUntil']);
                }
            }
            $this->assertCount($op === 'encrypt' ? 2 : 1, $this->calls, "$op: a failure is not retried");
        }
    }

    public function testMalformedAnswersAreInternalErrors(): void
    {
        foreach ([self::ok([]), self::ok([['ciphertext' => 'a'], ['ciphertext' => 'b']]), self::ok(['x']), ['status' => 200, 'body' => '{"data":{},"meta":{}}'], self::ok([['plaintext' => '***']])] as $resp) {
            $c = $this->client([$resp]);
            try {
                $c->crypto->decrypt('k', ['Y3Qx']);
                $this->fail('expected KError');
            } catch (KError $e) {
                $this->assertSame('K9O_INTERNAL_ERROR', $e->code);
            }
        }
    }

    public function testEncryptChecksModeOnEveryCallWithoutCache(): void
    {
        $c = $this->client([self::mode(), self::ok([['ciphertext' => 'a']]), self::mode('PLATFORM_MANAGED', 'e9'), self::ok([['ciphertext' => 'b']])]);
        $c->crypto->encrypt('k', ['x']);
        $c->crypto->encrypt('k', ['y']);
        $this->assertSame(['GET /@portal/crypto/mode', 'POST /@portal/crypto/encrypt', 'GET /@portal/crypto/mode', 'POST /@portal/crypto/encrypt'], $this->paths());
        $this->assertSame('e9', $this->sentBody(3)['custodyEpoch']);
    }

    public function testModeReturnsCustodyModeAndEpoch(): void
    {
        $c = $this->client([self::mode('HYOK', 'ep-7')]);
        $m = $c->crypto->mode();
        $this->assertSame('HYOK', $m->custodyMode);
        $this->assertSame('ep-7', $m->epoch);
        $this->assertSame(['GET /@portal/crypto/mode'], $this->paths());
    }

    /** @return array<string, array{string}> */
    public static function clientModes(): array
    {
        return ['byok' => ['BYOK'], 'hyok' => ['HYOK']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('clientModes')]
    public function testClientModeWithoutCoreFailsClosedAndSendsNoPlaintext(string $mode): void
    {
        $c = $this->client([self::mode($mode), self::ok([['ciphertext' => 'x']])]);
        try {
            $c->crypto->encrypt('k', ['secret']);
            $this->fail('expected KError');
        } catch (KError $e) {
            $this->assertSame('K9O_ZK_CLIENT_CORE_UNAVAILABLE', $e->code);
            $this->assertSame(\K9o\Crypto::CODE_CLIENT_CORE_UNAVAILABLE, $e->code);
            $this->assertSame(501, $e->status);
            $this->assertSame(['custodyMode' => $mode, 'requirement' => 'kibo-client-core'], $e->context);
            $this->assertStringContainsString('Kibo client core', $e->getMessage());
        }
        $this->assertSame(['GET /@portal/crypto/mode'], $this->paths());
    }

    public function testClientModeWithCoreUsesCoreAndMakesNoServerEncrypt(): void
    {
        $core = new FakeCore();
        $c = $this->client([self::mode('BYOK'), self::ok([['ciphertext' => 'x']])]);
        $c->crypto->useClientCore($core);
        $r = $c->crypto->encrypt('k', ['secret', ['plaintext' => 'p2', 'context' => 'ctx']]);
        $this->assertSame([['encrypt', 'k', [['plaintext' => 'secret', 'context' => null], ['plaintext' => 'p2', 'context' => 'ctx']]]], $core->calls);
        $this->assertSame('core-encrypt', $r->items[0]->ciphertext);
        $this->assertSame(['GET /@portal/crypto/mode'], $this->paths());
    }

    public function testByokMissingRouteUsesClientCoreAndSendsNoServerEncrypt(): void
    {
        $core = new FakeCore();
        $c = $this->client([self::modeR('BYOK', ['epoch' => 'e1']), self::ok([['ciphertext' => 'x']])]);
        $c->crypto->useClientCore($core);
        $c->crypto->encrypt('k', ['secret']);
        $this->assertCount(1, $core->calls);
        $this->assertSame(['GET /@portal/crypto/mode'], $this->paths());
    }

    public function testByokExplicitServerRouteSendsServerEncryptAndSkipsCore(): void
    {
        $core = new FakeCore();
        $c = $this->client([self::modeR('BYOK', ['epoch' => 'e5', 'route' => 'server']), self::ok([['ciphertext' => 'x']])]);
        $c->crypto->useClientCore($core);
        $c->crypto->encrypt('k', ['secret']);
        $this->assertSame([], $core->calls);
        $this->assertSame(['GET /@portal/crypto/mode', 'POST /@portal/crypto/encrypt'], $this->paths());
        $this->assertSame('e5', $this->sentBody(1)['custodyEpoch'] ?? null);
    }

    public static function unknownRoutes(): array
    {
        return [['BYOK', 'bogus'], ['BYOK', 5], ['BYOK', 123], ['HYOK', 'Server'], ['HYOK', null], ['PLATFORM_MANAGED', 'bogus'], ['PLATFORM_MANAGED', 7]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unknownRoutes')]
    public function testUnknownRouteRefusesAndSendsNothing(string $mode, mixed $route): void
    {
        $core = new FakeCore();
        $c = $this->client([self::modeR($mode, ['epoch' => 'e1', 'route' => $route]), self::ok([['ciphertext' => 'x']])]);
        $c->crypto->useClientCore($core);
        try {
            $c->crypto->encrypt('k', ['secret']);
            $this->fail('expected refusal');
        } catch (KError $e) {
            $this->assertSame('K9O_CRYPTO_CUSTODY_UNKNOWN', $e->code);
            $this->assertSame($mode, $e->context['custodyMode']);
            if (is_string($route)) {
                $this->assertSame($route, $e->context['route']);
            } else {
                $this->assertArrayNotHasKey('route', $e->context);
            }
        }
        $this->assertSame([], $core->calls);
        $this->assertSame(['GET /@portal/crypto/mode'], $this->paths());
    }

    public function testByokServerRouteWithoutEpochRefuses(): void
    {
        $core = new FakeCore();
        $c = $this->client([self::modeR('BYOK', ['route' => 'server']), self::ok([['ciphertext' => 'x']])]);
        $c->crypto->useClientCore($core);
        try {
            $c->crypto->encrypt('k', ['secret']);
            $this->fail('expected refusal');
        } catch (KError $e) {
            $this->assertSame('K9O_CRYPTO_CUSTODY_UNKNOWN', $e->code);
        }
        $this->assertSame([], $core->calls);
        $this->assertSame(['GET /@portal/crypto/mode'], $this->paths());
    }

    public function testPlatformManagedWithRouteServerOrAbsentStillGoesToServer(): void
    {
        foreach ([[], ['route' => 'server']] as $extra) {
            $c = $this->client([self::modeR('PLATFORM_MANAGED', ['epoch' => 'e1'] + $extra), self::ok([['ciphertext' => 'x']])]);
            $c->crypto->encrypt('k', ['secret']);
            $this->assertSame(['GET /@portal/crypto/mode', 'POST /@portal/crypto/encrypt'], $this->paths());
        }
    }

    public function testRoutedByokReadsModeFreshOnEveryEncrypt(): void
    {
        $core = new FakeCore();
        $c = $this->client([self::modeR('BYOK', ['epoch' => 'e1']), self::modeR('BYOK', ['epoch' => 'e1', 'route' => 'server']), self::ok([['ciphertext' => 'x']])]);
        $c->crypto->useClientCore($core);
        $c->crypto->encrypt('k', ['a']);
        $c->crypto->encrypt('k', ['b']);
        $this->assertSame(['GET /@portal/crypto/mode', 'GET /@portal/crypto/mode', 'POST /@portal/crypto/encrypt'], $this->paths());
        $this->assertCount(1, $core->calls);
    }

    public function testExpectedKeyRefsArePassedToTheCoreOnEveryCall(): void
    {
        $refs = ['arn:aws:kms:eu-west-1:111122223333:key/abc', 'alias/orders'];
        $core = new FakeCore();
        $c = $this->client([self::mode('BYOK'), self::flow('client', 'BYOK'), self::flow('client', 'HYOK')], $refs);
        $c->crypto->useClientCore($core);
        $c->crypto->encrypt('k', ['a']);
        $c->crypto->decrypt('k', ['b2xk']);
        $c->crypto->rewrap('k', ['b2xk']);
        $this->assertSame([['expectedKeyRefs' => $refs], ['expectedKeyRefs' => $refs], ['expectedKeyRefs' => $refs]], $core->options);
    }

    /** @return array<string, array{\K9o\CryptoClientCore}> */
    public static function undeclaredCores(): array
    {
        return ['declares false' => [new UndeclaredCore()], 'no marker interface' => [new PlainCore()]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('undeclaredCores')]
    public function testPinWithACoreThatDoesNotDeclareEnforcementIsRefusedOnAllOps(\K9o\CryptoClientCore $core): void
    {
        $refs = ['alias/orders'];
        $c = $this->client([self::mode('BYOK'), self::flow('client', 'BYOK')], $refs);
        $c->crypto->useClientCore($core);
        foreach (['encrypt', 'decrypt', 'rewrap'] as $op) {
            try {
                $c->crypto->$op('k', [$op === 'encrypt' ? 'a' : 'b2xk']);
                $this->fail("expected KError for $op");
            } catch (KError $e) {
                $this->assertSame('K9O_CRYPTO_KEY_PIN_UNENFORCED', $e->code);
                $this->assertSame(\K9o\Crypto::CODE_KEY_PIN_UNENFORCED, $e->code);
                $this->assertNull($e->status);
                $this->assertSame('BYOK', $e->context['custodyMode']);
                $this->assertSame('client-core-enforces-expected-key-refs', $e->context['requirement']);
                $this->assertStringContainsString('EnforcesExpectedKeyRefs', (string) $e->recommendation);
            }
        }
        $this->assertSame([], $core instanceof FakeCore ? $core->calls : []);
        if ($core instanceof PlainCore) {
            $this->assertSame(0, $core->count);
        }
    }

    public function testNoPinWithACoreThatDoesNotDeclareEnforcementWorks(): void
    {
        $core = new UndeclaredCore();
        $c = $this->client([self::mode('BYOK'), self::flow('client')]);
        $c->crypto->useClientCore($core);
        $c->crypto->encrypt('k', ['a']);
        $c->crypto->decrypt('k', ['b2xk']);
        $this->assertCount(2, $core->calls);
        $this->assertSame([[], []], $core->options);
    }

    public function testKeyRefMatchesAzureIgnoresVersionAndCase(): void
    {
        $exp = ['https://Vault.Example.net/keys/Orders'];
        $this->assertTrue(\K9o\Crypto::keyRefMatches('https://vault.example.net/keys/orders/0123456789abcdef0123456789abcdef', $exp, \K9o\Crypto::PROVIDER_AZURE));
        $this->assertTrue(\K9o\Crypto::keyRefMatches('https://VAULT.example.net/keys/ORDERS', $exp, \K9o\Crypto::PROVIDER_AZURE));
        $this->assertFalse(\K9o\Crypto::keyRefMatches('https://vault.example.net/keys/other/0123', $exp, \K9o\Crypto::PROVIDER_AZURE));
        $this->assertFalse(\K9o\Crypto::keyRefMatches('https://other.example.net/keys/orders', $exp, \K9o\Crypto::PROVIDER_AZURE));
    }

    public function testKeyRefMatchesVaultIgnoresColonVersion(): void
    {
        $exp = ['transit/keys/orders'];
        $this->assertTrue(\K9o\Crypto::keyRefMatches('transit/keys/orders:3', $exp, \K9o\Crypto::PROVIDER_VAULT));
        $this->assertTrue(\K9o\Crypto::keyRefMatches('transit/keys/orders', ['transit/keys/orders:7'], \K9o\Crypto::PROVIDER_VAULT));
        $this->assertFalse(\K9o\Crypto::keyRefMatches('transit/keys/orders2:3', $exp, \K9o\Crypto::PROVIDER_VAULT));
        $this->assertFalse(\K9o\Crypto::keyRefMatches('other/keys/orders', $exp, \K9o\Crypto::PROVIDER_VAULT));
        $this->assertTrue(\K9o\Crypto::keyRefMatches('orders:2', ['orders'], \K9o\Crypto::PROVIDER_VAULT));
    }

    public function testKeyRefMatchesGcpAndAws(): void
    {
        $key = 'projects/acme/locations/europe-west1/keyRings/app/cryptoKeys/orders';
        $this->assertTrue(\K9o\Crypto::keyRefMatches($key . '/cryptoKeyVersions/4', [$key], \K9o\Crypto::PROVIDER_GCP));
        $this->assertTrue(\K9o\Crypto::keyRefMatches($key, [$key . '/cryptoKeyVersions/9'], \K9o\Crypto::PROVIDER_GCP));
        $this->assertFalse(\K9o\Crypto::keyRefMatches($key . 'x/cryptoKeyVersions/4', [$key], \K9o\Crypto::PROVIDER_GCP));
        $arn = 'arn:aws:kms:eu-west-1:111122223333:key/abc';
        $this->assertTrue(\K9o\Crypto::keyRefMatches($arn, [$arn], \K9o\Crypto::PROVIDER_AWS));
        $this->assertFalse(\K9o\Crypto::keyRefMatches($arn . ':1', [$arn], \K9o\Crypto::PROVIDER_AWS));
        $this->assertFalse(\K9o\Crypto::keyRefMatches('arn:aws:kms:eu-west-1:111122223333:key/ABC', [$arn], \K9o\Crypto::PROVIDER_AWS));
    }

    public function testKeyRefMatchesTakesAnExplicitProvider(): void
    {
        // vault: the colon is a version.
        $this->assertTrue(\K9o\Crypto::keyRefMatches('alias/orders:2', ['alias/orders'], \K9o\Crypto::PROVIDER_VAULT));
        // aws: the whole reference counts, so the colon is part of it.
        $this->assertFalse(\K9o\Crypto::keyRefMatches('alias/orders:2', ['alias/orders'], \K9o\Crypto::PROVIDER_AWS));
        $this->assertTrue(\K9o\Crypto::keyRefMatches('alias/orders', ['alias/orders'], 'aws'));
        // azure on a non-URL: first five parts, lower case.
        $this->assertTrue(\K9o\Crypto::keyRefMatches('A/b/c/d/e/f', ['a/b/c/d/e/g'], \K9o\Crypto::PROVIDER_AZURE));
        $this->assertTrue(\K9o\Crypto::keyRefMatches('a/b/cryptoKeys/k/cryptoKeyVersions/1', ['a/b/cryptoKeys/k'], \K9o\Crypto::PROVIDER_GCP));
        $this->assertTrue(\K9o\Crypto::keyRefMatches('http://h/keys/k/v', ['http://H/keys/K'], 'azure'));
        try {
            \K9o\Crypto::keyRefMatches('a', ['a'], 'oracle');
            $this->fail('expected KError');
        } catch (KError $e) {
            $this->assertSame('K9O_INVALID_FIELD_VALUE', $e->code);
        }
    }

    public function testExpectedKeyRefsAreAbsentWhenNotSet(): void
    {
        $core = new FakeCore();
        $c = $this->client([self::mode('BYOK'), self::flow('client')]);
        $c->crypto->useClientCore($core);
        $c->crypto->encrypt('k', ['a']);
        $c->crypto->decrypt('k', ['b2xk']);
        $this->assertSame([[], []], $core->options);
    }

    public function testClientOptionKeepsACopyOfExpectedKeyRefs(): void
    {
        $c = K9oClient::create(['project_slug' => 'portal', 'expected_key_refs' => ['alias/orders']]);
        $this->assertInstanceOf(K9oClient::class, $c);
        $this->assertSame(['alias/orders'], \K9o\Crypto::checkExpectedKeyRefs(['alias/orders']));
    }

    /** @return array<string, array{mixed}> */
    public static function badKeyRefs(): array
    {
        return [
            'empty list' => [[]],
            'not a list' => [['a' => 'alias/orders']],
            'a string' => ['alias/orders'],
            'blank entry' => [['  ']],
            'empty entry' => [['']],
            'whitespace inside' => [['alias/or ders']],
            'wildcard' => [['arn:aws:kms:eu-west-1:111122223333:key/*']],
            'bare wildcard' => [['*']],
            'not a string' => [[42]],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badKeyRefs')]
    public function testInvalidExpectedKeyRefsAreRejectedWhenTheClientIsBuilt(mixed $refs): void
    {
        try {
            K9oClient::create(['project_slug' => 'portal', 'expected_key_refs' => $refs]);
            $this->fail('expected a KError');
        } catch (KError $e) {
            $this->assertSame('K9O_INVALID_FIELD_VALUE', $e->code);
            $this->assertSame(['field' => 'expectedKeyRefs'], $e->context);
            $this->assertStringStartsWith('expectedKeyRefs: ', $e->getMessage());
        }
    }

    public function testKeyRefMatchesRequiresTheProvider(): void
    {
        $this->expectException(\ArgumentCountError::class);
        /** @phpstan-ignore-next-line */
        \K9o\Crypto::keyRefMatches('transit/keys/orders:3', ['transit/keys/orders']);
    }

    public function testUrlLookingVaultReferenceComparesByTheVaultRuleOnly(): void
    {
        $ref = 'https://vault.example.com:8200/transit/keys/orders:3';
        $exp = ['https://vault.example.com:8200/transit/keys/orders'];
        $this->assertTrue(\K9o\Crypto::keyRefMatches($ref, $exp, \K9o\Crypto::PROVIDER_VAULT));
        $this->assertFalse(\K9o\Crypto::keyRefMatches('https://vault.example.com:8200/transit/keys/orders2:3', $exp, \K9o\Crypto::PROVIDER_VAULT));
        // The same pair under another rule gives a different answer.
        $this->assertFalse(\K9o\Crypto::keyRefMatches($ref, $exp, \K9o\Crypto::PROVIDER_AWS));
    }

    public function testKeyRefMatchesIgnoresTheKeyVersion(): void
    {
        $gcp = 'projects/p/locations/europe-west1/keyRings/r/cryptoKeys/k';
        $azure = 'https://vault.example.net/keys/orders';
        $this->assertTrue(\K9o\Crypto::keyRefMatches($gcp . '/cryptoKeyVersions/7', [$gcp], \K9o\Crypto::PROVIDER_GCP));
        $this->assertTrue(\K9o\Crypto::keyRefMatches($gcp, [$gcp . '/cryptoKeyVersions/3'], \K9o\Crypto::PROVIDER_GCP));
        $this->assertTrue(\K9o\Crypto::keyRefMatches($azure . '/0123456789abcdef0123456789ABCDEF', [$azure], \K9o\Crypto::PROVIDER_AZURE));
        $this->assertTrue(\K9o\Crypto::keyRefMatches($azure, [$azure . '/0123456789abcdef0123456789abcdef'], \K9o\Crypto::PROVIDER_AZURE));
        $this->assertTrue(\K9o\Crypto::keyRefMatches('alias/orders', ['alias/other', 'alias/orders'], \K9o\Crypto::PROVIDER_VAULT));
        $this->assertFalse(\K9o\Crypto::keyRefMatches($gcp . '/cryptoKeyVersions/7', [$gcp . '2'], \K9o\Crypto::PROVIDER_GCP));
        $this->assertFalse(\K9o\Crypto::keyRefMatches('https://vault.example.net/keys/other/0123456789abcdef0123456789abcdef', [$azure], \K9o\Crypto::PROVIDER_AZURE));
        $this->assertFalse(\K9o\Crypto::keyRefMatches('alias/orders', [], \K9o\Crypto::PROVIDER_VAULT));
        $this->assertFalse(\K9o\Crypto::keyRefMatches('alias/orders-x', ['alias/orders'], \K9o\Crypto::PROVIDER_VAULT));
    }

    public function testEpochRaceRechecksAndReroutes(): void
    {
        $core = new FakeCore();
        $c = $this->client([self::mode('PLATFORM_MANAGED', 'e1'), self::flow('client'), self::mode('BYOK', 'e2'), self::ok([['ciphertext' => 'x']])]);
        $c->crypto->useClientCore($core);
        $r = $c->crypto->encrypt('k', ['secret']);
        $this->assertSame(['GET /@portal/crypto/mode', 'POST /@portal/crypto/encrypt', 'GET /@portal/crypto/mode'], $this->paths());
        $this->assertSame('core-encrypt', $r->items[0]->ciphertext);
    }

    public function testEpochRaceReroutesToServerOnce(): void
    {
        $c = $this->client([self::mode('PLATFORM_MANAGED', 'e1'), self::flow('server'), self::mode('PLATFORM_MANAGED', 'e2'), self::ok([['ciphertext' => 'x']])]);
        $c->crypto->encrypt('k', ['a']);
        $this->assertCount(4, $this->calls);
        $this->assertSame('e2', $this->sentBody(3)['custodyEpoch']);
    }

    public function testSecondConflictIsRaised(): void
    {
        $c = $this->client([self::mode(), self::flow('client'), self::mode('PLATFORM_MANAGED', 'e3'), self::flow('client')]);
        try {
            $c->crypto->encrypt('k', ['a']);
            $this->fail('expected KError');
        } catch (KError $e) {
            $this->assertSame('K9O_ZK_STORE_FLOW_REQUIRED', $e->code);
            $this->assertSame(409, $e->status);
        }
        $this->assertCount(4, $this->calls);
    }

    public function testUnknownOrMissingModeAndFailedCheckFailClosed(): void
    {
        $bad = [self::mode('SOMETHING_NEW'), ['status' => 200, 'body' => '{"data":{},"meta":{}}'], ['status' => 404, 'body' => '{"code":"K9O_NOT_FOUND","message":"no route"}'], ['status' => 503, 'body' => '{"code":"K9O_KEY_SERVICE_UNAVAILABLE","message":"down"}']];
        foreach ($bad as $n => $resp) {
            $c = $this->client([$resp, self::ok([['ciphertext' => 'x']])]);
            try {
                $c->crypto->encrypt('k', ['secret']);
                $this->fail("expected KError for case $n");
            } catch (KError $e) {
                $this->assertNotSame('', $e->code);
            }
            foreach ($this->paths() as $p) {
                $this->assertSame('GET /@portal/crypto/mode', $p, "case $n: nothing but the mode check is sent");
            }
        }
    }

    public function testDecryptReroutesOnClientConflictOnly(): void
    {
        $core = new FakeCore();
        $c = $this->client([self::flow('client', 'HYOK'), self::ok([['plaintext' => 'x']])]);
        $c->crypto->useClientCore($core);
        $r = $c->crypto->decrypt('k', [['ciphertext' => 'Y3Qx', 'context' => 'c']]);
        $this->assertSame(['POST /@portal/crypto/decrypt'], $this->paths());
        $this->assertSame([['decrypt', 'k', [['ciphertext' => 'Y3Qx', 'context' => 'c']]]], $core->calls);
        $this->assertSame('core-plain', $r->items[0]->plaintext);

        $core = new FakeCore();
        $c = $this->client([self::ok([['plaintext' => base64_encode('server')]])]);
        $c->crypto->useClientCore($core);
        $this->assertSame('server', $c->crypto->decrypt('k', ['Y3Qx'])->items[0]->plaintext);
        $this->assertSame([], $core->calls);
    }

    public function testDecryptWithoutCoreRaisesUnavailableAndOtherConflictsPassThrough(): void
    {
        $c = $this->client([self::flow('client', 'BYOK')]);
        try {
            $c->crypto->decrypt('k', ['Y3Qx']);
            $this->fail('expected KError');
        } catch (KError $e) {
            $this->assertSame('K9O_ZK_CLIENT_CORE_UNAVAILABLE', $e->code);
            $this->assertSame(501, $e->status);
            $this->assertSame(['custodyMode' => 'BYOK', 'requirement' => 'kibo-client-core'], $e->context);
        }
        foreach ([self::flow('server'), ['status' => 409, 'body' => '{"code":"K9O_SEALED_UNDER_RETIRED_KEY","message":"r","context":{"route":"client"}}'], ['status' => 400, 'body' => '{"code":"K9O_ENVELOPE_INTEGRITY_FAILURE","message":"x"}']] as $n => $resp) {
            $core = new FakeCore();
            $c = $this->client([$resp]);
            $c->crypto->useClientCore($core);
            try {
                $c->crypto->decrypt('k', ['Y3Qx']);
                $this->fail("expected KError for case $n");
            } catch (KError $e) {
                $this->assertNotSame('K9O_ZK_CLIENT_CORE_UNAVAILABLE', $e->code);
            }
            $this->assertSame([], $core->calls);
            $this->assertCount(1, $this->calls);
        }
    }

    public function testRewrapReroutesOnClientConflictOnly(): void
    {
        $core = new FakeCore();
        $c = $this->client([self::flow('client'), self::ok([['ciphertext' => 'x']])]);
        $c->crypto->useClientCore($core);
        $r = $c->crypto->rewrap('k', [['ciphertext' => 'b2xk']]);
        $this->assertSame(['POST /@portal/crypto/rewrap'], $this->paths());
        $this->assertSame([['rewrap', 'k', [['ciphertext' => 'b2xk', 'context' => null]]]], $core->calls);
        $this->assertSame('core-rewrap', $r->items[0]->ciphertext);

        $core = new FakeCore();
        $c = $this->client([self::ok([['ciphertext' => 'bmV3']])]);
        $c->crypto->useClientCore($core);
        $this->assertSame('bmV3', $c->crypto->rewrap('k', ['b2xk'])->items[0]->ciphertext);
        $this->assertSame([], $core->calls);

        $c = $this->client([['status' => 409, 'body' => '{"code":"K9O_SEALED_UNDER_RETIRED_KEY","message":"r","context":{}}']]);
        $c->crypto->useClientCore($core);
        $this->expectException(KError::class);
        $c->crypto->rewrap('k', ['b2xk']);
    }

    private const CRYPT = ['name' => 'payments', 'status' => 'active', 'createdAt' => '2026-11-02T10:00:00Z', 'retiredAt' => null];

    private static function wire(mixed $data, int $status = 200): array
    {
        return ['status' => $status, 'body' => json_encode(['data' => $data, 'meta' => new \stdClass()])];
    }

    public function testCryptsListReturnsTheCrypts(): void
    {
        $retired = ['name' => 'old', 'status' => 'retired', 'createdAt' => '2026-10-01T00:00:00Z', 'retiredAt' => '2026-11-01T00:00:00Z'];
        $r = $this->client([self::wire(['crypts' => [self::CRYPT, $retired]])])->crypto->crypts->list();
        $this->assertSame(['GET /@portal/crypto/crypts'], $this->paths());
        $this->assertCount(2, $r);
        $this->assertSame('payments', $r[0]->name);
        $this->assertNull($r[0]->retiredAt);
        $this->assertSame('retired', $r[1]->status);
        $this->assertSame('2026-11-01T00:00:00Z', $r[1]->retiredAt);
    }

    public function testCryptsListEmpty(): void
    {
        $this->assertSame([], $this->client([self::wire(['crypts' => []])])->crypto->crypts->list());
    }

    public function testCryptsCreateSendsOnlyTheName(): void
    {
        $c = $this->client([self::wire(self::CRYPT, 201)])->crypto->crypts->create('payments');
        $this->assertSame(['POST /@portal/crypto/crypts'], $this->paths());
        $this->assertSame(['name' => 'payments'], $this->sentBody());
        $this->assertSame('active', $c->status);
        $this->assertSame('2026-11-02T10:00:00Z', $c->createdAt);
    }

    public function testCryptsRetireSendsNoBodyToTheRightUrl(): void
    {
        $c = $this->client([self::wire(['status' => 'retired', 'retiredAt' => '2026-11-03T00:00:00Z'] + self::CRYPT)])->crypto->crypts->retire('payments');
        $this->assertSame(['POST /@portal/crypto/crypts/payments/retire'], $this->paths());
        $this->assertTrue($this->calls[0]['body'] === null || $this->calls[0]['body'] === '');
        $this->assertSame('retired', $c->status);
        $this->assertSame('2026-11-03T00:00:00Z', $c->retiredAt);
    }

    public function testCryptsRefuseABadNameBeforeSending(): void
    {
        $c = $this->client([self::wire(self::CRYPT)]);
        foreach (['', 'Bad', 'a b', 'actions', str_repeat('a', 65), 'a/b', "a\n"] as $name) {
            foreach (['create', 'retire'] as $op) {
                try {
                    $c->crypto->crypts->$op($name);
                    $this->fail("expected K9O_INVALID_FIELD_VALUE for $op " . json_encode($name));
                } catch (KError $e) {
                    $this->assertSame('K9O_INVALID_FIELD_VALUE', $e->code);
                    $this->assertSame('name', $e->context['field'] ?? null);
                }
            }
        }
        $this->assertSame([], $this->calls);
    }

    public function testCryptsGatewayRefusalsPassThrough(): void
    {
        foreach ([[409, 'K9O_CRYPT_ALREADY_EXISTS'], [409, 'K9O_CRYPT_LIMIT_EXCEEDED'], [409, 'K9O_CRYPT_RETIRED'], [404, 'K9O_CRYPT_NOT_FOUND'], [403, 'K9O_RBAC_DENY'], [403, 'K9O_IAM_POLICY_DENIED'], [403, 'K9O_ACCESS_DENIED']] as [$status, $code]) {
            $c = $this->client([['status' => $status, 'body' => json_encode(['code' => $code, 'message' => 'no', 'context' => new \stdClass()])]]);
            try {
                $c->crypto->crypts->retire('payments');
                $this->fail("expected $code");
            } catch (KError $e) {
                $this->assertSame($code, $e->code);
                $this->assertSame($status, $e->status);
            }
        }
    }

    public function testCryptsMalformedAnswersFailClosed(): void
    {
        $bad = [
            'name' => ['name' => ''] + self::CRYPT, 'status' => ['status' => 'gone'] + self::CRYPT,
            'createdAt' => ['createdAt' => ''] + self::CRYPT, 'retiredAt' => ['retiredAt' => 5] + self::CRYPT,
        ];
        foreach ($bad as $label => $data) {
            foreach (['create', 'retire'] as $op) {
                try {
                    $this->client([self::wire($data)])->crypto->crypts->$op('payments');
                    $this->fail("expected a malformed answer for $label");
                } catch (KError $e) {
                    $this->assertSame('K9O_INTERNAL_ERROR', $e->code);
                    $this->assertStringStartsWith("crypto.crypts.$op: the gateway answered ", $e->getMessage());
                }
            }
            try {
                $this->client([self::wire(['crypts' => [$data]])])->crypto->crypts->list();
                $this->fail("expected a malformed list for $label");
            } catch (KError $e) {
                $this->assertSame('K9O_INTERNAL_ERROR', $e->code);
            }
        }
        foreach ([null, [], ['crypts' => 'x']] as $d) {
            try {
                $this->client([self::wire($d)])->crypto->crypts->list();
                $this->fail('expected a malformed list');
            } catch (KError $e) {
                $this->assertSame('crypto.crypts.list: the gateway answered without crypts', $e->getMessage());
            }
        }
    }

    private const TOKEN = ['token' => 'eyJhbGciOiJSUzI1NiJ9.secret-payload.sig', 'expiresAt' => '2026-11-02T10:15:00Z', 'issuer' => 'https://acme.api-de01.k9o.io', 'subject' => 'svc_1', 'audience' => 'crypto:payments', 'kid' => 'kid-1'];

    private static function token(array $data = self::TOKEN): array
    {
        return ['status' => 200, 'body' => json_encode(['data' => $data, 'meta' => new \stdClass()])];
    }

    public function testFederatedTokenPostsCryptAndOpAndReturnsTheTypedResult(): void
    {
        $t = $this->client([self::token()])->crypto->federatedToken('payments', 'decrypt');
        $this->assertSame(['POST /@portal/crypto/federated-token'], $this->paths());
        $this->assertSame(['crypt' => 'payments', 'op' => 'decrypt'], $this->sentBody());
        $this->assertSame(self::TOKEN['token'], $t->token);
        $this->assertSame('2026-11-02T10:15:00Z', $t->expiresAt);
        $this->assertSame('https://acme.api-de01.k9o.io', $t->issuer);
        $this->assertSame('svc_1', $t->subject);
        $this->assertSame('crypto:payments', $t->audience);
        $this->assertSame('kid-1', $t->kid);
        foreach (['encrypt', 'rewrap'] as $op) {
            $this->client([self::token()])->crypto->federatedToken('k', $op);
            $this->assertSame($op, $this->sentBody()['op']);
        }
    }

    public function testFederatedTokenDecodesProviderAndProjectIdWhenPresentAndNullWhenAbsent(): void
    {
        $t = $this->client([self::token(self::TOKEN + ['provider' => 'aws', 'projectId' => 'proj_1'])])->crypto->federatedToken('payments', 'encrypt');
        $this->assertSame('aws', $t->provider);
        $this->assertSame('proj_1', $t->projectId);
        $t = $this->client([self::token()])->crypto->federatedToken('payments', 'encrypt');
        $this->assertNull($t->provider);
        $this->assertNull($t->projectId);
        try {
            $this->client([self::token(self::TOKEN + ['provider' => 7])])->crypto->federatedToken('payments', 'encrypt');
            $this->fail('expected a malformed response');
        } catch (KError $e) {
            $this->assertSame('K9O_INTERNAL_ERROR', $e->code);
        }
    }

    public function testFederatedTokenRefusesABadCryptOrOpBeforeSending(): void
    {
        $c = $this->client([self::token()]);
        foreach ([['Bad Name', 'encrypt'], ['', 'encrypt'], [str_repeat('a', 65), 'encrypt'], ['payments', 'sign'], ['payments', 'ENCRYPT'], ['payments', '']] as [$k, $op]) {
            try {
                $c->crypto->federatedToken($k, $op);
                $this->fail("expected K9O_INVALID_FIELD_VALUE for $k / $op");
            } catch (KError $e) {
                $this->assertSame('K9O_INVALID_FIELD_VALUE', $e->code);
            }
        }
        $this->assertSame([], $this->calls);
    }

    public function testFederatedTokenPassesErrorsThroughAndNeverRetries(): void
    {
        foreach ([[409, 'K9O_CUSTODY_SERVER_ROUTE'], [503, 'K9O_KEY_SERVICE_UNAVAILABLE'], [429, 'K9O_RATE_LIMITED']] as [$status, $code]) {
            $c = $this->client([['status' => $status, 'body' => json_encode(['code' => $code, 'message' => 'no', 'context' => new \stdClass()])], self::token()]);
            try {
                $c->crypto->federatedToken('payments', 'encrypt');
                $this->fail("expected $code");
            } catch (KError $e) {
                $this->assertSame($code, $e->code);
                $this->assertSame($status, $e->status);
            }
            $this->assertCount(1, $this->calls);
        }
    }

    public function testFederatedTokenWithAMissingFieldIsAMalformedResponse(): void
    {
        foreach (array_keys(self::TOKEN) as $field) {
            $data = self::TOKEN;
            unset($data[$field]);
            try {
                $this->client([self::token($data)])->crypto->federatedToken('payments', 'encrypt');
                $this->fail("expected a malformed response without $field");
            } catch (KError $e) {
                $this->assertSame('K9O_INTERNAL_ERROR', $e->code);
                $this->assertStringNotContainsString('secret-payload', $e->getMessage());
            }
        }
    }

    public function testFederatedTokenIsNotInDebugOutput(): void
    {
        $t = $this->client([self::token()])->crypto->federatedToken('payments', 'encrypt');
        ob_start();
        var_dump($t);
        print_r($t);
        $out = (string) ob_get_clean();
        $this->assertStringNotContainsString('secret-payload', $out);
        $this->assertStringContainsString('kid-1', $out);
    }
}

/** A recording client core. */
class FakeCore implements \K9o\CryptoClientCore, \K9o\EnforcesExpectedKeyRefs
{
    public function enforcesExpectedKeyRefs(): bool
    {
        return true;
    }

    /** @var list<array{string, string, array}> */
    public array $calls = [];
    /** @var list<array> the options each call received */
    public array $options = [];

    public function encrypt(string $crypt, array $items, array $options = []): \K9o\CryptoBatch
    {
        return $this->answer('encrypt', $crypt, $items, $options, new \K9o\CryptoItem('core-encrypt', null, null, null));
    }

    public function decrypt(string $crypt, array $items, array $options = []): \K9o\CryptoBatch
    {
        return $this->answer('decrypt', $crypt, $items, $options, new \K9o\CryptoItem(null, 'core-plain', null, null));
    }

    public function rewrap(string $crypt, array $items, array $options = []): \K9o\CryptoBatch
    {
        return $this->answer('rewrap', $crypt, $items, $options, new \K9o\CryptoItem('core-rewrap', null, null, null));
    }

    private function answer(string $op, string $crypt, array $items, array $options, \K9o\CryptoItem $item): \K9o\CryptoBatch
    {
        $this->calls[] = [$op, $crypt, $items];
        $this->options[] = $options;
        return new \K9o\CryptoBatch(array_fill(0, count($items), $item), new \K9o\Meta());
    }
}

/** A recording client core that does not declare that it enforces expectedKeyRefs. */
final class UndeclaredCore extends FakeCore
{
    public function enforcesExpectedKeyRefs(): bool
    {
        return false;
    }
}

/** A client core that implements only the core interface. */
final class PlainCore implements \K9o\CryptoClientCore
{
    public int $count = 0;

    public function encrypt(string $crypt, array $items, array $options = []): \K9o\CryptoBatch
    {
        $this->count++;
        return new \K9o\CryptoBatch([], new \K9o\Meta());
    }

    public function decrypt(string $crypt, array $items, array $options = []): \K9o\CryptoBatch
    {
        return $this->encrypt($crypt, $items, $options);
    }

    public function rewrap(string $crypt, array $items, array $options = []): \K9o\CryptoBatch
    {
        return $this->encrypt($crypt, $items, $options);
    }
}
