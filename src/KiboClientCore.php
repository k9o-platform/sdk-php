<?php

declare(strict_types=1);

namespace K9o;

/**
 * The client core for `$client->crypto` on a BYOK or HYOK project: opens and seals data on this machine, against your own
 * KMS or HSM, so the platform never sees plaintext or the key. There is no cryptography here: sealing, opening, the key
 * pin and the token exchange all run in the audited Rust core (`kibo-kms-rest-ffi`), reached through an `AppCore`. This
 * class only sequences them:
 *
 *   federated token (platform) -> `acquireKmsCredential` (your cloud) -> `appCryptoSeal` / `appCryptoOpen` (your KMS)
 *
 * Everything that picks a key, a provider, a role, a region or an endpoint comes from the configuration you pass here.
 * Nothing comes from the platform's answer: the token response's `provider` and `projectId` are checked against your
 * configuration, and a mismatch is refused, never followed.
 *
 * Register it with `$client->crypto->useClientCore($core)`.
 */
final class KiboClientCore implements CryptoClientCore, EnforcesExpectedKeyRefs
{
    /** Raised when the exchange with your cloud runs past its deadline. */
    public const CODE_EXCHANGE_TIMEOUT = 'KIBO_EXCHANGE_TIMEOUT';
    /** Raised when the bound core is missing a function (older than zk-bundle-v2.16.3). */
    public const CODE_CORE_ERROR = 'KIBO_WASM_ERROR';
    /** Raised when the core returns something that is not the shape it promises. */
    public const CODE_CORE_DECODE_ERROR = 'KIBO_WASM_DECODE_ERROR';

    private const PROVIDER_WIRE = [
        'aws' => 'aws-kms',
        'gcp' => 'gcp-kms',
        'azure' => 'azure-kv',
        'vault' => 'hashicorp-vault',
    ];

    /** The configuration keys of each cloud's federation spec, and the core's own name for each. */
    private const FEDERATION_FIELDS = [
        'aws' => ['provider' => 'provider', 'roleArn' => 'role_arn', 'sessionName' => 'session_name', 'region' => 'region', 'keyArn' => 'key_arn', 'durationSecs' => 'duration_secs'],
        'gcp' => ['provider' => 'provider', 'audience' => 'audience'],
        'azure' => ['provider' => 'provider', 'tenantId' => 'tenant_id', 'clientId' => 'client_id', 'scope' => 'scope'],
        'vault' => ['provider' => 'provider', 'vaultAddr' => 'vault_addr', 'jwtAuthMount' => 'jwt_auth_mount', 'role' => 'role'],
    ];

    /** Refresh a credential this long before it expires. */
    private const SKEW_SECS = 60;

    /** @var list<string> */
    private readonly array $pin;
    /** @var \Closure(): int */
    private readonly \Closure $now;
    /** @var array<string, KiboCredential> */
    private array $creds = [];
    private bool $capsChecked = false;
    /** @var array<string, mixed> The federation spec as the core reads it. */
    private readonly array $coreSpec;

    /**
     * @param string $provider Your cloud: `aws`, `gcp`, `azure` or `vault`. Must equal `$federation['provider']`.
     * @param string $posture `byok` or `hyok`.
     * @param array{version: int, externalRef: string} $keyRef The exact key this application uses.
     * @param array<string, mixed> $federation How to exchange the platform's identity token for a credential on your
     *   cloud (the `FfiFederationSpec`): `['provider' => 'aws', 'roleArn', 'sessionName', 'region', 'keyArn',
     *   'durationSecs']`, `['provider' => 'gcp', 'audience']`, `['provider' => 'azure', 'tenantId', 'clientId',
     *   'scope']` or `['provider' => 'vault', 'vaultAddr', 'jwtAuthMount', 'role']`. `jwtAuthMount` is the JWT auth
     *   mount: the name Vault serves the JWT login under, `jwt` for `auth/jwt` (not the transit mount, which comes from
     *   the key reference).
     * @param list<string>|null $expectedKeyRefs The keys this application allows. Required and non-empty: a core with no
     *   pin opens whatever key a stored container names, so this client never calls without one.
     * @param callable(string, string): CryptoFederatedToken $federatedToken `fn ($crypt, $op) => $client->crypto->federatedToken($crypt, $op)`.
     * @param AppCore $core The bound core.
     * @param string|null $projectId The project id (`proj_...`), bound into what is sealed. Leave out only if you want the
     *   token response's value; a value given here is never overridden.
     * @param array{awsRegion?: string, vaultAddress?: string, vaultRedirectAllowOrigins?: list<string>} $providerConfig Region for
     *   AWS, address for Vault.
     * @param int $exchangeDeadlineMs How long the exchange may take, in milliseconds. Passed to the core as
     *   `timeoutMs`; a core-reported timeout, or a call that returns after the deadline, is `KIBO_EXCHANGE_TIMEOUT`.
     * @param (callable(): int)|null $now The host clock, Unix seconds. Default `time()`.
     * @throws KError K9O_INVALID_FIELD_VALUE
     * @throws KError K9O_INVALID_BASE_URL a Vault address that is plain http off loopback (the plain-http opt-in does not apply to it)
     */
    public function __construct(
        private readonly string $provider,
        private readonly string $posture,
        private readonly array $keyRef,
        private readonly array $federation,
        ?array $expectedKeyRefs,
        private readonly mixed $federatedToken,
        private readonly object $core,
        private readonly ?string $projectId = null,
        private readonly array $providerConfig = [],
        private readonly int $exchangeDeadlineMs = 30000,
        ?callable $now = null,
    ) {
        if (!isset(self::PROVIDER_WIRE[$provider])) {
            throw self::bad('provider must be "aws", "gcp", "azure" or "vault"', 'provider');
        }
        if (($federation['provider'] ?? null) !== $provider) {
            throw self::bad('provider and federation.provider must be the same cloud', 'provider');
        }
        $fields = self::FEDERATION_FIELDS[$provider];
        Options::check($federation, array_keys($fields), 'federation');
        Options::check($keyRef, ['version', 'externalRef'], 'keyRef');
        Options::check($providerConfig, ['awsRegion', 'vaultAddress', 'vaultRedirectAllowOrigins'], 'providerConfig');
        if ($provider === 'vault' && (!is_string($federation['jwtAuthMount'] ?? null) || $federation['jwtAuthMount'] === '')) {
            throw self::bad('federation.jwtAuthMount is required for vault: the JWT auth mount, "jwt" for auth/jwt', 'federation.jwtAuthMount');
        }
        $spec = [];
        foreach ($federation as $k => $v) {
            $spec[$fields[$k]] = $v;
        }
        $this->coreSpec = $spec;
        if ($posture !== 'byok' && $posture !== 'hyok') {
            throw self::bad('posture must be "byok" or "hyok"', 'posture');
        }
        if (!is_callable($federatedToken)) {
            throw self::bad('federatedToken must be callable', 'federatedToken');
        }
        if ($exchangeDeadlineMs < 1) {
            throw self::bad('exchangeDeadlineMs must be a positive number of milliseconds', 'exchangeDeadlineMs');
        }
        if (!is_int($keyRef['version'] ?? null) || !is_string($keyRef['externalRef'] ?? null)) {
            throw self::bad('keyRef needs an integer version and a string externalRef', 'keyRef');
        }
        $pin = Crypto::checkExpectedKeyRefs($expectedKeyRefs);
        if ($pin === null) {
            throw self::bad('expectedKeyRefs is required: this client never seals or opens without a key pin', 'expectedKeyRefs');
        }
        if (!Crypto::keyRefMatches($keyRef['externalRef'], $pin, $provider)) {
            throw self::bad('keyRef is not in expectedKeyRefs', 'keyRef');
        }
        foreach ([$federation['vaultAddr'] ?? null, $providerConfig['vaultAddress'] ?? null] as $addr) {
            if (is_string($addr) && $addr !== '') {
                InsecureHttp::assertSecureBaseUrl($addr, null, null, null, true);
            }
        }
        $this->pin = $pin;
        $this->now = $now === null ? static fn (): int => time() : \Closure::fromCallable($now);
    }

    public function enforcesExpectedKeyRefs(): bool
    {
        return true;
    }

    /** @return array<string, mixed> Nothing secret: a dump of this object shows no token, credential or callable. */
    public function __debugInfo(): array
    {
        return ['provider' => $this->provider, 'posture' => $this->posture, 'projectId' => $this->projectId, 'credentials' => '[redacted]'];
    }

    public function encrypt(string $crypt, array $items, array $options = []): CryptoBatch
    {
        $pin = $this->effectivePin($options);
        if (!Crypto::keyRefMatches($this->keyRef['externalRef'], $pin, $this->provider)) {
            return $this->refused(count($items));
        }
        $core = $this->boundCore();
        [$cred, $projectId, $secrets] = $this->credential($core, $crypt, 'encrypt');
        $out = [];
        foreach ($items as $it) {
            try {
                $out[] = new CryptoItem($this->seal($core, $cred, $projectId, $crypt, $it['plaintext'], $it['context'] ?? null, $pin, $options), null, null, null);
            } catch (\Throwable $e) {
                $out[] = $this->failure($e, $secrets);
            }
        }
        return new CryptoBatch($out, self::meta());
    }

    public function decrypt(string $crypt, array $items, array $options = []): CryptoBatch
    {
        $pin = $this->effectivePin($options);
        if (!Crypto::keyRefMatches($this->keyRef['externalRef'], $pin, $this->provider)) {
            return $this->refused(count($items));
        }
        $core = $this->boundCore();
        [$cred, $projectId, $secrets] = $this->credential($core, $crypt, 'decrypt');
        $out = [];
        foreach ($items as $it) {
            try {
                $out[] = new CryptoItem(null, $this->open($core, $cred, $projectId, $crypt, $it['ciphertext'], $it['context'] ?? null, $pin, $options), null, null);
            } catch (\Throwable $e) {
                $out[] = $this->failure($e, $secrets);
            }
        }
        return new CryptoBatch($out, self::meta());
    }

    public function rewrap(string $crypt, array $items, array $options = []): CryptoBatch
    {
        $pin = $this->effectivePin($options);
        if (!Crypto::keyRefMatches($this->keyRef['externalRef'], $pin, $this->provider)) {
            return $this->refused(count($items));
        }
        $core = $this->boundCore();
        [$cred, $projectId, $secrets] = $this->credential($core, $crypt, 'rewrap');
        $out = [];
        foreach ($items as $it) {
            try {
                $plain = $this->open($core, $cred, $projectId, $crypt, $it['ciphertext'], $it['context'] ?? null, $pin, $options);
                $out[] = new CryptoItem($this->seal($core, $cred, $projectId, $crypt, $plain, $it['context'] ?? null, $pin, $options), null, null, null);
            } catch (\Throwable $e) {
                $out[] = $this->failure($e, $secrets);
            }
        }
        return new CryptoBatch($out, self::meta());
    }

    /** `Meta` lives in Envelope.php, which the autoloader reaches through `Envelope`. */
    private static function meta(): Meta
    {
        class_exists(Envelope::class);
        return new Meta();
    }

    private static function bad(string $message, string $field): KError
    {
        return DatasetChecks::invalid($message, ['field' => $field]);
    }

    /**
     * @param array<string, mixed> $options
     * @return list<string>
     */
    private function effectivePin(array $options): array
    {
        Options::check($options, ['expectedKeyRefs'], 'crypto option');
        $p = array_key_exists('expectedKeyRefs', $options) ? $options['expectedKeyRefs'] : $this->pin;
        if (!is_array($p) || count($p) === 0) {
            throw self::bad('expectedKeyRefs is empty: refusing to call without a key pin', 'expectedKeyRefs');
        }
        return array_values($p);
    }

    /**
     * The call's own pin does not contain the configured key: every item is refused before any token is fetched or any
     * credential is exchanged (the key version is ignored by the matcher).
     *
     * @param int<0, max> $count
     */
    private function refused(int $count): CryptoBatch
    {
        $out = [];
        for ($i = 0; $i < $count; $i++) {
            $out[] = new CryptoItem(null, null, 'K9O_CRYPTO_UNEXPECTED_KEY', "the configured key is not in this call's expectedKeyRefs; nothing was sent");
        }
        return new CryptoBatch($out, self::meta());
    }

    private function boundCore(): AppCore
    {
        foreach (['appCryptoSeal', 'appCryptoOpen', 'acquireKmsCredential', 'coreCapabilities'] as $fn) {
            if (!method_exists($this->core, $fn)) {
                throw new KError(
                    self::CODE_CORE_ERROR,
                    "the Kibo core does not export $fn; it is older than zk-bundle-v2.16.3",
                    ['missing' => $fn],
                    'Use a build of the Kibo core that ships zk-bundle-v2.16.3 or later.'
                );
            }
        }
        /** @var AppCore $core */
        $core = $this->core;
        if (!$this->capsChecked) {
            if (!in_array('expected_key_refs', $core->coreCapabilities(), true)) {
                throw new KError(
                    Crypto::CODE_KEY_PIN_UNENFORCED,
                    'the Kibo core does not declare that it enforces expected_key_refs; nothing was sent',
                    [],
                    'Use a build of the Kibo core that ships zk-bundle-v2.16.3 or later.'
                );
            }
            $this->capsChecked = true;
        }
        return $core;
    }

    /** @return array{KiboCredential, string, list<string>} The credential, the project id, and the secrets to keep out of messages. */
    private function credential(AppCore $core, string $crypt, string $op): array
    {
        $t = ($this->federatedToken)($crypt, $op);
        $secrets = [$t->token];
        if ($t->provider !== null && $t->provider !== $this->provider) {
            throw self::bad(sprintf('the platform named provider "%s"; this client is configured for "%s"', $t->provider, $this->provider), 'provider');
        }
        if ($t->projectId !== null && $this->projectId !== null && $t->projectId !== $this->projectId) {
            throw self::bad('the platform named a different project than the one configured', 'projectId');
        }
        $projectId = $this->projectId ?? $t->projectId;
        if ($projectId === null) {
            throw self::bad('projectId is not configured and the platform did not name one', 'projectId');
        }

        $cacheKey = $crypt . "\0" . $op . "\0" . $t->subject;
        $now = ($this->now)();
        $cached = $this->creds[$cacheKey] ?? null;
        // A token is fetched on every call (it is bound to the call's crypt and op); the credential from the exchange is
        // reused until it is close to expiring.
        if ($cached !== null && $cached->expiresAt - self::SKEW_SECS > $now) {
            return [$cached, $projectId, [...$secrets, $cached->secret]];
        }
        $start = hrtime(true);
        try {
            $out = $core->acquireKmsCredential(
                ['spec' => $this->coreSpec, 'identity_token' => $t->token, 'now_unix_secs' => $now],
                ['timeoutMs' => $this->exchangeDeadlineMs]
            );
        } catch (\Throwable $e) {
            throw $this->mapError($e, $secrets);
        }
        if ((hrtime(true) - $start) / 1e6 > $this->exchangeDeadlineMs) {
            throw $this->timeout();
        }
        if (!is_string($out['secret'] ?? null) || !is_int($out['expires_at_unix_secs'] ?? null)) {
            throw new KError(self::CODE_CORE_DECODE_ERROR, 'the core returned a credential without secret or expiry');
        }
        $cred = new KiboCredential($out['secret'], $out['expires_at_unix_secs']);
        $this->creds[$cacheKey] = $cred;
        return [$cred, $projectId, [...$secrets, $cred->secret]];
    }

    private function timeout(): KError
    {
        return new KError(
            self::CODE_EXCHANGE_TIMEOUT,
            sprintf('the token exchange with your cloud did not finish within %d ms', $this->exchangeDeadlineMs),
            ['deadlineMs' => $this->exchangeDeadlineMs],
            "Check that your cloud's token endpoint is reachable from this host."
        );
    }

    /** @param list<string> $secrets */
    private function mapError(\Throwable $e, array $secrets): KError
    {
        if ($e instanceof AppCoreTimeout) {
            return $this->timeout();
        }
        if ($e instanceof KError) {
            return $e;
        }
        $raw = $e->getMessage();
        foreach ($secrets as $s) {
            if ($s !== '') {
                $raw = str_replace($s, '[redacted]', $raw);
            }
        }
        $code = self::CODE_CORE_ERROR;
        $message = $raw;
        if (preg_match('/^([A-Z][A-Z0-9_]*):\s*(.*)$/s', $raw, $m) === 1) {
            [$code, $message] = [$m[1], $m[2]];
        }
        if ($code === self::CODE_EXCHANGE_TIMEOUT) {
            return $this->timeout();
        }
        return new KError($code, $message);
    }

    /** @param list<string> $secrets */
    private function failure(\Throwable $e, array $secrets): CryptoItem
    {
        $k = $this->mapError($e, $secrets);
        return new CryptoItem(null, null, $k->code, $k->getMessage());
    }

    /**
     * @param list<string> $pin
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function common(KiboCredential $cred, string $projectId, string $crypt, ?string $context, array $pin, array $options): array
    {
        return [
            'kms_credential' => ['secret' => $cred->secret, 'expires_at_unix_secs' => $cred->expiresAt],
            'provider_config' => [
                'aws_region' => $this->providerConfig['awsRegion'] ?? null,
                'vault_address' => $this->providerConfig['vaultAddress'] ?? null,
            ] + (isset($this->providerConfig['vaultRedirectAllowOrigins'])
                ? ['vault_redirect_allow_origins' => $this->providerConfig['vaultRedirectAllowOrigins']]
                : []),
            'project_id' => $projectId,
            'crypt' => $crypt,
            'context' => $context,
            'expected_key_refs' => $pin,
        ];
    }

    /**
     * @param list<string> $pin
     * @param array<string, mixed> $options
     * @return string base64 of the container
     */
    private function seal(AppCore $core, KiboCredential $cred, string $projectId, string $crypt, string $plaintext, ?string $context, array $pin, array $options): string
    {
        $out = $core->appCryptoSeal([
            'provider' => self::PROVIDER_WIRE[$this->provider],
            'posture' => $this->posture,
            'key_ref' => ['version' => $this->keyRef['version'], 'external_ref' => $this->keyRef['externalRef']],
            'plaintext' => $plaintext,
        ] + $this->common($cred, $projectId, $crypt, $context, $pin, $options));
        if (!is_string($out['container'] ?? null)) {
            throw new KError(self::CODE_CORE_DECODE_ERROR, 'the core returned a non-byte value where bytes were expected');
        }
        return base64_encode($out['container']);
    }

    /**
     * @param list<string> $pin
     * @param array<string, mixed> $options
     */
    private function open(AppCore $core, KiboCredential $cred, string $projectId, string $crypt, string $ciphertext, ?string $context, array $pin, array $options): string
    {
        $container = base64_decode($ciphertext, true);
        if ($container === false) {
            throw new KError('K9O_INVALID_FIELD_VALUE', 'ciphertext is not base64');
        }
        $out = $core->appCryptoOpen(['container' => $container] + $this->common($cred, $projectId, $crypt, $context, $pin, $options));
        if (!is_string($out['plaintext'] ?? null)) {
            throw new KError(self::CODE_CORE_DECODE_ERROR, 'the core returned a non-byte value where bytes were expected');
        }
        return $out['plaintext'];
    }
}

/** An exchanged KMS credential. Never printed: `var_dump`, `print_r` and string conversion show it as redacted. */
final class KiboCredential
{
    public function __construct(public readonly string $secret, public readonly int $expiresAt) {}

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['secret' => '[redacted]', 'expiresAt' => $this->expiresAt];
    }

    public function __toString(): string
    {
        return '[redacted]';
    }
}
