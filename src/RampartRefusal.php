<?php

declare(strict_types=1);

namespace K9o;

/**
 * Thrown by `rampart->verify_receipt` when a receipt is not accepted. No verdict is returned with it.
 *
 * `$reason` is one of: `malformed`, `key_unknown`, `alg`, `typ`, `signature`, `issuer`, `project`, `project_unknown`, `expired`,
 * `not_yet_valid`, `input_hash`. The class is a `KError` (code `K9O_RAMPART_RECEIPT_REFUSED`), so a catch of
 * `KError` also catches it.
 */
final class RampartRefusal extends KError
{
    public const REASONS = [
        'malformed', 'key_unknown', 'alg', 'typ', 'signature', 'issuer', 'project', 'project_unknown', 'expired', 'not_yet_valid', 'input_hash',
    ];

    public function __construct(public readonly string $reason, string $detail)
    {
        parent::__construct('K9O_RAMPART_RECEIPT_REFUSED', 'Rampart receipt refused (' . $reason . '): ' . $detail, ['reason' => $reason]);
    }
}
