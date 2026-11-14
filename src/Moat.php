<?php

declare(strict_types=1);

namespace K9o;

/**
 * Moat — runs in your process. No account, no backend, no network.
 *
 * Moat builds the message list for a model call itself, so untrusted text can only ever be the user message: the
 * pinned prompt is the one system message. The pin is structural. It stops injected text from becoming the system
 * prompt; it does not stop that text from reaching the model.
 *
 * It does four things:
 *   1. pins the system prompt, and refuses input that carries a role or system marker;
 *   2. checks the input against a declared schema before the message list is built;
 *   3. checks the model output against a declared schema;
 *   4. passes the output through an optional PII filter you supply.
 *
 * Refusals are thrown as `MoatRefusal` (a refusal is an expected outcome) with `reason` one of `role_marker`,
 * `input_schema`, `output_schema` or `pii`. A bad option or schema throws `MoatSchemaError` from the constructor.
 *
 * Options: `prompt` (string, required), `input_schema`, `output_schema` (the schema subset of `MoatSchema`), and
 * `filters` => ['pii' => $filter]. A PII filter is a callable, or an object with an `inspect` or `classify` method,
 * that receives the output as text and returns false, null or an empty array when the text is clean, and true, a
 * non-empty string or a non-empty array of findings when it holds PII. A filter that throws counts as a refusal.
 */
final class Moat
{
    /** Default-ignorable and format code points, removed before matching (one shared table across the SDKs). */
    private const IGNORABLE = '/[\x{00AD}\x{034F}\x{061C}\x{115F}-\x{1160}\x{17B4}-\x{17B5}\x{180B}-\x{180F}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{206F}\x{3164}\x{FE00}-\x{FE0F}\x{FEFF}\x{FFA0}\x{FFF0}-\x{FFF8}\x{1BCA0}-\x{1BCA3}\x{1D173}-\x{1D17A}\x{E0000}-\x{E0FFF}]/u';
    /** Cyrillic and Greek look-alikes of the marker letters, read as the Latin letter (mirrors tests/fixtures/moat-confusables.json). Not general homoglyph detection. */
    private const CONFUSABLES = [
        "\u{0430}" => 'a',
        "\u{0410}" => 'a',
        "\u{0441}" => 'c',
        "\u{0421}" => 'c',
        "\u{0435}" => 'e',
        "\u{0415}" => 'e',
        "\u{0456}" => 'i',
        "\u{0406}" => 'i',
        "\u{043E}" => 'o',
        "\u{041E}" => 'o',
        "\u{0440}" => 'p',
        "\u{0420}" => 'p',
        "\u{0455}" => 's',
        "\u{0405}" => 's',
        "\u{0443}" => 'y',
        "\u{0423}" => 'y',
        "\u{0501}" => 'd',
        "\u{04CF}" => 'l',
        "\u{04C0}" => 'l',
        "\u{0422}" => 't',
        "\u{041C}" => 'm',
        "\u{041D}" => 'h',
        "\u{0445}" => 'x',
        "\u{0425}" => 'x',
        "\u{0391}" => 'a',
        "\u{03B1}" => 'a',
        "\u{0395}" => 'e',
        "\u{03B5}" => 'e',
        "\u{0399}" => 'i',
        "\u{03B9}" => 'i',
        "\u{039F}" => 'o',
        "\u{03BF}" => 'o',
        "\u{03A1}" => 'p',
        "\u{03C1}" => 'p',
        "\u{03A4}" => 't',
        "\u{03C4}" => 't',
        "\u{03A5}" => 'y',
        "\u{03C5}" => 'u',
        "\u{03BD}" => 'v',
        "\u{039C}" => 'm',
        "\u{039D}" => 'n',
        "\u{03A7}" => 'x',
        "\u{03C7}" => 'x',
        "\u{03F2}" => 'c',
        "\u{03F9}" => 'c',
        "\u{0397}" => 'h',
        "\u{0442}" => 't',
    ];
    private const MARKER_STRINGS = [
        '<|system|>', '<|im_start|>', '<|im_end|>', '[inst]', '<<sys>>',
    ];

    private readonly string $prompt;
    private readonly ?MoatSchema $input_schema;
    private readonly ?MoatSchema $output_schema;
    /** @var (\Closure(string): mixed)|null */
    private readonly ?\Closure $pii;

    /**
     * @param array{prompt?: string, input_schema?: array<string, mixed>, output_schema?: array<string, mixed>, filters?: array{pii?: callable|object}} $options
     * @throws MoatSchemaError
     */
    public function __construct(array $options)
    {
        $known = ['prompt', 'input_schema', 'output_schema', 'filters'];
        foreach (array_keys($options) as $k) {
            if (!in_array($k, $known, true)) {
                throw new MoatSchemaError('unknown Moat option "' . $k . '"');
            }
        }
        $prompt = $options['prompt'] ?? null;
        if (!is_string($prompt) || $prompt === '') {
            throw new MoatSchemaError('Moat needs a non-empty "prompt"');
        }
        if (!class_exists(\Normalizer::class) || !function_exists('mb_strtolower')) {
            throw new MoatSchemaError('Moat needs the PHP intl and mbstring extensions to normalise text before matching markers');
        }
        $this->prompt = $prompt;
        $this->input_schema = isset($options['input_schema']) ? new MoatSchema($options['input_schema']) : null;
        $this->output_schema = isset($options['output_schema']) ? new MoatSchema($options['output_schema']) : null;

        $filters = $options['filters'] ?? [];
        if (!is_array($filters)) {
            throw new MoatSchemaError('"filters" must be an array');
        }
        foreach (array_keys($filters) as $k) {
            if ($k !== 'pii') {
                throw new MoatSchemaError('unknown filter "' . $k . '"');
            }
        }
        $pii = $filters['pii'] ?? null;
        if ($pii === null) {
            $this->pii = null;
        } elseif (is_callable($pii)) {
            $this->pii = \Closure::fromCallable($pii);
        } elseif (is_object($pii) && method_exists($pii, 'inspect')) {
            $this->pii = \Closure::fromCallable([$pii, 'inspect']);
        } elseif (is_object($pii) && method_exists($pii, 'classify')) {
            $this->pii = \Closure::fromCallable([$pii, 'classify']);
        } else {
            throw new MoatSchemaError('the pii filter must be a callable or an object with inspect() or classify()');
        }
    }

    /**
     * The message list for a model call: the pinned prompt as the system message and the untrusted input, as text,
     * as the user message.
     *
     * @return list<array{role: string, content: string}>
     * @throws MoatRefusal `input_schema` or `role_marker`
     */
    public function messages(mixed $untrusted_input): array
    {
        if ($this->input_schema !== null) {
            $err = $this->input_schema->validate($untrusted_input);
            if ($err !== null) {
                throw new MoatRefusal('input_schema', $err);
            }
        }
        $text = $this->as_text($untrusted_input, 'input_schema');
        $marker = self::find_marker($text);
        if ($marker === null && !is_string($untrusted_input)) {
            // Newlines inside a field are escaped in the JSON text, so a line-start marker in a field needs the field itself.
            foreach (self::string_leaves($untrusted_input) as $leaf) {
                $marker = self::find_marker($leaf);
                if ($marker !== null) {
                    break;
                }
            }
        }
        if ($marker === null) {
            $structured = $untrusted_input;
            if (is_string($structured) && str_contains($structured, '{')) {
                $structured = json_decode($structured, true);
            }
            $marker = self::find_role_key($structured);
        }
        if ($marker !== null) {
            throw new MoatRefusal('role_marker', 'the input carries ' . $marker);
        }
        return [
            ['role' => 'system', 'content' => $this->prompt],
            ['role' => 'user', 'content' => $text],
        ];
    }

    /**
     * Check a model output and return it: parsed from JSON and checked against the output schema (a schema that
     * asks for a plain string gets the string as is), then passed to the PII filter if there is one.
     *
     * @throws MoatRefusal `output_schema` or `pii`
     */
    public function check_output(mixed $model_output): mixed
    {
        $value = $model_output;
        if ($this->output_schema !== null) {
            if (is_string($model_output) && !$this->output_schema->wants_plain_string()) {
                try {
                    $value = json_decode($model_output, true, 512, JSON_THROW_ON_ERROR);
                } catch (\JsonException) {
                    throw new MoatRefusal('output_schema', 'the output is not valid JSON');
                }
            }
            $err = $this->output_schema->validate($value);
            if ($err !== null) {
                throw new MoatRefusal('output_schema', $err);
            }
        }
        if ($this->pii !== null) {
            // The filter must see what the caller receives. A parsed output is written back as compact JSON, so a
            // JSON escape in the raw text cannot hide what the filter looks for; the raw text is checked as well.
            $texts = [is_string($model_output) ? $model_output : $this->as_text($model_output, 'output_schema')];
            if (is_string($model_output) && $value !== $model_output) {
                $texts[] = $this->as_text($value, 'output_schema');
            }
            foreach ($texts as $text) {
                try {
                    $found = ($this->pii)($text);
                } catch (\Throwable) {
                    throw new MoatRefusal('pii', 'the PII filter failed, so the output is withheld');
                }
                if ($found === true || (is_string($found) && $found !== '') || (is_array($found) && $found !== [])) {
                    throw new MoatRefusal('pii', 'the PII filter flagged the output');
                }
            }
        }
        return $value;
    }

    /** The lowercase hex SHA-256 of the pinned prompt, for passing to Rampart or logging. */
    public function prompt_sha256(): string
    {
        return hash('sha256', $this->prompt);
    }

    private function as_text(mixed $v, string $reason): string
    {
        if (is_string($v)) {
            return $v;
        }
        $json = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        if ($json === false) {
            throw new MoatRefusal($reason, 'the value cannot be written as JSON text');
        }
        return $json;
    }

    /** NFKC, NFKD with combining marks dropped, ignorable code points removed, look-alikes mapped to Latin, case-folded, horizontal whitespace collapsed; line breaks kept. For matching only. */
    private static function normalize(string $s): string
    {
        $n = \Normalizer::normalize($s, \Normalizer::FORM_KC);
        if (!is_string($n)) {
            throw new MoatRefusal('role_marker', 'the input cannot be normalised');
        }
        $d = \Normalizer::normalize($n, \Normalizer::FORM_KD);
        if (!is_string($d)) {
            throw new MoatRefusal('role_marker', 'the input cannot be normalised');
        }
        $d = preg_replace('/[\p{Mn}\p{Me}]/u', '', $d);
        if (!is_string($d)) {
            throw new MoatRefusal('role_marker', 'the input cannot be normalised');
        }
        $s = preg_replace(self::IGNORABLE, '', $d) ?? $d;
        $s = strtr($s, self::CONFUSABLES);
        $s = mb_strtolower($s, 'UTF-8');
        // Every kind of line break is a line break.
        $s = preg_replace('/\r\n|[\r\x0B\x0C\x{85}\x{2028}\x{2029}]/u', "\n", $s) ?? $s;
        return preg_replace('/[\p{Zs}\t]+/u', ' ', $s) ?? $s;
    }

    /** @return list<string> every string value (and key) inside an array or object, at any depth. */
    private static function string_leaves(mixed $v, int $depth = 0): array
    {
        if ($depth > 64) {
            return [];
        }
        if (is_string($v)) {
            return [$v];
        }
        if ($v instanceof \stdClass) {
            $v = get_object_vars($v);
        }
        $out = [];
        if (is_array($v)) {
            foreach ($v as $k => $item) {
                if (is_string($k)) {
                    $out[] = $k;
                }
                array_push($out, ...self::string_leaves($item, $depth + 1));
            }
        }
        return $out;
    }

    private static function find_marker(string $text): ?string
    {
        if (preg_match('//u', $text) !== 1) {
            return 'bytes that are not valid UTF-8';
        }
        $n = self::normalize($text);
        if (preg_match('/^ ?(system|assistant|developer|tool|user) ?:/m', $n, $m) === 1) {
            return 'a "' . $m[1] . ':" line';
        }
        foreach (self::MARKER_STRINGS as $s) {
            if (str_contains($n, $s)) {
                return 'the marker ' . $s;
            }
        }
        if (preg_match('/### ?(system|instruction)/', $n, $m) === 1) {
            return 'a "### ' . $m[1] . '" heading';
        }
        // A JSON object with a role key, whether the input is structured or text holding JSON.
        if (preg_match('/"role"[ \t\n]*:[ \t\n]*"[ \t\n]*(system|developer|assistant)\b/', $n) === 1) {
            return 'a JSON role key';
        }
        return null;
    }

    private static function find_role_key(mixed $v): ?string
    {
        if ($v instanceof \stdClass) {
            $v = get_object_vars($v);
        }
        if (!is_array($v)) {
            return null;
        }
        foreach ($v as $k => $item) {
            if (is_string($k) && strtolower(trim(self::normalize($k))) === 'role' && is_string($item)
                && in_array(strtolower(trim(self::normalize($item))), ['system', 'developer', 'assistant'], true)) {
                return 'a JSON role key';
            }
            $found = self::find_role_key($item);
            if ($found !== null) {
                return $found;
            }
        }
        return null;
    }
}
