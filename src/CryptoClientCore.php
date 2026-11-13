<?php

declare(strict_types=1);

namespace K9o;

/**
 * The client-side crypto core: the hook the PHP Kibo binding fills. When a project's key is held in your own KMS or HSM
 * (BYOK or HYOK) the platform never sees plaintext, so `$client->crypto` hands the work to the core you register with
 * `$client->crypto->useClientCore($core)`. With none registered, those calls throw
 * `K9O_ZK_CLIENT_CORE_UNAVAILABLE` and nothing is sent.
 *
 * Items arrive validated: each is `['plaintext' => bytes, 'context' => ?string]` for `encrypt`, or
 * `['ciphertext' => base64 string, 'context' => ?string]` for `decrypt` and `rewrap`. Each method returns one
 * `CryptoItem` per item, in order, in a `CryptoBatch`. The contract carries no custody epoch.
 *
 * Every method also gets `$options`. It holds `expectedKeyRefs` (a non-empty list of strings) only when you set that
 * client option, and is empty otherwise. When it is present the core must refuse a key whose reference is not in the
 * list (version ignored; `Crypto::keyRefMatches` does the comparison), before it uses any token or makes any network
 * call.
 *
 * A core that does this declares it by also implementing `EnforcesExpectedKeyRefs` (its method returns true). When
 * you set `expected_key_refs` and the core does not declare it, the call throws `K9O_CRYPTO_KEY_PIN_UNENFORCED`
 * before the core is called, because a pin the core ignores would look like a pin.
 */
interface CryptoClientCore
{
    /**
     * @param list<array{plaintext: string, context: ?string}> $items
     * @param array{expectedKeyRefs?: list<string>} $options
     */
    public function encrypt(string $crypt, array $items, array $options = []): CryptoBatch;

    /**
     * @param list<array{ciphertext: string, context: ?string}> $items
     * @param array{expectedKeyRefs?: list<string>} $options
     */
    public function decrypt(string $crypt, array $items, array $options = []): CryptoBatch;

    /**
     * @param list<array{ciphertext: string, context: ?string}> $items
     * @param array{expectedKeyRefs?: list<string>} $options
     */
    public function rewrap(string $crypt, array $items, array $options = []): CryptoBatch;
}
