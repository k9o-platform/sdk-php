<?php

declare(strict_types=1);

namespace K9o;

/**
 * Server-side encryption — $client->crypto: encrypt, decrypt and re-seal data at the API under the project's key.
 * The caller never names a key; the gateway uses the project's key.
 *
 *   mode(?crypt)                GET  /@<slug>/crypto/mode[?crypt=]
 *   encrypt($crypt, $items)   POST /@<slug>/crypto/encrypt
 *   decrypt($crypt, $items)   POST /@<slug>/crypto/decrypt
 *   rewrap($crypt, $items)    POST /@<slug>/crypto/rewrap
 *   federatedToken($crypt, $op)  POST /@<slug>/crypto/federated-token
 *   crypts->list()              GET  /@<slug>/crypto/crypts
 *   crypts->create($name)       POST /@<slug>/crypto/crypts
 *   crypts->retire($name)       POST /@<slug>/crypto/crypts/<name>/retire
 *
 * How it routes: `encrypt` checks the project's custody mode on every call (never cached) and sends plaintext to the
 * platform only when the platform holds the key. When the key is in your own KMS or HSM (BYOK or HYOK) it uses the
 * client core registered with `useClientCore`, or throws K9O_ZK_CLIENT_CORE_UNAVAILABLE without sending anything.
 * An unknown mode, or a failed check, throws and sends nothing. `decrypt` and `rewrap` try the platform first and move
 * to the client core when it answers 409 K9O_ZK_STORE_FLOW_REQUIRED with route "client". No client core ships in this
 * package yet: it serves platform-managed projects only until one is registered.
 *
 * `$crypt` is a registered name of 1 to 64 characters of `a-z`, `0-9` and `-`, and not `actions`. `$items` is a list of 1 to 100 items. An item is a string
 * (the plaintext bytes for `encrypt`; the ciphertext exactly as `encrypt` returned it for `decrypt` and `rewrap`) or an
 * array with `plaintext` or `ciphertext` and an optional `context`. A `context` is a UTF-8 string of at most 256 bytes
 * that must be the same on decrypt as on encrypt, as must the crypt. The SDK encodes plaintext to base64 and decodes it
 * back; the ciphertext is one opaque base64 value that the SDK never reads.
 *
 * `expectedKeyRefs` (a client option) is handed to the client core on every call so the core can refuse any other
 * cloud key; see `keyRefMatches`. It applies to BYOK and HYOK only. The core must declare that it does the refusing
 * (implement `EnforcesExpectedKeyRefs`); with the option set and no declaration the call throws
 * K9O_CRYPTO_KEY_PIN_UNENFORCED before the core is called.
 *
 * Limits, checked before anything is sent: 64 KiB of plaintext per item and 1 MiB per call (K9O_PAYLOAD_TOO_LARGE).
 * Every call is one request; a failure is thrown, nothing is retried automatically, a 5xx included.
 */
final class Crypto
{
    public const MAX_ITEMS = 100;
    public const MAX_ITEM_BYTES = 65536;
    public const MAX_CALL_BYTES = 1048576;
    public const MAX_CONTEXT_BYTES = 256;
    /** Thrown (HTTP 501) when a call needs the client route and no client core is registered. */
    public const CODE_CLIENT_CORE_UNAVAILABLE = 'K9O_ZK_CLIENT_CORE_UNAVAILABLE';
    /** The gateway's answer when a call must take the client route. */
    public const CODE_STORE_FLOW_REQUIRED = 'K9O_ZK_STORE_FLOW_REQUIRED';
    /** Thrown when the custody check answers a mode this SDK does not know; nothing is sent. */
    public const CODE_CUSTODY_MODE_UNKNOWN = 'K9O_CRYPTO_CUSTODY_UNKNOWN';

    /** Thrown (no HTTP status) when `expected_key_refs` is set and the registered client core does not declare that it enforces it; nothing is sent. */
    public const CODE_KEY_PIN_UNENFORCED = 'K9O_CRYPTO_KEY_PIN_UNENFORCED';
    /** The gateway's answer (404) on encrypt when the crypt name is not registered. */
    public const CODE_CRYPT_NOT_FOUND = 'K9O_CRYPT_NOT_FOUND';
    /** The gateway's answer (409) on encrypt when the crypt name is retired. Decrypt and rewrap are not refused for it. */
    public const CODE_CRYPT_RETIRED = 'K9O_CRYPT_RETIRED';
    /** Provider names for `keyRefMatches`. */
    public const PROVIDER_AWS = 'aws';
    public const PROVIDER_GCP = 'gcp';
    public const PROVIDER_AZURE = 'azure';
    public const PROVIDER_VAULT = 'vault';

    private ?CryptoClientCore $core = null;

    /** The crypt registry: `list`, `create` and `retire`. */
    public readonly CryptoCrypts $crypts;

    public function __construct(private readonly HttpClientConfig $config)
    {
        $this->crypts = new CryptoCrypts($config);
    }

    /** Register the client core that serves BYOK and HYOK projects (pass null to remove it). */
    public function useClientCore(?CryptoClientCore $core): void
    {
        $this->core = $core;
    }

    /**
     * Check the `expectedKeyRefs` client option and return it as a list copy (null when not set). It must be a
     * non-empty list of non-blank strings without whitespace, and none may contain `*`, since a wildcard pins nothing.
     *
     * @return list<string>|null
     * @throws KError K9O_INVALID_FIELD_VALUE
     */
    public static function checkExpectedKeyRefs(mixed $refs): ?array
    {
        if ($refs === null) {
            return null;
        }
        $bad = static fn (string $m): KError => DatasetChecks::invalid('expectedKeyRefs: ' . $m, ['field' => 'expectedKeyRefs']);
        if (!is_array($refs) || !array_is_list($refs) || count($refs) === 0) {
            throw $bad('pass a non-empty list of key identifiers, or leave it out');
        }
        foreach ($refs as $r) {
            if (!is_string($r) || trim($r) === '' || preg_match('/\s/', $r) === 1) {
                throw $bad('each entry must be a key identifier without spaces');
            }
            if (str_contains($r, '*')) {
                throw $bad('an entry cannot contain "*"; name the exact key');
            }
        }
        return array_values($refs);
    }

    /**
     * Whether `$keyRef` is one of `$expected`, ignoring the key version, by the rule the Kibo client core applies:
     * AWS compares the whole reference; GCP drops `/cryptoKeyVersions/<n>` and what follows; Azure compares the first
     * five `/`-separated parts (`https://<host>/keys/<key>`) in lower case, so a version and the case of the host and
     * key name are ignored; Vault compares `<path>/<key>` without a `:<version>` suffix. `$provider` is required (one
     * of the `PROVIDER_*` constants: 'aws', 'gcp', 'azure', 'vault'); nothing is inferred from the reference, because
     * a Vault reference can look like a URL. Any other value throws `K9O_INVALID_FIELD_VALUE`. For authors of a
     * client core; the SDK does not call it.
     *
     * @param list<string> $expected
     */
    public static function keyRefMatches(string $keyRef, array $expected, string $provider): bool
    {
        $k = self::keyIdentity($keyRef, $provider);
        foreach ($expected as $e) {
            if (self::keyIdentity($e, $provider) === $k) {
                return true;
            }
        }
        return false;
    }

    private static function keyIdentity(string $ref, string $p): string
    {
        switch ($p) {
            case self::PROVIDER_AWS:
                return $ref;
            case self::PROVIDER_GCP:
                return explode('/cryptoKeyVersions/', $ref, 2)[0];
            case self::PROVIDER_AZURE:
                return strtolower(implode('/', array_slice(explode('/', $ref), 0, 5)));
            case self::PROVIDER_VAULT:
                $cut = strrpos($ref, '/');
                $path = $cut === false ? '' : substr($ref, 0, $cut);
                $key = $cut === false ? $ref : substr($ref, $cut + 1);
                $colon = strpos($key, ':');
                return $path . '/' . ($colon === false ? $key : substr($key, 0, $colon));
            default:
                throw DatasetChecks::invalid('provider: use aws, gcp, azure or vault', ['field' => 'provider']);
        }
    }

    /**
     * The project's custody mode, epoch and route. The epoch is opaque and changes with every custody transition.
     * Any caller with a `crypto` grant may read it. With `$crypt` the gateway authorizes the caller on that crypt (a token or
     * workload policy scoped to named crypts is refused without one); the crypt is checked first and nothing is sent if invalid.
     */
    public function mode(?string $crypt = null): CryptoMode
    {
        $slug = Vault::require_project_slug($this->config, 'crypto');
        if ($crypt !== null && preg_match('/^(?!actions$)[a-z0-9-]{1,64}$/D', $crypt) !== 1) {
            throw DatasetChecks::invalid('crypt must be 1 to 64 characters of a-z, 0-9 and -, and not "actions"', ['field' => 'crypt']);
        }
        $d = HttpTransport::request($this->config, 'GET', UrlGrammar::project_path($slug, 'crypto/mode'), null, $crypt === null ? [] : ['crypt' => $crypt])->data;
        $m = is_array($d) ? ($d['custodyMode'] ?? null) : null;
        $e = is_array($d) ? ($d['epoch'] ?? null) : null;
        if (!is_string($m) || $m === '' || !(is_string($e) || is_int($e)) || (string) $e === '') {
            throw new KError('K9O_INTERNAL_ERROR', 'Malformed crypto/mode response: expected custodyMode and epoch');
        }
        $route = is_array($d) ? ($d['route'] ?? null) : null;
        return new CryptoMode($m, (string) $e, $route === 'client' || $route === 'server' ? $route : null);
    }

    /**
     * Ask for a short-lived federated token (RS256, valid for at most 15 minutes) for one crypt and one operation:
     * `$op` is `encrypt`, `decrypt` or `rewrap`. Both are checked before anything is sent (K9O_INVALID_FIELD_VALUE).
     * The call is one request and is never retried. The token is a credential: keep it out of logs and error reports;
     * `var_dump` and `print_r` of the result leave it out. A refusal is thrown as KError: 400
     * K9O_INVALID_FIELD_VALUE, 401, 403, 409 K9O_CUSTODY_SERVER_ROUTE (context['route'] is 'server' or 'client-idp'), 429 K9O_RATE_LIMITED, 503
     * K9O_KEY_SERVICE_UNAVAILABLE.
     */
    public function federatedToken(string $crypt, string $op): CryptoFederatedToken
    {
        $slug = Vault::require_project_slug($this->config, 'crypto');
        if (preg_match('/^(?!actions$)[a-z0-9-]{1,64}$/D', $crypt) !== 1) {
            throw DatasetChecks::invalid('crypt must be 1 to 64 characters of a-z, 0-9 and -, and not "actions"', ['field' => 'crypt']);
        }
        if (!in_array($op, ['encrypt', 'decrypt', 'rewrap'], true)) {
            throw DatasetChecks::invalid('op must be encrypt, decrypt or rewrap', ['field' => 'op']);
        }
        $d = HttpTransport::request($this->config, 'POST', UrlGrammar::project_path($slug, 'crypto/federated-token'), ['crypt' => $crypt, 'op' => $op])->data;
        $v = [];
        foreach (['token', 'expiresAt', 'issuer', 'subject', 'audience', 'kid'] as $f) {
            $x = is_array($d) ? ($d[$f] ?? null) : null;
            if (!is_string($x) || $x === '') {
                throw new KError('K9O_INTERNAL_ERROR', 'Malformed crypto/federated-token response: expected token, expiresAt, issuer, subject, audience and kid');
            }
            $v[$f] = $x;
        }
        $named = [];
        foreach (['provider', 'projectId'] as $f) {
            $x = is_array($d) ? ($d[$f] ?? null) : null;
            if ($x !== null && (!is_string($x) || $x === '')) {
                throw new KError('K9O_INTERNAL_ERROR', "Malformed crypto/federated-token response: $f is not a non-empty string");
            }
            $named[$f] = $x;
        }
        return new CryptoFederatedToken($v['token'], $v['expiresAt'], $v['issuer'], $v['subject'], $v['audience'], $v['kid'], $named['provider'], $named['projectId']);
    }

    /**
     * Encrypt each item. Returns one result per item, in order, each with `ciphertext` (a base64 string to store) or a
     * `code` and `message` when that item failed. The gateway can answer 404 `K9O_CRYPT_NOT_FOUND` (name not
     * registered) or 409 `K9O_CRYPT_RETIRED` (name retired); both are thrown as `KError` unchanged. Decrypt and rewrap
     * are not refused for either.
     *
     * @param list<string|array{plaintext: string, context?: ?string}> $items
     */
    public function encrypt(string $crypt, array $items): CryptoBatch
    {
        return $this->call('encrypt', $crypt, $items, 'plaintext');
    }

    /**
     * Decrypt each item. Returns one result per item, in order, each with `plaintext` (the bytes) or a `code` and
     * `message`. 400 `K9O_ENVELOPE_INTEGRITY_FAILURE` is the one answer for every ciphertext that cannot be opened
     * (wrong crypt or context, damaged, another project's, unknown key); the SDK cannot tell you which. 409
     * `K9O_SEALED_UNDER_RETIRED_KEY` means the ciphertext is under a retired key version; while
     * `$e->context['resealableUntil']` is set, `rewrap` fixes it.
     *
     * @param list<string|array{ciphertext: string, context?: ?string}> $items
     */
    public function decrypt(string $crypt, array $items): CryptoBatch
    {
        return $this->call('decrypt', $crypt, $items, 'ciphertext');
    }

    /**
     * Open each item and seal it again under the project's current key version, in one call; the plaintext never
     * leaves the platform. The crypt and context must be those the data was encrypted with and stay the same.
     *
     * @param list<string|array{ciphertext: string, context?: ?string}> $items
     */
    public function rewrap(string $crypt, array $items): CryptoBatch
    {
        return $this->call('rewrap', $crypt, $items, 'ciphertext');
    }

    /** @param list<mixed> $items */
    private function call(string $op, string $crypt, array $items, string $field): CryptoBatch
    {
        $slug = Vault::require_project_slug($this->config, 'crypto');
        if (preg_match('/^(?!actions$)[a-z0-9-]{1,64}$/D', $crypt) !== 1) {
            throw DatasetChecks::invalid('crypt must be 1 to 64 characters of a-z, 0-9 and -, and not "actions"', ['field' => 'crypt']);
        }
        if (!array_is_list($items) || count($items) < 1 || count($items) > self::MAX_ITEMS) {
            throw DatasetChecks::invalid('items must be a list of 1 to 100 items', ['field' => 'items', 'count' => count($items)]);
        }
        $wire = [];
        $total = 0;
        foreach ($items as $i => $item) {
            $value = $item;
            $context = null;
            if (is_array($item)) {
                foreach (array_keys($item) as $k) {
                    if ($k !== $field && $k !== 'context') {
                        throw DatasetChecks::invalid(sprintf('items[%d]: unknown field "%s"; allowed: %s, context', $i, (string) $k, $field), ['field' => 'items', 'index' => $i]);
                    }
                }
                $value = $item[$field] ?? null;
                $context = $item['context'] ?? null;
            }
            if (!is_string($value)) {
                throw DatasetChecks::invalid(sprintf('items[%d]: %s must be a string', $i, $field), ['field' => 'items', 'index' => $i]);
            }
            $entry = [];
            if ($field === 'plaintext') {
                $len = strlen($value);
                if ($len > self::MAX_ITEM_BYTES) {
                    throw new KError('K9O_PAYLOAD_TOO_LARGE', sprintf('items[%d]: plaintext is %d bytes; the limit is %d bytes per item', $i, $len, self::MAX_ITEM_BYTES), ['field' => 'items', 'index' => $i, 'limit' => self::MAX_ITEM_BYTES]);
                }
                $total += $len;
                if ($total > self::MAX_CALL_BYTES) {
                    throw new KError('K9O_PAYLOAD_TOO_LARGE', sprintf('plaintext in one call may not exceed %d bytes', self::MAX_CALL_BYTES), ['field' => 'items', 'limit' => self::MAX_CALL_BYTES]);
                }
                $entry['plaintext'] = base64_encode($value);
            } else {
                if ($value === '' || preg_match('/^[A-Za-z0-9+\/_-]+={0,2}$/D', $value) !== 1) {
                    throw DatasetChecks::invalid(sprintf('items[%d]: ciphertext must be the base64 string encrypt returned', $i), ['field' => 'items', 'index' => $i]);
                }
                $entry['ciphertext'] = $value;
            }
            if ($context !== null) {
                if (!is_string($context) || $context === '' || strlen($context) > self::MAX_CONTEXT_BYTES || !mb_check_encoding($context, 'UTF-8')) {
                    throw DatasetChecks::invalid(sprintf('items[%d]: context must be a UTF-8 string of 1 to 256 bytes', $i), ['field' => 'items', 'index' => $i]);
                }
                $entry['context'] = $context;
            }
            $wire[] = $entry;
        }
        if ($op === 'encrypt') {
            for ($attempt = 0; $attempt < 2; $attempt++) {
                [$mode, $route] = $this->checkMode($slug, $crypt);
                if ($route === 'client') {
                    return $this->viaCore('encrypt', $crypt, $this->coreItems($wire, $field), $mode->custodyMode);
                }
                try {
                    return $this->post($slug, $op, $crypt, $wire, $mode->epoch);
                } catch (KError $e) {
                    if ($attempt === 0 && $e->status === 409 && $e->code === self::CODE_STORE_FLOW_REQUIRED) {
                        continue;
                    }
                    throw $e;
                }
            }
        }
        try {
            return $this->post($slug, $op, $crypt, $wire, null);
        } catch (KError $e) {
            if ($e->status === 409 && $e->code === self::CODE_STORE_FLOW_REQUIRED && ($e->context['route'] ?? null) === 'client') {
                $m = $e->context['custodyMode'] ?? null;
                return $this->viaCore($op, $crypt, $this->coreItems($wire, $field), is_string($m) ? $m : null);
            }
            throw $e;
        }
    }

    /**
     * The fresh check before every encrypt (never cached). Reads the raw `route` here; `mode()` exposes only a known one.
     * On BYOK or HYOK only an explicit route "server" sends plaintext to the server; a missing route means client.
     * A route that is not exactly "server" or "client" is refused for every custody mode.
     *
     * @return array{0: CryptoMode, 1: string}
     */
    private function checkMode(string $slug, string $crypt): array
    {
        // ?crypt= makes the gateway authorize the caller on this exact crypt (a crypt-scoped token or policy can encrypt)
        $d = HttpTransport::request($this->config, 'GET', UrlGrammar::project_path($slug, 'crypto/mode'), null, ['crypt' => $crypt])->data;
        $m = is_array($d) ? ($d['custodyMode'] ?? null) : null;
        if (!is_string($m) || $m === '') {
            throw new KError(self::CODE_CUSTODY_MODE_UNKNOWN, 'The custody mode answer has no custodyMode; nothing was sent', []);
        }
        $context = ['custodyMode' => $m];
        $hasRoute = array_key_exists('route', $d);
        $raw = $hasRoute ? $d['route'] : null;
        if ($hasRoute && $raw !== 'server' && $raw !== 'client') {
            if (is_string($raw)) {
                $context['route'] = $raw;
            }
            throw new KError(self::CODE_CUSTODY_MODE_UNKNOWN, 'The custody mode answer has an unknown route; nothing was sent', $context);
        }
        $e = $d['epoch'] ?? null;
        $epoch = (is_string($e) || is_int($e)) ? (string) $e : '';
        if (in_array($m, ['PLATFORM_MANAGED', 'CONFIDENTIAL_WORKLOAD', 'SKR'], true)) {
            $route = 'server';
        } elseif ($m === 'BYOK' || $m === 'HYOK') {
            $route = $raw === 'server' ? 'server' : 'client';
        } else {
            throw new KError(self::CODE_CUSTODY_MODE_UNKNOWN, sprintf('Unknown custody mode "%s"; nothing was sent', $m), $context);
        }
        if ($route === 'server' && $epoch === '') {
            throw new KError(self::CODE_CUSTODY_MODE_UNKNOWN, sprintf('The custody mode answer for %s names the server route but has no epoch; nothing was sent', $m), $context);
        }
        return [new CryptoMode($m, $epoch), $route];
    }

    /**
     * @param list<array<string, string>> $wire
     * @return list<array<string, ?string>>
     */
    private function coreItems(array $wire, string $field): array
    {
        $out = [];
        foreach ($wire as $w) {
            $out[] = [$field => $field === 'plaintext' ? (string) base64_decode($w['plaintext'], true) : $w['ciphertext'], 'context' => $w['context'] ?? null];
        }
        return $out;
    }

    /** @param list<array<string, ?string>> $items */
    private function viaCore(string $op, string $crypt, array $items, ?string $custodyMode): CryptoBatch
    {
        if ($this->core === null) {
            throw new KError(
                self::CODE_CLIENT_CORE_UNAVAILABLE,
                "This project's key is held in your own KMS or HSM; install and register the Kibo client core for this language, or call kibo.encrypt/decrypt directly",
                ['custodyMode' => $custodyMode, 'requirement' => 'kibo-client-core'],
                null,
                501
            );
        }
        if ($this->config->expected_key_refs !== null && !($this->core instanceof EnforcesExpectedKeyRefs && $this->core->enforcesExpectedKeyRefs())) {
            throw new KError(
                self::CODE_KEY_PIN_UNENFORCED,
                'expectedKeyRefs is set but the client core does not declare that it enforces it; nothing was sent',
                ['custodyMode' => $custodyMode, 'requirement' => 'client-core-enforces-expected-key-refs'],
                'Use a client core that enforces the pin (implement EnforcesExpectedKeyRefs), or leave expected_key_refs out.'
            );
        }
        /** @var list<array{plaintext: string, context: ?string}> $items */
        $options = $this->config->expected_key_refs === null ? [] : ['expectedKeyRefs' => $this->config->expected_key_refs];
        $batch = $this->core->$op($crypt, $items, $options);
        if (count($batch->items) !== count($items)) {
            throw new KError('K9O_INTERNAL_ERROR', sprintf('The client core returned %d results for %d items', count($batch->items), count($items)));
        }
        return $batch;
    }

    /** @param list<array<string, string>> $wire */
    private function post(string $slug, string $op, string $crypt, array $wire, ?string $epoch): CryptoBatch
    {
        $body = ['crypt' => $crypt, 'items' => $wire];
        if ($epoch !== null) {
            $body['custodyEpoch'] = $epoch;
        }
        $envelope = HttpTransport::request($this->config, 'POST', UrlGrammar::project_path($slug, 'crypto/' . $op), $body);
        $d = $envelope->data;
        $raw = is_array($d) && is_array($d['items'] ?? null) && array_is_list($d['items']) ? $d['items'] : null;
        if ($raw === null || count($raw) !== count($wire)) {
            throw new KError('K9O_INTERNAL_ERROR', sprintf('Malformed crypto/%s response: expected %d items', $op, count($wire)));
        }
        $out = [];
        foreach ($raw as $r) {
            if (!is_array($r)) {
                throw new KError('K9O_INTERNAL_ERROR', sprintf('Malformed crypto/%s response: an item is not an object', $op));
            }
            $plain = null;
            if (is_string($r['plaintext'] ?? null)) {
                $plain = base64_decode($r['plaintext'], true);
                if ($plain === false) {
                    throw new KError('K9O_INTERNAL_ERROR', sprintf('Malformed crypto/%s response: plaintext is not base64', $op));
                }
            }
            $extra = $r;
            unset($extra['plaintext'], $extra['ciphertext'], $extra['code'], $extra['message']);
            $out[] = new CryptoItem(
                is_string($r['ciphertext'] ?? null) ? $r['ciphertext'] : null,
                $plain,
                is_string($r['code'] ?? null) ? $r['code'] : null,
                is_string($r['message'] ?? null) ? $r['message'] : null,
                $extra
            );
        }
        return new CryptoBatch($out, $envelope->meta);
    }
}

/** One registered crypt: `name`, `status` (`active` or `retired`), `createdAt` and `retiredAt` (ISO 8601 strings; `retiredAt` is `null` while active). */
final class CryptoCrypt
{
    public function __construct(
        public readonly string $name,
        public readonly string $status,
        public readonly string $createdAt,
        public readonly ?string $retiredAt
    ) {}
}

/**
 * The crypt registry — `$client->crypto->crypts`. `create` and `retire` need `crypto:manage_crypts` (project admins by
 * default); a personal access token is refused on `retire` (K9O_RBAC_DENY). A name is 1 to 64 characters of `a-z`,
 * `0-9` and `-`, and not `actions`; a bad one is refused (K9O_INVALID_FIELD_VALUE) before anything is sent. A retired or
 * unregistered name only makes `encrypt` refuse it: `decrypt` and `rewrap` never read the registry, so data stays
 * readable. A crypt name is a label in the ciphertext's AAD; this does not enforce, isolate or destroy anything.
 * Gateway refusals are thrown as KError unchanged: 409 K9O_CRYPT_ALREADY_EXISTS, 409 K9O_CRYPT_LIMIT_EXCEEDED (256 per
 * project, retired ones counted), 409 K9O_CRYPT_RETIRED, 404 K9O_CRYPT_NOT_FOUND, 403 K9O_ACCESS_DENIED,
 * K9O_IAM_POLICY_DENIED or K9O_RBAC_DENY. An answer the SDK cannot read throws K9O_INTERNAL_ERROR.
 */
final class CryptoCrypts
{
    public function __construct(private readonly HttpClientConfig $config) {}

    /** The crypts you hold: every one with a `*` grant on crypts, none for a member with no grant. @return list<CryptoCrypt> */
    public function list(): array
    {
        $slug = Vault::require_project_slug($this->config, 'crypto');
        $d = HttpTransport::request($this->config, 'GET', UrlGrammar::project_path($slug, 'crypto/crypts'))->data;
        $raw = is_array($d) ? ($d['crypts'] ?? null) : null;
        if (!is_array($raw) || !array_is_list($raw)) {
            throw new KError('K9O_INTERNAL_ERROR', 'crypto.crypts.list: the gateway answered without crypts');
        }
        return array_map(fn ($c) => self::crypt($c, 'list'), $raw);
    }

    /** Register a crypt so `encrypt` accepts it. A retired name cannot be used again. */
    public function create(string $name): CryptoCrypt
    {
        $slug = Vault::require_project_slug($this->config, 'crypto');
        self::checkName($name, 'create');
        return self::crypt(HttpTransport::request($this->config, 'POST', UrlGrammar::project_path($slug, 'crypto/crypts'), ['name' => $name])->data, 'create');
    }

    /** Retire a crypt: `encrypt` then refuses the name. Sends no body. */
    public function retire(string $name): CryptoCrypt
    {
        $slug = Vault::require_project_slug($this->config, 'crypto');
        self::checkName($name, 'retire');
        return self::crypt(HttpTransport::request($this->config, 'POST', UrlGrammar::project_path($slug, 'crypto/crypts/' . $name . '/retire'))->data, 'retire');
    }

    private static function checkName(string $name, string $op): void
    {
        if (preg_match('/^(?!actions$)[a-z0-9-]{1,64}$/D', $name) !== 1) {
            throw DatasetChecks::invalid('crypto.crypts.' . $op . ': name must be 1 to 64 characters of a-z, 0-9 and "-", and not "actions"', ['field' => 'name']);
        }
    }

    private static function crypt(mixed $o, string $op): CryptoCrypt
    {
        $bad = fn (string $why) => new KError('K9O_INTERNAL_ERROR', 'crypto.crypts.' . $op . ': the gateway answered ' . $why);
        if (!is_array($o)) {
            throw $bad('without a crypt');
        }
        if (!is_string($o['name'] ?? null) || $o['name'] === '') {
            throw $bad('without a name');
        }
        if (!in_array($o['status'] ?? null, ['active', 'retired'], true)) {
            throw $bad('with an unknown status');
        }
        if (!is_string($o['createdAt'] ?? null) || $o['createdAt'] === '') {
            throw $bad('without createdAt');
        }
        $r = $o['retiredAt'] ?? null;
        if ($r !== null && !is_string($r)) {
            throw $bad('with a retiredAt that is neither a date nor null');
        }
        return new CryptoCrypt($o['name'], $o['status'], $o['createdAt'], $r);
    }
}

/** The project's custody mode (`PLATFORM_MANAGED`, `CONFIDENTIAL_WORKLOAD`, `SKR`, `BYOK` or `HYOK`) and its opaque epoch.
 * `route` is `"client"` or `"server"` when the gateway named one, otherwise `null` (an older gateway, or a value this SDK does not
 * know): follow it, do not infer the route from `custodyMode`.
 */
final class CryptoMode
{
    public function __construct(public readonly string $custodyMode, public readonly string $epoch, public readonly ?string $route = null) {}
}

/**
 * A short-lived federated token (RS256 JWT, at most 15 minutes) with its `expiresAt` (date-time string), `issuer`,
 * `subject`, `audience` and signing `kid`, and, when the gateway sends them, the `provider` and `projectId` it names
 * (`null` otherwise; a client core only checks them against its own configuration). `token` is a credential: `var_dump` and `print_r` show it as redacted.
 */
final class CryptoFederatedToken
{
    public function __construct(
        public readonly string $token,
        public readonly string $expiresAt,
        public readonly string $issuer,
        public readonly string $subject,
        public readonly string $audience,
        public readonly string $kid,
        public readonly ?string $provider = null,
        public readonly ?string $projectId = null,
    ) {}

    /** @return array<string,?string> */
    public function __debugInfo(): array
    {
        return ['token' => '[redacted]', 'expiresAt' => $this->expiresAt, 'issuer' => $this->issuer, 'subject' => $this->subject, 'audience' => $this->audience, 'kid' => $this->kid, 'provider' => $this->provider, 'projectId' => $this->projectId];
    }
}

/**
 * The result of one crypto call: `items`, one `CryptoItem` per request item, in order. The item shape follows the
 * gateway.
 */
final class CryptoBatch
{
    /** @param list<CryptoItem> $items */
    public function __construct(public readonly array $items, public readonly Meta $meta) {}
}

/**
 * One item's result: `ciphertext` (encrypt, rewrap; base64) or `plaintext` (decrypt; the raw bytes), or a `code` and
 * `message` when the item failed. Fields the SDK does not know are kept in `extra`.
 */
final class CryptoItem
{
    /** @param array<string, mixed> $extra */
    public function __construct(
        public readonly ?string $ciphertext,
        public readonly ?string $plaintext,
        public readonly ?string $code,
        public readonly ?string $message,
        public readonly array $extra = []
    ) {}

    public function ok(): bool
    {
        return $this->code === null;
    }
}
