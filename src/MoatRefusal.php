<?php

declare(strict_types=1);

namespace K9o;

/**
 * Thrown by `Moat::messages` and `Moat::check_output` when the text is refused. `$reason` is one of
 * `role_marker`, `input_schema`, `output_schema` or `pii`; `$detail` is a short description that never repeats the
 * refused text.
 */
final class MoatRefusal extends \RuntimeException
{
    public const REASONS = ['role_marker', 'input_schema', 'output_schema', 'pii'];

    public function __construct(public readonly string $reason, public readonly string $detail)
    {
        parent::__construct('Moat refused (' . $reason . '): ' . $detail);
    }
}
