<?php

declare(strict_types=1);

namespace K9o;

/**
 * The bound Kibo core, as `KiboClientCore` uses it: the four functions that `kibo-kms-rest-ffi` (zk-bundle-v2.16.3 or later)
 * exports for application-side sealing, opening and token exchange. `FfiAppCore` is the ready implementation over the native
 * library; you can write your own. The input and output arrays mirror the Rust core's types field for field, with the core's snake_case names (`KiboClientCore` converts its camelCase configuration to them), except that a
 * Vault federation spec names its JWT auth mount `jwt_auth_mount` (the core's own field is `mount`).
 *
 * Byte fields (`plaintext`, `container`) are PHP binary strings here; the adapter converts them to and from the
 * `Vec<u8>` the C ABI carries. An error is thrown as an exception whose message is `"<CODE>: <message>"` (for example
 * `UPSTREAM_KMS_ERROR: access denied`, which is your own KMS answering). A refusal that comes from the exchange running
 * past `timeoutMs` is thrown as `AppCoreTimeout`, or as `KIBO_EXCHANGE_TIMEOUT: ...`.
 *
 * `KiboClientCore` checks `coreCapabilities()` before it fetches any token and refuses a core that does not list
 * `expected_key_refs`.
 */
interface AppCore
{
    /**
     * `AppSealInput`: `provider` (`aws-kms`, `gcp-kms`, `azure-kv`, `hashicorp-vault`), `posture` (`byok`, `hyok`),
     * `kms_credential` (`secret`, `expires_at_unix_secs`), `key_ref` (`version`, `external_ref`), `provider_config`
     * (`aws_region`, `vault_address`; each string or null), `project_id`, `crypt`, `context`
     * (string or null), `plaintext` (binary string) and `expected_key_refs` (non-empty list).
     *
     * @param array<string, mixed> $input
     * @return array{container: string} `AppSealOutput`
     */
    public function appCryptoSeal(array $input): array;

    /**
     * `AppOpenInput`: `kms_credential`, `provider_config`, `project_id`, `crypt`, `context`, `container` (binary string) and
     * `expected_key_refs` (non-empty list).
     *
     * @param array<string, mixed> $input
     * @return array{plaintext: string} `AppOpenOutput`
     */
    public function appCryptoOpen(array $input): array;

    /**
     * `FfiFederationInput`: `spec` (the `FfiFederationSpec`: `provider` `aws`, `gcp`, `azure` or `vault` plus its
     * fields), `identity_token` and `now_unix_secs`.
     *
     * PHP FFI calls are synchronous, so the deadline cannot be enforced from outside the call. It is passed in
     * `$options['timeoutMs']` (int, milliseconds) and the core must stop the exchange by then and report it as
     * `AppCoreTimeout`. `KiboClientCore` also treats a call that returns after the deadline as timed out.
     *
     * @param array<string, mixed> $input
     * @param array{timeoutMs?: int} $options
     * @return array{secret: string, expires_at_unix_secs: int} `FfiCredential`
     */
    public function acquireKmsCredential(array $input, array $options = []): array;

    /** @return list<string> The features the core declares; `expected_key_refs` means it enforces the key pin. */
    public function coreCapabilities(): array;
}
