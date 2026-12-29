<?php

declare(strict_types=1);

namespace K9o;

/**
 * Extension install settings and the extension's own runtime reads — $client->extensions.
 *
 *   installConfig->list($slug)                            GET /@<p>/extensions-admin/<slug>/install-config
 *   installConfig->set($slug, $input)                     PUT /@<p>/extensions-admin/<slug>/install-config
 *   installConfig->get($slug, $key)                       GET /@<p>/extensions-admin/<slug>/install-config/<key>
 *   installConfig->setKey($slug, $key, $input)           PUT /@<p>/extensions-admin/<slug>/install-config/<key>
 *   readConfig($slug)                                     GET /@<p>/extensions/<slug>/config                          (the extension's own plugin token)
 *   erasure->matches($slug, $deliveryId)                  GET /@<p>/extensions/<slug>/erasure/<delivery id>/matches   (the plugin token sent with the delivery)
 *   get($slug)-><group>()-><verb>(...)                    <METHOD> /@<p>/extensions/<slug>/api<path>   (the extension's own route; its body, not the envelope)
 *   get($slug)->functions()-><name>($payload)             POST /@<p>/functions/<slug>_<name>/invoke    (the invoke envelope, unchanged)
 *   runs->get($slug, $runId) / runs->wait($slug, $runId)  GET /@<p>/extensions/<slug>/runs/<run id>    (a slow call; see ExtensionRuns)
 *   runs->cancel($slug, $runId)                           POST /@<p>/extensions/<slug>/runs/<run id>/cancel
 *
 * Install settings are managed by a person: an extension or delegated token is refused with 403
 * `K9O_EXTENSION_PERMISSION_DENIED`. A write names the revision it read (`expectedRevision`); a stale one gets 409
 * `K9O_STATE_CONFLICT` and nothing is written. Argument keys are camelCase; answers carry the gateway's field names.
 *
 * `readConfig` answers `['values' => [key => value], 'revision', 'manifest_version', 'needs_review' => [key]]`. `erasure->matches`
 * answers `['delivery_id', 'matches' => [['kind' => 'table'|'collection', 'name', 'count', 'key_column', 'keys', 'truncated']]]`.
 */
final class Extensions
{
    public readonly ExtensionInstallConfig $installConfig;
    public readonly ExtensionErasure $erasure;
    public readonly ExtensionRuns $runs;

    public function __construct(private readonly HttpClientConfig $config)
    {
        $this->installConfig = new ExtensionInstallConfig($config);
        $this->erasure = new ExtensionErasure($config);
        $this->runs = new ExtensionRuns($config);
    }

    /**
     * The handle for the extension with this slug: its generated class from `K9o\ExtensionsGenerated`, bound to this
     * client's gateway, credential and https rule. It sends nothing until a method is called. Throws
     * `K9O_INVALID_FIELD_VALUE` for a slug that is not a plain slug, `K9O_MISSING_PROJECT_CONTEXT` with no project bound,
     * `K9O_EXTENSION_BINDING_UNAVAILABLE` for an extension this version has no generated binding for.
     *
     * A call that takes longer than the platform holds a request open goes on as a run: the method waits for it, then
     * returns or throws what it would have if the answer had come at once. When the platform kept no copy of the answer
     * (BYOK and HYOK projects), the method returns the ExtensionRun (a function: as the envelope's `data`). Options:
     * `maxWaitMs`, the longest to wait (default 16 minutes), then `K9O_EXTENSION_RUN_PENDING`; `runAfterSec` (1 to 30), how
     * long the platform waits for an answer before the call goes on as a run; `onUpdate`, called with the run each time its
     * status is known; `idempotencyKey`, for repeating a call whose answer was lost (`$e->context['idempotencyKey']`)
     * without running it twice (a call that may write sends a fresh key of its own otherwise).
     *
     * @param array{maxWaitMs?: int|float, runAfterSec?: int, onUpdate?: callable(ExtensionRun): void, idempotencyKey?: string} $options
     */
    public function get(string $slug, array $options = []): object
    {
        Options::check($options, ExtensionRuns::CALL_OPTIONS, 'extensions->get');
        // Slugs are lower-case letters, digits and hyphens: no dot, slash, percent or empty value can move the route.
        if (preg_match(ExtensionTransport::SLUG, $slug) !== 1) {
            throw ExtensionChecks::refuse('get', 'slug', 'grammar', 'the extension slug must be lower-case letters, digits and hyphens');
        }
        $project = Vault::requireProjectSlug($this->config, 'extensions');
        if (preg_match(ExtensionTransport::SLUG, $project) !== 1) {
            throw ExtensionChecks::refuse('get', 'projectSlug', 'grammar', "the client's projectSlug must be lower-case letters, digits and hyphens");
        }
        $operations = ExtensionsGenerated\Index::OPERATIONS[$slug] ?? null;
        $functions = ExtensionsGenerated\Index::FUNCTIONS[$slug] ?? null;
        if ($operations === null && $functions === null) {
            throw new KError(
                'K9O_EXTENSION_BINDING_UNAVAILABLE',
                sprintf('this version of the k9o SDK has no generated binding for the extension "%s"', $slug),
                [],
                "Use a newer SDK, or call the extension's routes directly."
            );
        }
        if (($functions ?? []) !== [] && preg_match(ExtensionTransport::FUNCTION_SLUG, $slug) !== 1) {
            throw ExtensionChecks::refuse('get', 'slug', 'grammar', 'the extension slug must start with a letter');
        }
        $class = __NAMESPACE__ . '\\ExtensionsGenerated\\' . implode('', array_map(ucfirst(...), explode('-', $slug))) . 'Extension';
        return $class::bind(new ExtensionTransport($this->config, $project, $slug, $operations ?? [], $functions ?? [], $options));
    }

    /**
     * The calling extension's effective settings on this project. Errors: 401, 403 `K9O_EXTENSION_PERMISSION_DENIED` (not
     * the extension's own plugin token), 404 `K9O_NOT_FOUND` (not the caller's own install).
     */
    public function readConfig(string $slug): Envelope
    {
        $p = Vault::requireProjectSlug($this->config, 'extensions');
        $ext = ExtensionChecks::segment('readConfig', 'slug', $slug);
        return HttpTransport::request($this->config, 'GET', UrlGrammar::projectPath($p, 'extensions/' . $ext . '/config'));
    }
}
