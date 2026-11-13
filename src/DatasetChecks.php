<?php

declare(strict_types=1);

namespace K9o;

/** Argument checks and path building shared by `analytics`, `rollups` and `keys`. Refusals are KError K9O_INVALID_FIELD_VALUE, before any request. */
final class DatasetChecks
{
    private function __construct() {}

    /** @param array<string, mixed> $context */
    public static function invalid(string $message, array $context = []): KError
    {
        return new KError('K9O_INVALID_FIELD_VALUE', $message, $context);
    }

    /** `/@<project>/<tail>` with the project slug taken from the client. */
    public static function path(HttpClientConfig $config, string $surface, string $tail): string
    {
        return UrlGrammar::project_path(Vault::require_project_slug($config, $surface), $tail);
    }

    /** One path segment: a non-empty string, percent-encoded, never a dot segment. */
    public static function segment(mixed $value, string $name): string
    {
        if (!is_string($value) || $value === '') {
            throw self::invalid($name . ' must be a non-empty string', ['field' => $name, 'reason' => 'empty']);
        }
        if ($value === '.' || $value === '..') {
            throw self::invalid($name . ' must not be a dot segment', ['field' => $name, 'reason' => 'dot_segment']);
        }
        return rawurlencode($value);
    }

    public static function reattest_days(mixed $days, string $name = 'reattest_interval_days'): void
    {
        if ($days !== null && (!is_int($days) || !in_array($days, [7, 30, 90, 365], true))) {
            throw self::invalid($name . ' must be 7, 30, 90 or 365', ['field' => $name, 'reason' => 'out_of_range']);
        }
    }

    /** Lower-case booleans for a query string (`http_build_query` would send 1 and 0). */
    public static function flag(bool $value): string
    {
        return $value ? 'true' : 'false';
    }
}
