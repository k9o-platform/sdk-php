<?php

declare(strict_types=1);

namespace K9o;

/**
 * The JSON Schema subset Moat checks, implemented here with no dependency.
 *
 * Keywords: `type` (object, array, string, number, integer, boolean, null, or a list of those), `properties`,
 * `required`, `additionalProperties` (true or false), `items` (one schema), `enum`, `const`, `minLength`,
 * `maxLength`, `pattern` (a regular expression, searched not anchored), `minimum`, `maximum`, `minItems`,
 * `maxItems`. Any other keyword is rejected when the schema is built, so a typo never switches a check off.
 *
 * An empty PHP array is both an empty object and an empty list.
 */
final class MoatSchema
{
    private const KEYWORDS = [
        'type', 'properties', 'required', 'additionalProperties', 'items', 'enum', 'const', 'minLength', 'maxLength',
        'pattern', 'minimum', 'maximum', 'minItems', 'maxItems',
    ];
    private const TYPES = ['object', 'array', 'string', 'number', 'integer', 'boolean', 'null'];

    /** @var array<string, mixed> */
    private array $schema;

    /**
     * @param array<string, mixed>|\stdClass $schema
     * @throws MoatSchemaError
     */
    public function __construct(array|\stdClass $schema)
    {
        $this->schema = self::check($schema instanceof \stdClass ? self::to_array($schema) : $schema, '$');
    }

    /** True when the schema asks for a string and nothing else. */
    public function wants_plain_string(): bool
    {
        $t = $this->schema['type'] ?? null;
        return $t === 'string' || $t === ['string'];
    }

    /** The first failure as `path: what`, or null when `$value` conforms. The value itself is never quoted. */
    public function validate(mixed $value): ?string
    {
        return self::validate_node($this->schema, $value, '$');
    }

    private static function to_array(mixed $v): mixed
    {
        return json_decode((string) json_encode($v), true);
    }

    /**
     * @param array<mixed> $s
     * @return array<string, mixed>
     */
    private static function check(array $s, string $path): array
    {
        if ($s !== [] && array_is_list($s)) {
            throw new MoatSchemaError($path . ': a schema must be an object');
        }
        foreach ($s as $kw => $v) {
            $kw = (string) $kw;
            if (!in_array($kw, self::KEYWORDS, true)) {
                throw new MoatSchemaError($path . ': unsupported schema keyword "' . $kw . '"');
            }
            switch ($kw) {
                case 'type':
                    $types = is_array($v) ? $v : [$v];
                    if ($types === [] || !array_is_list($types)) {
                        throw new MoatSchemaError($path . ': type must be a name or a non-empty list of names');
                    }
                    foreach ($types as $t) {
                        if (!is_string($t) || !in_array($t, self::TYPES, true)) {
                            throw new MoatSchemaError($path . ': unsupported type');
                        }
                    }
                    break;
                case 'properties':
                    if (!is_array($v) || ($v !== [] && array_is_list($v))) {
                        throw new MoatSchemaError($path . ': properties must be an object of schemas');
                    }
                    foreach ($v as $name => $sub) {
                        if (!is_array($sub)) {
                            throw new MoatSchemaError($path . '.' . $name . ': a schema must be an object');
                        }
                        self::check($sub, $path . '.' . $name);
                    }
                    break;
                case 'required':
                    if (!is_array($v) || !array_is_list($v)) {
                        throw new MoatSchemaError($path . ': required must be a list of names');
                    }
                    foreach ($v as $n) {
                        if (!is_string($n)) {
                            throw new MoatSchemaError($path . ': required must be a list of names');
                        }
                    }
                    break;
                case 'additionalProperties':
                    if (!is_bool($v)) {
                        throw new MoatSchemaError($path . ': additionalProperties must be true or false');
                    }
                    break;
                case 'items':
                    if (!is_array($v) || ($v !== [] && array_is_list($v))) {
                        throw new MoatSchemaError($path . ': items must be one schema');
                    }
                    self::check($v, $path . '[]');
                    break;
                case 'enum':
                    if (!is_array($v) || !array_is_list($v) || $v === []) {
                        throw new MoatSchemaError($path . ': enum must be a non-empty list');
                    }
                    break;
                case 'const':
                    break;
                case 'minLength':
                case 'maxLength':
                case 'minItems':
                case 'maxItems':
                    if (!is_int($v) || $v < 0) {
                        throw new MoatSchemaError($path . ': ' . $kw . ' must be a non-negative integer');
                    }
                    break;
                case 'minimum':
                case 'maximum':
                    if (!is_int($v) && !is_float($v)) {
                        throw new MoatSchemaError($path . ': ' . $kw . ' must be a number');
                    }
                    break;
                case 'pattern':
                    if (!is_string($v) || @preg_match(self::regex($v), '') === false) {
                        throw new MoatSchemaError($path . ': pattern is not a valid regular expression');
                    }
                    break;
            }
        }
        /** @var array<string, mixed> $s */
        return $s;
    }

    private static function regex(string $pattern): string
    {
        return '~' . str_replace('~', '\\~', $pattern) . '~u';
    }

    /** @param array<string, mixed> $s */
    private static function validate_node(array $s, mixed $v, string $path): ?string
    {
        if (isset($s['type'])) {
            $types = is_array($s['type']) ? $s['type'] : [$s['type']];
            $ok = false;
            foreach ($types as $t) {
                if (self::is_type($v, $t)) {
                    $ok = true;
                    break;
                }
            }
            if (!$ok) {
                return $path . ': wrong type, expected ' . implode(' or ', $types);
            }
        }
        if (array_key_exists('const', $s) && !self::same($s['const'], $v)) {
            return $path . ': does not equal the required constant';
        }
        if (isset($s['enum'])) {
            $found = false;
            foreach ($s['enum'] as $e) {
                if (self::same($e, $v)) {
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                return $path . ': not one of the allowed values';
            }
        }
        if (is_string($v)) {
            if (isset($s['minLength']) || isset($s['maxLength'])) {
                $len = preg_match_all('/./su', $v);
                if ($len === false) {
                    return $path . ': not valid UTF-8';
                }
                if (isset($s['minLength']) && $len < $s['minLength']) {
                    return $path . ': shorter than minLength';
                }
                if (isset($s['maxLength']) && $len > $s['maxLength']) {
                    return $path . ': longer than maxLength';
                }
            }
            if (isset($s['pattern'])) {
                $m = @preg_match(self::regex($s['pattern']), $v);
                if ($m !== 1) {
                    return $path . ': does not match pattern';
                }
            }
        }
        if ((is_int($v) || is_float($v))) {
            if (isset($s['minimum']) && $v < $s['minimum']) {
                return $path . ': below minimum';
            }
            if (isset($s['maximum']) && $v > $s['maximum']) {
                return $path . ': above maximum';
            }
        }
        if (is_array($v) || $v instanceof \stdClass) {
            $arr = $v instanceof \stdClass ? get_object_vars($v) : $v;
            if ($arr === [] || array_is_list($arr)) {
                if (isset($s['minItems']) && count($arr) < $s['minItems']) {
                    return $path . ': fewer than minItems';
                }
                if (isset($s['maxItems']) && count($arr) > $s['maxItems']) {
                    return $path . ': more than maxItems';
                }
                if (isset($s['items'])) {
                    foreach ($arr as $i => $item) {
                        $err = self::validate_node($s['items'], $item, $path . '[' . $i . ']');
                        if ($err !== null) {
                            return $err;
                        }
                    }
                }
            }
            if ($arr === [] || !array_is_list($arr)) {
                foreach ($s['required'] ?? [] as $name) {
                    if (!array_key_exists($name, $arr)) {
                        return $path . ': missing required property "' . $name . '"';
                    }
                }
                $props = $s['properties'] ?? [];
                foreach ($arr as $name => $val) {
                    $name = (string) $name;
                    if (array_key_exists($name, $props)) {
                        $err = self::validate_node($props[$name], $val, $path . '.' . $name);
                        if ($err !== null) {
                            return $err;
                        }
                    } elseif (($s['additionalProperties'] ?? true) === false) {
                        return $path . ': unexpected property "' . $name . '"';
                    }
                }
            }
        }
        return null;
    }

    private static function is_type(mixed $v, string $t): bool
    {
        return match ($t) {
            'object' => $v instanceof \stdClass || (is_array($v) && ($v === [] || !array_is_list($v))),
            'array' => is_array($v) && ($v === [] || array_is_list($v)),
            'string' => is_string($v),
            'number' => is_int($v) || is_float($v),
            'integer' => is_int($v) || (is_float($v) && is_finite($v) && floor($v) === $v),
            'boolean' => is_bool($v),
            'null' => $v === null,
            default => false,
        };
    }

    /** JSON equality: numbers by value, objects regardless of member order, bool never equal to a number. */
    private static function same(mixed $a, mixed $b): bool
    {
        if ($a instanceof \stdClass) {
            $a = get_object_vars($a);
        }
        if ($b instanceof \stdClass) {
            $b = get_object_vars($b);
        }
        if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) {
            return $a == $b;
        }
        if (is_array($a) && is_array($b)) {
            if (count($a) !== count($b)) {
                return false;
            }
            if (array_is_list($a) && array_is_list($b)) {
                foreach ($a as $i => $x) {
                    if (!self::same($x, $b[$i])) {
                        return false;
                    }
                }
                return true;
            }
            if (array_is_list($a) !== array_is_list($b)) {
                return false;
            }
            foreach ($a as $k => $x) {
                if (!array_key_exists($k, $b) || !self::same($x, $b[$k])) {
                    return false;
                }
            }
            return true;
        }
        return $a === $b;
    }
}
