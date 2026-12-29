<?php

declare(strict_types=1);

namespace K9o;

/**
 * Function lifecycle namespace — $client->functions.
 *
 * Upload the function's bytes first (`uploadArtifact` returns the `artifactKey`), then `deploy` references that
 * artifact. Deploy requires PROJECT_ADMIN and returns with status `deploying`; the function is ready when status
 * flips to `active`.
 */
final class Functions
{
    private const ARTIFACT_CONTENT_TYPES = ['tar' => 'application/x-tar', 'bundle' => 'application/javascript'];

    /** Largest bundle the gateway stores: 32 MiB. A tar is up to 256 MiB. */
    public const BUNDLE_MAX_BYTES = 33554432;

    /** Event triggers: run a function when a record is inserted, updated, deleted or upserted. */
    public readonly FunctionTriggers $triggers;

    public function __construct(private readonly HttpClientConfig $config)
    {
        $this->triggers = new FunctionTriggers($config);
    }

    private function requireProjectSlug(): string
    {
        if ($this->config->projectSlug === null || $this->config->projectSlug === '') {
            throw new KError('K9O_MISSING_PROJECT_CONTEXT', 'functions operations require projectSlug bound on the client');
        }
        return $this->config->projectSlug;
    }

    /**
     * POST /@<slug>/functions/artifacts with the raw bytes. `$kind` picks the Content-Type:
     *  - 'tar' (default): application/x-tar, an OCI image archive up to 256 MiB, for `packaging: 'image'`.
     *  - 'bundle': application/javascript, the ONE UTF-8 file `bun build --target=bun --outfile` writes (non-empty,
     *    up to 32 MiB), for `packaging: 'bundle'` on the `bun` runtime. Assets and native modules cannot ride in it.
     * The media types themselves are accepted too. An empty or over-cap bundle, and any other kind (`wasm`
     * included), is refused with K9O_INVALID_FIELD_VALUE before anything is sent. Uploading the same bytes again
     * returns the same key. The envelope's data is `['artifact_key' => string]`.
     *
     * @param string|resource $bytes
     * @param 'tar'|'bundle'|'application/x-tar'|'application/javascript' $kind
     */
    public function uploadArtifact(mixed $bytes, string $kind = 'tar'): Envelope
    {
        $resolved = match ($kind) {
            'tar', 'application/x-tar' => 'tar',
            'bundle', 'application/javascript' => 'bundle',
            default => null,
        };
        if ($resolved === null) {
            throw new KError('K9O_INVALID_FIELD_VALUE', 'kind must be "tar" or "bundle"', ['field' => 'kind', 'reason' => 'unknown_option']);
        }
        $contentType = self::ARTIFACT_CONTENT_TYPES[$resolved];
        if (is_resource($bytes)) {
            $bytes = (string) stream_get_contents($bytes);
        } elseif (!is_string($bytes)) {
            throw new KError('K9O_INVALID_FIELD_VALUE', 'artifact bytes must be a string or a stream resource', ['field' => 'bytes', 'reason' => 'type']);
        }
        if ($resolved === 'bundle') {
            if ($bytes === '') {
                throw new KError('K9O_INVALID_FIELD_VALUE', 'a bundle must not be empty', ['field' => 'bytes', 'reason' => 'empty']);
            }
            if (strlen($bytes) > self::BUNDLE_MAX_BYTES) {
                throw new KError('K9O_INVALID_FIELD_VALUE', 'a bundle is limited to ' . self::BUNDLE_MAX_BYTES . ' bytes', ['field' => 'bytes', 'reason' => 'too_large', 'limitBytes' => self::BUNDLE_MAX_BYTES]);
            }
        }
        $slug = $this->requireProjectSlug();
        return HttpTransport::request($this->config, 'POST', UrlGrammar::projectPath($slug, 'functions/artifacts'), new RawBody($bytes, $contentType));
    }

    /**
     * POST /@<slug>/functions — deploy or redeploy from an uploaded artifact.
     *
     * Functions run in the sandbox. tier: 'sandbox'. runtime: bun rust go tinygo zig assemblyscript c cpp; any other
     * value is refused with 400 K9O_INVALID_FIELD_VALUE. 'bun' runs on the Bun guest, the rest on the Wasmtime guest;
     * only bun is deployable today.
     * Any other tier, 'gateway' included, is refused before a request is sent.
     * artifactKey: the key `uploadArtifact` returned (`.tar` for an image, `.bundle` for a bundle). version: label
     * for this deploy (1 to 64 characters).
     * packaging: 'bundle' (the ONE JavaScript file `bun build --target=bun --outfile` writes; `bun` runtime only;
     * upload it with `uploadArtifact($bytes, 'bundle')`) or 'image' (an OCI image archive, `.tar`). Leave it out and
     * the gateway resolves it from the runtime: 'bundle' for `bun`, 'image' for every other runtime. So a `bun`
     * deploy of a `.tar` key must send 'image', or the gateway refuses the key. 'bundle' with another runtime, or
     * any other value, is refused with 400 K9O_INVALID_FIELD_VALUE (`context.field` `packaging`). The field is sent
     * only when set.
     */
    public function deploy(string $name, string $runtime, string $tier, string $artifactKey, string $version, ?string $description = null, ?string $packaging = null): Envelope
    {
        $slug = $this->requireProjectSlug();
        if ($tier !== 'sandbox') {
            throw new KError('K9O_INVALID_FIELD_VALUE', 'tier must be "sandbox": the gateway tier is retired and every function runs in the sandbox tier', ['field' => 'tier', 'reason' => 'unknown_option']);
        }
        $body = ['name' => $name, 'runtime' => $runtime, 'tier' => $tier, 'artifact_key' => $artifactKey, 'version' => $version];
        if ($description !== null) $body['description'] = $description;
        if ($packaging !== null) $body['packaging'] = $packaging;
        return HttpTransport::request($this->config, 'POST', UrlGrammar::projectPath($slug, 'functions'), $body);
    }

    /** GET /@<slug>/functions (cursor pagination). `$module` returns only the operations of that module, named `<module>:<operation>`. */
    public function list(?string $status = null, ?int $limit = null, ?string $cursor = null, ?string $module = null): Envelope
    {
        $slug = $this->requireProjectSlug();
        $q = [];
        if ($status !== null) $q['status'] = $status;
        if ($limit !== null) $q['limit'] = (string) $limit;
        if ($cursor !== null) $q['cursor'] = $cursor;
        if ($module !== null) $q['module'] = $module;
        return HttpTransport::request($this->config, 'GET', UrlGrammar::projectPath($slug, 'functions'), null, $q);
    }

    public function get(string $name): Envelope
    {
        $slug = $this->requireProjectSlug();
        return HttpTransport::request($this->config, 'GET', UrlGrammar::projectPath($slug, 'functions/' . rawurlencode($name)));
    }

    /** Retire a function; its name enters a 24h cooldown. */
    public function delete(string $name): Envelope
    {
        $slug = $this->requireProjectSlug();
        return HttpTransport::request($this->config, 'DELETE', UrlGrammar::projectPath($slug, 'functions/' . rawurlencode($name)));
    }

    /**
     * POST /@<slug>/functions/<name>/invoke. `$payload` is sent as the `payload` field of the request body and
     * passed to the function runtime verbatim. Optional controls: `background` (run asynchronously), `delegation`
     * (`['token' => ..., 'invokeSessionId' => ...]`), `onBehalfOf`, `confinedTo`.
     *
     * A slow call to a function of an installed extension (`<slug>_<name>`) goes on as a run. The method waits for it,
     * then returns the function's own envelope; `data` is the ExtensionRun when the platform keeps no copy of the answer
     * (BYOK and HYOK projects). `maxWaitMs`, `runAfterSec`, `onUpdate` and `idempotencyKey` are as on
     * `extensions->get`, and none is sent in the body. A key is sent only when you give one.
     *
     * @param array{background?: bool, delegation?: array{token: string, invokeSessionId?: string}, onBehalfOf?: string, confinedTo?: string, maxWaitMs?: int|float, runAfterSec?: int, onUpdate?: callable(ExtensionRun): void, idempotencyKey?: string} $options
     */
    public function invoke(string $name, mixed $payload = null, array $options = []): Envelope
    {
        $slug = $this->requireProjectSlug();
        $map = ['background' => 'background', 'delegation' => 'delegation', 'onBehalfOf' => 'on_behalf_of', 'confinedTo' => 'confined_to'];
        $body = [];
        if ($payload !== null) $body['payload'] = $payload;
        $wait = array_intersect_key($options, array_flip(['maxWaitMs', 'runAfterSec', 'onUpdate', 'idempotencyKey']));
        $options = array_diff_key($options, $wait);
        foreach ($options as $k => $v) {
            if (!is_string($k) || !isset($map[$k])) {
                throw new KError('K9O_INVALID_FIELD_VALUE', sprintf('unknown invoke option "%s"', (string) $k), ['field' => (string) $k, 'reason' => 'unknown_option']);
            }
            if ($k === 'delegation' && is_array($v)) {
                $v = Options::wire($v, ['token' => 'token', 'invokeSessionId' => 'invoke_session_id'], 'delegation');
            }
            if ($v !== null) $body[$map[$k]] = $v;
        }
        $key = isset($wait['idempotencyKey']) ? ExtensionRuns::idempotencyKey($wait['idempotencyKey']) : null;
        $headers = ExtensionRuns::callHeaders($key, $wait['runAfterSec'] ?? null);
        $path = UrlGrammar::projectPath($slug, 'functions/' . rawurlencode($name) . '/invoke');
        return ExtensionRuns::keyed($key, fn (): Envelope => HttpTransport::request(
            $this->config,
            'POST',
            $path,
            $body === [] ? new \stdClass() : $body,
            headers: $headers,
            // An extension's slug has no underscore, so what comes before the first one is the slug.
            onRun: fn (PlatformRun $run): Envelope => ExtensionRuns::followFunction($this->config, $slug, explode('_', $name, 2)[0], $run, $wait)
        ));
    }
}
