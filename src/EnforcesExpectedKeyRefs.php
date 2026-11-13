<?php

declare(strict_types=1);

namespace K9o;

/**
 * Marker for a `CryptoClientCore` that refuses a key whose reference is not in `$options['expectedKeyRefs']`, before it
 * uses any token or makes any network call. Implement it on the core and return true only when that is so. With
 * `expected_key_refs` set on the client, a core without it is refused with `K9O_CRYPTO_KEY_PIN_UNENFORCED` before it is
 * called.
 */
interface EnforcesExpectedKeyRefs
{
    public function enforcesExpectedKeyRefs(): bool;
}
