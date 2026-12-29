<?php

declare(strict_types=1);

namespace K9o;

/**
 * The step-up challenge of a 401 `K9O_STEP_UP_REQUIRED` (`context.step_up`): what the caller must prove, and how.
 * Give `scopeSetRoot` and `nonce` back unchanged with a proof made by one of `methods`.
 */
final class StepUpChallenge
{
    /** @param list<string> $methods the proof methods on offer: `webauthn` or `dpop` */
    public function __construct(
        public readonly string $scopeSetRoot,
        public readonly string $nonce,
        public readonly array $methods,
        public readonly ?string $minTier = null,
        public readonly ?int $maxAgeSec = null,
        public readonly bool $singleUse = true,
        public readonly ?string $rpId = null
    ) {}

    /**
     * True when no step-up can meet the refusal, so it is final for this caller: a `K9O_STEP_UP_REQUIRED` whose
     * `context.step_up.unsatisfiable` is true, or reason `session_required` (also under `K9O_RBAC_DENY`): the action needs a
     * person's Console session.
     *
     * @internal
     */
    public static function isUnsatisfiable(KError $e): bool
    {
        if ($e->code !== 'K9O_STEP_UP_REQUIRED' && $e->code !== 'K9O_RBAC_DENY') {
            return false;
        }
        if (($e->context['reason'] ?? null) === 'session_required') {
            return true;
        }
        $s = $e->context['step_up'] ?? null;
        return $e->code === 'K9O_STEP_UP_REQUIRED' && is_array($s) && ($s['unsatisfiable'] ?? null) === true;
    }

    /** The challenge in a step-up error, or null when the error carries none (or a malformed one). */
    public static function fromError(KError $e): ?self
    {
        if ($e->code !== 'K9O_STEP_UP_REQUIRED' || self::isUnsatisfiable($e)) {
            return null;
        }
        $s = $e->context['step_up'] ?? null;
        if (!is_array($s) || !is_string($s['scope_set_root'] ?? null) || !is_string($s['nonce'] ?? null)
            || $s['scope_set_root'] === '' || $s['nonce'] === '') {
            return null;
        }
        $methods = [];
        foreach (is_array($s['methods'] ?? null) ? $s['methods'] : [] as $m) {
            if (is_string($m)) {
                $methods[] = $m;
            }
        }
        return new self(
            $s['scope_set_root'],
            $s['nonce'],
            $methods,
            is_string($s['min_tier'] ?? null) ? $s['min_tier'] : null,
            is_int($s['max_age_sec'] ?? null) ? $s['max_age_sec'] : null,
            ($s['single_use'] ?? true) !== false,
            is_string($s['rp_id'] ?? null) ? $s['rp_id'] : null
        );
    }
}
