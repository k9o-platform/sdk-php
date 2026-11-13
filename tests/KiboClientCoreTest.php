<?php

declare(strict_types=1);

namespace K9o\Tests;

use K9o\AppCore;
use K9o\AppCoreTimeout;
use K9o\CryptoFederatedToken;
use K9o\EnforcesExpectedKeyRefs;
use K9o\KError;
use K9o\KiboClientCore;
use PHPUnit\Framework\TestCase;

/** A scripted AppCore: records calls in `$log` and lets a test override each function. */
final class FakeAppCore implements AppCore
{
    /** @var list<string> */
    public array $log;
    /** @var list<array<string, mixed>> */
    public array $exchangeOptions = [];
    /** @var list<array<string, mixed>> */
    public array $sealInputs = [];
    public ?\Closure $exchange = null;
    public ?\Closure $seal = null;
    /** @var list<string> */
    public array $caps = ['expected_key_refs'];

    /** @param list<string> $log */
    public function __construct(array &$log)
    {
        $this->log = &$log;
    }

    public function coreCapabilities(): array
    {
        return $this->caps;
    }

    public function acquireKmsCredential(array $input, array $options = []): array
    {
        $this->exchangeOptions[] = $options;
        if ($this->exchange !== null) {
            return ($this->exchange)($input, $options);
        }
        $this->log[] = 'exchange:' . $input['identity_token'];
        return ['secret' => 'cred-1', 'expires_at_unix_secs' => 10000];
    }

    public function appCryptoSeal(array $input): array
    {
        $this->sealInputs[] = $input;
        if ($this->seal !== null) {
            return ($this->seal)($input);
        }
        $this->log[] = "seal:{$input['crypt']}:{$input['project_id']}:" . implode(',', $input['expected_key_refs']);
        return ['container' => "\x01\x02\x03" . $input['plaintext']];
    }

    public function appCryptoOpen(array $input): array
    {
        $this->log[] = "open:{$input['crypt']}:" . implode(',', $input['expected_key_refs']);
        if ($input['container'][0] !== "\x01") {
            throw new \RuntimeException('K9O_CRYPTO_UNEXPECTED_KEY: no');
        }
        return ['plaintext' => substr($input['container'], 3)];
    }
}

final class KiboClientCoreTest extends TestCase
{
    private const KEY = 'arn:aws:kms:eu-central-1:111122223333:key/mine';

    /** @var list<string> */
    private array $log = [];
    private int $clock = 1000;

    protected function setUp(): void
    {
        $this->log = [];
        $this->clock = 1000;
    }

    private static function tok(string $token = 'jwt-secret', ?string $provider = 'aws', ?string $projectId = 'proj_1'): CryptoFederatedToken
    {
        return new CryptoFederatedToken($token, 'x', 'i', 'proj_1:crypt:c:op:encrypt', 'a', 'k', $provider, $projectId);
    }

    private function fake(): FakeAppCore
    {
        return new FakeAppCore($this->log);
    }

    /** @param array<string, mixed> $over */
    private function core(array $over = [], ?FakeAppCore $app = null): KiboClientCore
    {
        $args = $over + [
            'provider' => 'aws',
            'posture' => 'byok',
            'keyRef' => ['version' => 1, 'externalRef' => self::KEY],
            'federation' => ['provider' => 'aws', 'role_arn' => 'arn:aws:iam::1:role/r', 'session_name' => 's', 'region' => 'eu-central-1', 'key_arn' => self::KEY, 'duration_secs' => 900],
            'expectedKeyRefs' => [self::KEY],
            'federatedToken' => function (string $crypt, string $op): CryptoFederatedToken {
                $this->log[] = "token:$crypt:$op";
                return self::tok();
            },
            'core' => $app ?? $this->fake(),
            'projectId' => 'proj_1',
            'now' => fn (): int => $this->clock,
        ];
        return new KiboClientCore(...$args);
    }

    private function enc(KiboClientCore $c, string $p = 'hi'): \K9o\CryptoBatch
    {
        return $c->encrypt('c', [['plaintext' => $p, 'context' => null]]);
    }

    private function code(callable $f): string
    {
        try {
            $f();
        } catch (KError $e) {
            return $e->code;
        }
        $this->fail('expected a KError');
    }

    public function testEncryptTokenThenExchangeThenSealAndRoundTripsThroughDecrypt(): void
    {
        $core = $this->core();
        $enc = $this->enc($core);
        $this->assertSame(['token:c:encrypt', 'exchange:jwt-secret', 'seal:c:proj_1:' . self::KEY], $this->log);
        $ct = $enc->items[0]->ciphertext;
        $this->assertSame("\x01\x02\x03hi", base64_decode((string) $ct, true));
        $dec = $core->decrypt('c', [['ciphertext' => (string) $ct, 'context' => null]]);
        $this->assertSame('hi', $dec->items[0]->plaintext);
        $this->assertSame('token:c:decrypt', $this->log[3]);
    }

    public function testDeclaresItEnforcesThePin(): void
    {
        $core = $this->core();
        $this->assertInstanceOf(EnforcesExpectedKeyRefs::class, $core);
        $this->assertTrue($core->enforcesExpectedKeyRefs());
    }

    public function testRefusesToBeBuiltWithoutAPinWithAnEmptyPinOrWithAKeyOutsideThePin(): void
    {
        $this->assertSame('K9O_INVALID_FIELD_VALUE', $this->code(fn () => $this->core(['expectedKeyRefs' => null])));
        $this->assertSame('K9O_INVALID_FIELD_VALUE', $this->code(fn () => $this->core(['expectedKeyRefs' => []])));
        try {
            $this->core(['expectedKeyRefs' => ['arn:aws:kms:eu-central-1:111122223333:key/other']]);
            $this->fail('expected a refusal');
        } catch (KError $e) {
            $this->assertSame('K9O_INVALID_FIELD_VALUE', $e->code);
            $this->assertStringContainsString('keyRef', $e->getMessage());
        }
    }

    public function testAnEmptyPinFromTheRouterReachesNoNetworkAndNoKms(): void
    {
        $core = $this->core();
        try {
            $core->decrypt('c', [['ciphertext' => 'AQID', 'context' => null]], ['expectedKeyRefs' => []]);
            $this->fail('expected a refusal');
        } catch (KError $e) {
            $this->assertStringContainsString('key pin', $e->getMessage());
        }
        $this->assertSame([], $this->log);
    }

    public function testAPerCallPinReplacesTheConfiguredOneAndReachesTheCore(): void
    {
        $core = $this->core();
        $this->enc($core);
        $core->encrypt('c', [['plaintext' => 'x', 'context' => null]], ['expectedKeyRefs' => [self::KEY, 'arn:aws:kms:eu-central-1:111122223333:key/second']]);
        $this->assertSame('seal:c:proj_1:' . self::KEY . ',arn:aws:kms:eu-central-1:111122223333:key/second', end($this->log));
    }

    public function testACoreThatDoesNotListExpectedKeyRefsIsRefusedBeforeAnyTokenIsFetched(): void
    {
        $app = $this->fake();
        $app->caps = [];
        $core = $this->core([], $app);
        $this->assertSame('K9O_CRYPTO_KEY_PIN_UNENFORCED', $this->code(fn () => $this->enc($core)));
        $this->assertSame([], $this->log);
    }

    public function testAnOlderCoreWithoutTheNewFunctionsIsRefused(): void
    {
        $old = new class {
            /** @return list<string> */
            public function coreCapabilities(): array
            {
                return ['expected_key_refs'];
            }
        };
        $core = $this->core(['core' => $old]);
        $this->assertSame('KIBO_WASM_ERROR', $this->code(fn () => $this->enc($core)));
        $this->assertSame([], $this->log);
    }

    public function testVaultFederationNeedsTheJwtAuthMountAndPassesItToTheCoreUnderThatName(): void
    {
        $vaultKey = 'transit/keys/k';
        $fed = ['provider' => 'vault', 'vault_addr' => 'https://vault.example', 'role' => 'r'];
        $args = ['provider' => 'vault', 'keyRef' => ['version' => 1, 'externalRef' => $vaultKey], 'expectedKeyRefs' => [$vaultKey], 'federatedToken' => fn (string $c, string $o): CryptoFederatedToken => self::tok('jwt-secret', 'vault')];
        foreach ([[], ['mount' => 'jwt'], ['jwt_auth_mount' => '']] as $extra) {
            $this->assertSame('K9O_INVALID_FIELD_VALUE', $this->code(fn () => $this->core($args + ['federation' => $fed + $extra])));
        }
        $app = $this->fake();
        $app->exchange = function (array $in) {
            $this->log[] = 'spec:' . json_encode($in['spec']);
            return ['secret' => 'c', 'expires_at_unix_secs' => 10000];
        };
        $this->enc($this->core($args + ['federation' => $fed + ['jwt_auth_mount' => 'jwt']], $app));
        $this->assertContains('spec:{"provider":"vault","vault_addr":"https:\/\/vault.example","role":"r","jwt_auth_mount":"jwt"}', $this->log);
    }

    public function testAResponseNamingAnotherProviderOrProjectIsRefusedAndNothingIsExchanged(): void
    {
        foreach ([self::tok('jwt-secret', 'gcp'), self::tok('jwt-secret', 'aws', 'proj_other')] as $t) {
            $this->log = [];
            $core = $this->core(['federatedToken' => fn () => $t]);
            $this->assertSame('K9O_INVALID_FIELD_VALUE', $this->code(fn () => $this->enc($core)));
            $this->assertSame([], $this->log);
        }
    }

    public function testAResponseThatNamesNeitherIsAcceptedWhenConfigured(): void
    {
        $core = $this->core(['federatedToken' => fn () => self::tok('jwt-secret', null, null)]);
        $this->assertTrue($this->enc($core)->items[0]->ok());
    }

    public function testProjectIdComesFromTheResponseOnlyWhenNotConfigured(): void
    {
        $core = $this->core(['projectId' => null]);
        $this->enc($core);
        $this->assertSame('seal:c:proj_1:' . self::KEY, end($this->log));
        $none = $this->core(['projectId' => null, 'federatedToken' => fn () => self::tok('jwt-secret', 'aws', null)]);
        $this->assertSame('K9O_INVALID_FIELD_VALUE', $this->code(fn () => $this->enc($none)));
    }

    public function testTheExchangedCredentialIsReusedUntilNearExpiryThenExchangedAgain(): void
    {
        $core = $this->core();
        $this->enc($core);
        $this->enc($core);
        $exchanges = fn (): int => count(array_filter($this->log, fn (string $l): bool => str_starts_with($l, 'exchange')));
        $this->assertSame(1, $exchanges());
        $this->assertCount(2, array_filter($this->log, fn (string $l): bool => str_starts_with($l, 'token')));
        $this->clock = 9950; // inside the 60 s skew of 10000
        $this->enc($core);
        $this->assertSame(2, $exchanges());
    }

    public function testACredentialIsCachedPerCryptOpAndSubject(): void
    {
        $core = $this->core();
        $this->enc($core);
        $core->encrypt('other', [['plaintext' => 'x', 'context' => null]]);
        $core->decrypt('c', [['ciphertext' => base64_encode("\x01\x02\x03x"), 'context' => null]]);
        $this->assertCount(3, array_filter($this->log, fn (string $l): bool => str_starts_with($l, 'exchange')));
    }

    public function testTheDeadlineIsPassedToTheCoreAsATimeoutOption(): void
    {
        $app = $this->fake();
        $core = $this->core(['exchangeDeadlineMs' => 5000], $app);
        $this->enc($core);
        $this->assertSame([['timeout_ms' => 5000]], $app->exchangeOptions);
        $app2 = $this->fake();
        $this->enc($this->core([], $app2));
        $this->assertSame([['timeout_ms' => 30000]], $app2->exchangeOptions);
    }

    public function testACoreReportedTimeoutIsAnExchangeTimeout(): void
    {
        foreach ([fn () => throw new AppCoreTimeout('slow'), fn () => throw new \RuntimeException('KIBO_EXCHANGE_TIMEOUT: slow')] as $thrower) {
            $app = $this->fake();
            $app->exchange = $thrower;
            $core = $this->core(['exchangeDeadlineMs' => 20], $app);
            $this->assertSame('KIBO_EXCHANGE_TIMEOUT', $this->code(fn () => $this->enc($core)));
        }
    }

    public function testAnExchangeThatReturnsAfterTheDeadlineIsAnExchangeTimeoutAndIsNotCached(): void
    {
        $app = $this->fake();
        $app->exchange = function (): array {
            usleep(60000);
            return ['secret' => 'cred-1', 'expires_at_unix_secs' => 10000];
        };
        $core = $this->core(['exchangeDeadlineMs' => 20], $app);
        $this->assertSame('KIBO_EXCHANGE_TIMEOUT', $this->code(fn () => $this->enc($core)));
        $this->assertSame([], array_filter($this->log, fn (string $l): bool => str_starts_with($l, 'seal')));
        $this->assertCount(1, $app->exchangeOptions);
        $this->assertSame('KIBO_EXCHANGE_TIMEOUT', $this->code(fn () => $this->enc($core)));
        $this->assertCount(2, $app->exchangeOptions);
    }

    public function testAPerCallPinWithoutTheConfiguredKeyIsRefusedBeforeTokenExchangeSealOrOpen(): void
    {
        $core = $this->core();
        $other = ['expectedKeyRefs' => ['arn:aws:kms:eu-central-1:111122223333:key/other']];
        $enc = $core->encrypt('c', [['plaintext' => 'a', 'context' => null], ['plaintext' => 'b', 'context' => null]], $other);
        $this->assertCount(2, $enc->items);
        foreach ($enc->items as $i) {
            $this->assertSame('K9O_CRYPTO_UNEXPECTED_KEY', $i->code);
        }
        $this->assertSame('K9O_CRYPTO_UNEXPECTED_KEY', $core->decrypt('c', [['ciphertext' => 'AQID', 'context' => null]], $other)->items[0]->code);
        $this->assertSame('K9O_CRYPTO_UNEXPECTED_KEY', $core->rewrap('c', [['ciphertext' => 'AQID', 'context' => null]], $other)->items[0]->code);
        $this->assertSame([], $this->log);
        $ok = $core->encrypt('c', [['plaintext' => 'a', 'context' => null]], ['expectedKeyRefs' => [self::KEY]]);
        $this->assertTrue($ok->items[0]->ok());
        $this->assertSame(['token:c:encrypt', 'exchange:jwt-secret', 'seal:c:proj_1:' . self::KEY], $this->log);
    }

    public function testOneBadItemFailsOnItsOwnAndCarriesTheCoresCodeTheOthersSucceed(): void
    {
        $core = $this->core();
        $good = (string) $core->encrypt('c', [['plaintext' => "\x09", 'context' => null]])->items[0]->ciphertext;
        $r = $core->decrypt('c', [['ciphertext' => 'AAAA', 'context' => null], ['ciphertext' => $good, 'context' => null]]);
        $this->assertFalse($r->items[0]->ok());
        $this->assertSame('K9O_CRYPTO_UNEXPECTED_KEY', $r->items[0]->code);
        $this->assertSame('no', $r->items[0]->message);
        $this->assertTrue($r->items[1]->ok());
        $this->assertSame("\x09", $r->items[1]->plaintext);
    }

    public function testRewrapOpensAndSealsUnderTheConfiguredKeyWithTheRewrapToken(): void
    {
        $core = $this->core();
        $ct = (string) $this->enc($core, "\x07")->items[0]->ciphertext;
        $this->log = [];
        $r = $core->rewrap('c', [['ciphertext' => $ct, 'context' => null]]);
        $this->assertTrue($r->items[0]->ok());
        $this->assertSame('token:c:rewrap', $this->log[0]);
        $this->assertSame(['open', 'seal'], array_map(fn (string $l): string => explode(':', $l)[0], array_slice($this->log, -2)));
    }

    public function testNeitherTheTokenNorTheCredentialAppearsInAnItemFailureOrAnException(): void
    {
        $app = $this->fake();
        $app->seal = fn () => throw new \RuntimeException('UPSTREAM_KMS_ERROR: denied for jwt-secret with cred-1');
        $core = $this->core([], $app);
        $r = $this->enc($core);
        $this->assertSame('UPSTREAM_KMS_ERROR', $r->items[0]->code);
        $s = json_encode($r->items);
        $this->assertStringNotContainsString('jwt-secret', (string) $s);
        $this->assertStringNotContainsString('cred-1', (string) $s);

        $app2 = $this->fake();
        $app2->exchange = fn () => throw new \RuntimeException('UPSTREAM_KMS_ERROR: bad jwt-secret');
        try {
            $this->enc($this->core([], $app2));
            $this->fail('expected a throw');
        } catch (KError $e) {
            $this->assertSame('UPSTREAM_KMS_ERROR', $e->code);
            $this->assertStringNotContainsString('jwt-secret', $e->getMessage() . json_encode($e->context));
        }
    }

    public function testDebugOutputAndStringConversionLeaveOutSecrets(): void
    {
        $core = $this->core();
        $this->enc($core);
        ob_start();
        var_dump($core);
        print_r($core);
        var_dump((new \ReflectionProperty($core, 'creds'))->getValue($core));
        $out = (string) ob_get_clean();
        $this->assertStringNotContainsString('cred-1', $out);
        $this->assertStringNotContainsString('jwt-secret', $out);
        $cred = array_values((new \ReflectionProperty($core, 'creds'))->getValue($core))[0];
        $this->assertSame('[redacted]', (string) $cred);
    }

    public function testRequestFieldsComeFromConfigurationAndMirrorTheFfiTypes(): void
    {
        $app = $this->fake();
        $core = $this->core(['providerConfig' => ['aws_region' => 'eu-central-1']], $app);
        $this->enc($core);
        $in = $app->sealInputs[0];
        $this->assertSame('aws-kms', $in['provider']);
        $this->assertSame('byok', $in['posture']);
        $this->assertSame(['version' => 1, 'external_ref' => self::KEY], $in['key_ref']);
        $this->assertSame(['aws_region' => 'eu-central-1', 'vault_address' => null], $in['provider_config']);
        $this->assertSame(['secret' => 'cred-1', 'expires_at_unix_secs' => 10000], $in['kms_cred']);
    }
}
