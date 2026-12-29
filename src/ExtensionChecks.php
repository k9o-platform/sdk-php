<?php

declare(strict_types=1);

namespace K9o;

/** Argument checks shared by the extensions classes. The value of a setting is never put in a refusal. */
final class ExtensionChecks
{
    private function __construct() {}

    public static function refuse(string $op, string $field, string $reason, string $message): KError
    {
        return DatasetChecks::invalid('extensions.' . $op . ': ' . $message, ['field' => $field, 'reason' => $reason]);
    }

    public static function segment(string $op, string $field, mixed $v): string
    {
        if (!is_string($v) || $v === '') {
            throw self::refuse($op, $field, 'required', $field . ' must be a non-empty string');
        }
        if (DatasetChecks::isDotSegment($v)) {
            throw self::refuse($op, $field, 'dot_segment', $field . ' must not be a dot segment');
        }
        return rawurlencode($v);
    }

    public static function revision(string $op, mixed $v): int
    {
        if (!is_int($v) || $v < 0) {
            throw self::refuse($op, 'expectedRevision', 'required', 'expectedRevision must be the whole-number revision you read (0 or more)');
        }
        return $v;
    }
}
