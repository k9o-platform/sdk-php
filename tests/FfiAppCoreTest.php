<?php

declare(strict_types=1);

namespace K9o\Tests;

use K9o\CryptoFederatedToken;
use K9o\FfiAppCore;
use K9o\KError;
use K9o\KiboClientCore;
use PHPUnit\Framework\TestCase;

/**
 * Without the library these tests skip. To run them against the real core, set
 * KIBO_KMS_REST_FFI_LIBRARY to the path of libkibo_kms_rest_ffi (zk-bundle-v2.16.3 or later) and enable FFI.
 * They use placeholder credentials: the core reaches the provider and is refused there. The Vault and
 * Azure calls go to an unused local port or an unresolvable host; the AWS call is refused before any
 * network call; the GCP seal call reaches Google's endpoint with a placeholder token and is refused.
 */
final class FfiAppCoreTest extends TestCase
{
    private const AWS_KEY = 'arn:aws:kms:eu-central-1:111122223333:key/abc';
    private const VAULT_ADDR = 'http://127.0.0.1:9';

    private function core(): FfiAppCore
    {
        $path = getenv('KIBO_KMS_REST_FFI_LIBRARY');
        if (!is_string($path) || $path === '' || !class_exists(\FFI::class)) {
            $this->markTestSkipped('set KIBO_KMS_REST_FFI_LIBRARY and enable ext-ffi to run against the real core');
        }
        return new FfiAppCore($path);
    }

    public function testAMissingLibraryIsAClearError(): void
    {
        try {
            new FfiAppCore('/nonexistent/libkibo_kms_rest_ffi.so');
            $this->fail('expected a KError');
        } catch (KError $e) {
            $this->assertSame('KIBO_WASM_ERROR', $e->code);
        }
    }

    public function testTheRealCoreDeclaresTheKeyPin(): void
    {
        $this->assertContains('expected_key_refs', $this->core()->coreCapabilities());
    }

    /** @return array<string, array{string, array<string, mixed>}> */
    public static function specs(): array
    {
        return [
            'aws' => ['aws-sts', ['provider' => 'aws', 'role_arn' => 'arn:aws:iam::111122223333:role/x', 'session_name' => 's', 'region' => 'eu-central-1', 'key_arn' => self::AWS_KEY, 'duration_secs' => 900]],
            'vault' => ['vault-jwt', ['provider' => 'vault', 'vault_addr' => self::VAULT_ADDR, 'jwt_auth_mount' => 'jwt', 'role' => 'r']],
        ];
    }

    /** @param array<string, mixed> $spec */
    #[\PHPUnit\Framework\Attributes\DataProvider('specs')]
    public function testTheExchangeReachesTheProviderAndIsRefusedThere(string $where, array $spec): void
    {
        $core = $this->core();
        try {
            $core->acquireKmsCredential(['spec' => $spec, 'identity_token' => 'a.b.c', 'now_unix_secs' => time()], ['timeout_ms' => 5000]);
            $this->fail('a placeholder token must be refused');
        } catch (\RuntimeException $e) {
            $this->assertStringStartsWith('UPSTREAM_KMS_ERROR: ', $e->getMessage());
            $this->assertStringContainsString($where, $e->getMessage());
        }
    }

    /** @return array<string, array{string, string, string}> */
    public static function providers(): array
    {
        return [
            'aws' => ['aws-kms', self::AWS_KEY, 'aws'],
            'gcp' => ['gcp-kms', 'projects/p/locations/l/keyRings/r/cryptoKeys/k/cryptoKeyVersions/1', 'gcp'],
            'azure' => ['azure-kv', 'https://v.vault.azure.net/keys/k/1', 'azure'],
            'vault' => ['hashicorp-vault', 'transit/keys/k', 'vault'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('providers')]
    public function testSealReachesTheProviderAndIsRefusedThere(string $provider, string $key, string $where): void
    {
        $core = $this->core();
        try {
            $core->appCryptoSeal([
                'provider' => $provider, 'posture' => 'byok',
                'kms_cred' => ['secret' => 'placeholder', 'expires_at_unix_secs' => time() + 600],
                'key_ref' => ['version' => 1, 'external_ref' => $key],
                'provider_config' => ['aws_region' => 'eu-central-1', 'vault_address' => self::VAULT_ADDR],
                'project_id' => 'proj_1', 'crypt' => 'c', 'context' => null,
                'plaintext' => "hi\x00\xff", 'expected_key_refs' => [$key],
            ]);
            $this->fail('a placeholder credential must be refused');
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression('/^UPSTREAM_KMS_ERROR: upstream customer-KMS error \(' . $where . '/', $e->getMessage());
        }
    }

    public function testOpenOfNonsenseIsRefusedByTheCoreWithItsOwnCode(): void
    {
        $core = $this->core();
        try {
            $core->appCryptoOpen([
                'kms_cred' => ['secret' => 'p', 'expires_at_unix_secs' => time() + 600],
                'provider_config' => ['aws_region' => null, 'vault_address' => null],
                'project_id' => 'proj_1', 'crypt' => 'c', 'context' => null,
                'container' => "\x01bad", 'expected_key_refs' => [self::AWS_KEY],
            ]);
            $this->fail('expected a refusal');
        } catch (\RuntimeException $e) {
            $this->assertStringStartsWith('K9O_ENVELOPE_INTEGRITY_FAILURE: ', $e->getMessage());
        }
    }

    public function testAnInputThatIsNotTheDocumentedShapeIsADecodeErrorBeforeTheCoreIsCalled(): void
    {
        $core = $this->core();
        $this->expectException(KError::class);
        $core->appCryptoSeal(['provider' => 'nope']);
    }

    public function testKiboClientCoreOnTheRealCoreGivesTheSdkErrorFormat(): void
    {
        $key = 'transit/keys/k';
        $c = new KiboClientCore(
            provider: 'vault',
            posture: 'byok',
            keyRef: ['version' => 1, 'externalRef' => $key],
            federation: ['provider' => 'vault', 'vault_addr' => self::VAULT_ADDR, 'jwt_auth_mount' => 'jwt', 'role' => 'r'],
            expectedKeyRefs: [$key],
            federatedToken: fn (string $crypt, string $op) => new CryptoFederatedToken('a.b.c', 'x', 'i', 's', 'a', 'k', 'vault', 'proj_1'),
            core: $this->core(),
            projectId: 'proj_1',
        );
        try {
            $c->encrypt('c', [['plaintext' => 'hi', 'context' => null]]);
            $this->fail('a placeholder token must be refused');
        } catch (KError $e) {
            $this->assertSame('UPSTREAM_KMS_ERROR', $e->code);
            $this->assertStringContainsString('vault-jwt', $e->getMessage());
        }
    }
}
