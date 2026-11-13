<?php

declare(strict_types=1);

namespace K9o;

/**
 * The Kilimanjaro JCS code-point profile.
 *
 * Object members are sorted by UTF-8 byte order (the same as Unicode code-point order), there is no whitespace, strings
 * carry only the minimal escapes (`"` and `\`, the short escapes \b \t \n \f \r, every other control character
 * below U+0020 as lowercase \u00xx; `/` and every other code point are written literally), and numbers are integers
 * only: base 10, no exponent, `-0` written `0`. A fractional number, NaN, an infinity or an integer whose absolute
 * value is above 9007199254740991 (2^53 - 1) is refused, as is a string that is not valid UTF-8 (which covers a lone
 * surrogate).
 *
 * PHP values map as follows: `null`, bool, int, float and string are themselves; a list array is a JSON array; an
 * array with other keys, or an `\stdClass`, is a JSON object. An empty PHP array is `[]`; write `new \stdClass` for `{}`.
 * A float with a whole value (such as `1.0`) is the integer it equals.
 */
final class Jcs
{
    private const MAX_SAFE = 9007199254740991; // 2^53 - 1

    private function __construct() {}

    /** @throws \InvalidArgumentException for a fractional number, NaN, an infinity, an integer above 2^53 - 1, invalid UTF-8 or a value JSON cannot hold */
    public static function canonicalize(mixed $value): string
    {
        $out = '';
        self::write($value, $out, 0);
        return $out;
    }

    private static function write(mixed $v, string &$out, int $depth): void
    {
        if ($depth > 512) {
            throw new \InvalidArgumentException('JCS: value is nested too deeply');
        }
        if ($v === null) {
            $out .= 'null';
        } elseif (is_bool($v)) {
            $out .= $v ? 'true' : 'false';
        } elseif (is_int($v)) {
            if ($v > self::MAX_SAFE || $v < -self::MAX_SAFE) {
                throw new \InvalidArgumentException('JCS: integer is beyond 2^53 - 1');
            }
            $out .= (string) $v;
        } elseif (is_float($v)) {
            $out .= self::number($v);
        } elseif (is_string($v)) {
            $out .= self::string($v);
        } elseif ($v instanceof \stdClass) {
            self::write_object(get_object_vars($v), $out, $depth);
        } elseif (is_array($v)) {
            if (array_is_list($v)) {
                $out .= '[';
                $first = true;
                foreach ($v as $item) {
                    if (!$first) {
                        $out .= ',';
                    }
                    $first = false;
                    self::write($item, $out, $depth + 1);
                }
                $out .= ']';
            } else {
                self::write_object($v, $out, $depth);
            }
        } else {
            throw new \InvalidArgumentException('JCS: unsupported value of type ' . get_debug_type($v));
        }
    }

    /** @param array<int|string, mixed> $members */
    private static function write_object(array $members, string &$out, int $depth): void
    {
        $keys = [];
        foreach ($members as $k => $_) {
            $keys[] = (string) $k;
        }
        foreach ($keys as $k) {
            if (preg_match('//u', $k) !== 1) {
                throw new \InvalidArgumentException('JCS: string is not valid UTF-8');
            }
        }
        // strcmp compares bytes, which for UTF-8 is code-point order.
        usort($keys, static fn (string $a, string $b): int => strcmp($a, $b));
        $out .= '{';
        $first = true;
        foreach ($keys as $k) {
            if (!$first) {
                $out .= ',';
            }
            $first = false;
            $out .= self::string($k) . ':';
            // PHP turns the key "1" into the int 1; look it up either way.
            self::write(array_key_exists($k, $members) ? $members[$k] : $members[(int) $k], $out, $depth + 1);
        }
        $out .= '}';
    }

    private static function string(string $s): string
    {
        if (preg_match('//u', $s) !== 1) {
            throw new \InvalidArgumentException('JCS: string is not valid UTF-8');
        }
        $out = '"';
        $n = strlen($s);
        for ($i = 0; $i < $n; $i++) {
            $c = $s[$i];
            $o = ord($c);
            if ($c === '"') {
                $out .= '\\"';
            } elseif ($c === '\\') {
                $out .= '\\\\';
            } elseif ($o < 0x20) {
                $out .= match ($o) {
                    0x08 => '\\b',
                    0x09 => '\\t',
                    0x0A => '\\n',
                    0x0C => '\\f',
                    0x0D => '\\r',
                    default => sprintf('\\u%04x', $o),
                };
            } else {
                $out .= $c;
            }
        }
        return $out . '"';
    }

    private static function number(float $f): string
    {
        if (is_nan($f) || is_infinite($f)) {
            throw new \InvalidArgumentException('JCS: NaN and Infinity cannot be canonicalized');
        }
        if ($f != floor($f)) {
            throw new \InvalidArgumentException('JCS: a fractional number cannot be canonicalized');
        }
        if (abs($f) > (float) self::MAX_SAFE) {
            throw new \InvalidArgumentException('JCS: integer is beyond 2^53 - 1');
        }
        return (string) (int) $f; // -0.0 becomes 0
    }
}
