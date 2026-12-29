<?php

declare(strict_types=1);

namespace K9o;

use K9o\ExtensionBinding\Transport;

/**
 * The transport behind `$client->extensions->get($slug)`. It holds the client's configuration, sends only the routes and
 * functions its extension declares, only to the client's own gateway, and nothing can change it.
 */
final readonly class ExtensionTransport implements Transport
{
    /** A slug (extension or project) as it appears in a route. */
    public const SLUG = '/^[a-z0-9-]+$/D';
    /** An extension slug as the gateway stores it in a function's name (`<slug>_<manifest name>`). */
    public const FUNCTION_SLUG = '/^[a-z][a-z0-9-]{1,62}$/D';

    private bool $declared;
    /** @var list<string> */
    private array $functions;

    /**
     * @param array<string, array{method: string, path: string, params: list<string>, body: string}> $operations
     * @param array<string, string> $functions SDK name to manifest name
     * @param array<string, mixed> $options the options of `$client->extensions->get($slug, $options)`
     */
    public function __construct(
        private HttpClientConfig $config,
        private string $project,
        private string $slug,
        private array $operations,
        array $functions,
        private array $options = []
    ) {
        $this->declared = $functions !== [];
        // A client with no credential calls no function: the invoke route would only answer 401.
        $this->functions = $config->apiKey !== null && $config->apiKey !== '' ? array_values($functions) : [];
    }

    /** Never the configuration: it holds the credential. */
    public function __debugInfo(): array
    {
        return ['slug' => $this->slug];
    }

    /**
     * One route: `<METHOD> /@<project>/extensions/<slug>/api<path>`. The answer is the extension's own: decoded JSON, the
     * text of a `text/*` answer, the bytes of anything else, null for 204. Every redirect is refused, nothing is retried.
     * A call that went on as a run is waited for; with no copy of its answer kept, the ExtensionRun is returned.
     */
    public function call(array $op, array $pathParams, array $query, mixed $body): mixed
    {
        if (!in_array($op, array_values($this->operations), true)) {
            throw $this->unavailable('route');
        }
        $path = 'extensions/' . $this->slug . '/api' . self::fill($op, $pathParams);
        $payload = null;
        $contentType = null;
        if ($op['body'] === 'bytes') {
            if (!is_string($body)) {
                throw self::invalid('body', 'type', 'body must be a string of bytes');
            }
            $payload = $body;
            $contentType = 'application/octet-stream';
        } elseif ($op['body'] === 'json') {
            if ($body !== null) {
                $payload = json_encode($body, JSON_UNESCAPED_SLASHES);
                if ($payload === false) {
                    throw self::invalid('body', 'type', 'body cannot be written as JSON');
                }
                $contentType = 'application/json';
            }
        } elseif ($body !== null) {
            throw self::invalid('body', 'unexpected', 'this route takes no body');
        }
        // A call that may write carries one key, so the platform knows a repeat of it. A read is safe to repeat.
        $key = $op['method'] === 'GET' ? null : ExtensionRuns::idempotencyKey($this->options['idempotencyKey'] ?? null);
        $headers = ExtensionRuns::callHeaders($key, $this->options['runAfterSec'] ?? null);
        $route = $this->projectPath($path);
        $queryString = self::queryString($query);
        return ExtensionRuns::keyed($key, fn (): mixed => HttpTransport::passthrough(
            $this->config, $op['method'], $route, $queryString, $payload, $contentType, $headers,
            fn (PlatformRun $run): mixed => ExtensionRuns::followRoute($this->config, $this->project, $this->slug, $run, $this->options)
        ));
    }

    /** `POST /@<project>/functions/<slug>_<name>/invoke`; returns the invoke envelope unchanged. */
    public function invoke(string $slug, string $function, mixed $payload): Envelope
    {
        if ($this->declared && $this->functions === []) {
            throw new KError('K9O_UNAUTHENTICATED', "calling an extension's function requires an apiKey on the client");
        }
        if ($slug !== $this->slug || !in_array($function, $this->functions, true)) {
            throw $this->unavailable('function');
        }
        $path = $this->projectPath('functions/' . rawurlencode($this->slug . '_' . $function) . '/invoke');
        $key = ExtensionRuns::idempotencyKey($this->options['idempotencyKey'] ?? null);
        $headers = ExtensionRuns::callHeaders($key, $this->options['runAfterSec'] ?? null);
        return ExtensionRuns::keyed($key, fn (): Envelope => HttpTransport::request(
            $this->config,
            'POST',
            $path,
            $payload === null ? new \stdClass() : ['payload' => $payload],
            headers: $headers,
            refuseRedirects: true,
            onRun: fn (PlatformRun $run): Envelope => ExtensionRuns::followFunction($this->config, $this->project, $this->slug, $run, $this->options)
        ));
    }

    private function projectPath(string $sub): string
    {
        UrlGrammar::validateSlug($this->project, 'project');
        return UrlGrammar::projectPath($this->project, $sub);
    }

    private static function invalid(string $field, string $reason, string $message): KError
    {
        return new KError('K9O_INVALID_FIELD_VALUE', 'extensions: ' . $message, ['field' => $field, 'reason' => $reason]);
    }

    private function unavailable(string $what): KError
    {
        return new KError('K9O_EXTENSION_BINDING_UNAVAILABLE', sprintf('the extension "%s" declares no such %s', $this->slug, $what));
    }

    /** The template with each `{name}` replaced by its encoded value. Every value is one segment. */
    private static function fill(array $op, array $values): string
    {
        $given = array_map(strval(...), array_keys($values));
        sort($given);
        $declared = $op['params'];
        sort($declared);
        if ($given !== $declared) {
            throw self::invalid('path', 'count', 'the path values do not match the route');
        }
        $parts = preg_split('/\{([A-Za-z][A-Za-z0-9_]*)\}/', $op['path'], -1, PREG_SPLIT_DELIM_CAPTURE);
        $out = '';
        foreach ($parts as $i => $part) {
            if ($i % 2 === 0) {
                // A brace here is a placeholder nothing fills: it is never sent, encoded or not.
                if (strpbrk($part, '{}') !== false) {
                    throw new KError('K9O_INTERNAL_ERROR', 'the operation table holds a placeholder that cannot be filled');
                }
                // What may stand in a path stays, so "?" and "#" never start a query or fragment.
                $out .= preg_replace_callback('#[^A-Za-z0-9\-._~!$&\'()*+,;=:@/%]#', static fn (array $m): string => sprintf('%%%02X', ord($m[0])), $part);
                continue;
            }
            $value = $values[$part] ?? null;
            if (!is_string($value) || $value === '') {
                throw self::invalid($part, 'required', $part . ' must be a non-empty string');
            }
            // curl collapses "." and ".." (also as %2e) out of the path. The value is never echoed.
            if (DatasetChecks::isDotSegment($value)) {
                throw self::invalid($part, 'dot_segment', $part . ' must not be a dot segment');
            }
            $out .= rawurlencode($value);
        }
        return $out;
    }

    /** `k=v` pairs: a list repeats its key, a bool is `true` or `false`, null is left out. */
    private static function queryString(array $query): string
    {
        $pairs = [];
        foreach ($query as $key => $value) {
            foreach (is_array($value) ? $value : [$value] as $item) {
                if ($item === null) {
                    continue;
                }
                if (!is_scalar($item)) {
                    throw self::invalid('query', 'type', 'a query value must be a scalar or a list of scalars');
                }
                $pairs[] = urlencode((string) $key) . '=' . urlencode(is_bool($item) ? ($item ? 'true' : 'false') : (string) $item);
            }
        }
        return implode('&', $pairs);
    }
}
