<?php

declare(strict_types=1);

namespace K9o;

/**
 * @internal Refuses an option key the SDK does not know, so that a misspelt or old snake_case key is never dropped in
 * silence. The refusal names the key, never its value.
 */
final class Options
{
    private function __construct() {}

    /**
     * The array under the gateway's names: `$map` is SDK name => wire name, and a key it does not list is refused.
     *
     * @param array<mixed> $given
     * @param array<string, string> $map
     * @return array<string, mixed>
     */
    public static function wire(array $given, array $map, string $surface): array
    {
        self::check($given, array_keys($map), $surface);
        $out = [];
        foreach ($given as $k => $v) {
            $out[$map[$k]] = $v;
        }
        return $out;
    }

    /**
     * @param array<mixed> $given
     * @param list<string> $allowed
     */
    public static function check(array $given, array $allowed, string $surface): void
    {
        foreach (array_keys($given) as $k) {
            if (!in_array($k, $allowed, true)) {
                throw new KError(
                    'K9O_INVALID_FIELD_VALUE',
                    sprintf('unknown %s key "%s"; allowed: %s', $surface, (string) $k, implode(', ', $allowed)),
                    ['field' => (string) $k, 'reason' => 'unknown_option']
                );
            }
        }
    }
}
