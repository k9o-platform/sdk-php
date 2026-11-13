<?php

declare(strict_types=1);

namespace K9o;

/**
 * The step-up challenge of a 401 `K9O_STEP_UP_REQUIRED` (`context.stepUp`): what the caller must prove, and how.
 * Give `scope_set_root` and `nonce` back unchanged with a proof made by one of `methods`.
 */
final class StepUpChallenge
{
    /** @param list<string> $methods the proof methods on offer: `webauthn`, `dpop` or `mtls` */
    public function __construct(
        public readonly string $scope_set_root,
        public readonly string $nonce,
        public readonly array $methods,
        public readonly ?string $min_tier = null,
        public readonly ?int $max_age_sec = null,
        public readonly bool $single_use = true,
        public readonly ?string $rp_id = null
    ) {}

    /** The challenge in a step-up error, or null when the error carries none (or a malformed one). */
    public static function from_error(KError $e): ?self
    {
        if ($e->code !== 'K9O_STEP_UP_REQUIRED') {
            return null;
        }
        $s = $e->context['stepUp'] ?? null;
        if (!is_array($s) || !is_string($s['scopeSetRoot'] ?? null) || !is_string($s['nonce'] ?? null)
            || $s['scopeSetRoot'] === '' || $s['nonce'] === '') {
            return null;
        }
        $methods = [];
        foreach (is_array($s['methods'] ?? null) ? $s['methods'] : [] as $m) {
            if (is_string($m)) {
                $methods[] = $m;
            }
        }
        return new self(
            $s['scopeSetRoot'],
            $s['nonce'],
            $methods,
            is_string($s['minTier'] ?? null) ? $s['minTier'] : null,
            is_int($s['maxAgeSec'] ?? null) ? $s['maxAgeSec'] : null,
            ($s['singleUse'] ?? true) !== false,
            is_string($s['rpId'] ?? null) ? $s['rpId'] : null
        );
    }
}
