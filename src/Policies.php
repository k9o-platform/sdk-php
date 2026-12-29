<?php

declare(strict_types=1);

namespace K9o;

/**
 * Policy bundle lifecycle namespace — $client->policies.
 *
 * The policy document is an array of sections keyed by resource kind ('collections', 'storage', 'tools',
 * 'functions', 'secrets', 'streams', 'analytics'; other keys are allowed). Pass an empty section as
 * `new \stdClass()` to send `{}` (an empty PHP array encodes as `[]`). Only authoring roles write policy and only
 * custodian roles publish; `validate` is read-only.
 */
final class Policies
{
    public function __construct(private readonly HttpClientConfig $config) {}

    private function requireProjectSlug(): string
    {
        if ($this->config->projectSlug === null || $this->config->projectSlug === '') {
            throw new KError('K9O_MISSING_PROJECT_CONTEXT', 'policies operations require projectSlug bound on the client');
        }
        return $this->config->projectSlug;
    }

    /** GET /@<slug>/policy — the currently active policy (data is null when none is published). */
    public function current(): Envelope
    {
        $slug = $this->requireProjectSlug();
        return HttpTransport::request($this->config, 'GET', UrlGrammar::projectPath($slug, 'policy'));
    }

    public function list(?string $status = null): Envelope
    {
        $slug = $this->requireProjectSlug();
        $q = $status !== null ? ['status' => $status] : [];
        return HttpTransport::request($this->config, 'GET', UrlGrammar::projectPath($slug, 'policies'), null, $q);
    }

    /**
     * POST /@<slug>/policies — create a draft bundle from a policy document.
     *
     * @param array<string, mixed> $policy
     * @param 'visual'|'json'|'unspecified'|null $editorMode
     */
    public function create(array $policy, mixed $rules = null, ?string $editorMode = null): Envelope
    {
        $slug = $this->requireProjectSlug();
        return HttpTransport::request($this->config, 'POST', UrlGrammar::projectPath($slug, 'policies'), self::body($policy, $rules, $editorMode));
    }

    /**
     * POST /@<slug>/policies/validate — lint a candidate policy document without persisting.
     *
     * @param array<string, mixed> $policy
     */
    public function validate(array $policy, mixed $rules = null): Envelope
    {
        $slug = $this->requireProjectSlug();
        return HttpTransport::request($this->config, 'POST', UrlGrammar::projectPath($slug, 'policies/validate'), self::body($policy, $rules, null));
    }

    public function get(string $bundleId): Envelope
    {
        $slug = $this->requireProjectSlug();
        return HttpTransport::request($this->config, 'GET', UrlGrammar::projectPath($slug, 'policies/' . rawurlencode($bundleId)));
    }

    /**
     * PATCH /@<slug>/policies/<id> — replace a draft bundle's policy document. Published bundles cannot be patched.
     *
     * @param array<string, mixed> $policy
     * @param 'visual'|'json'|'unspecified'|null $editorMode
     */
    public function update(string $bundleId, array $policy, mixed $rules = null, ?string $editorMode = null): Envelope
    {
        $slug = $this->requireProjectSlug();
        return HttpTransport::request($this->config, 'PATCH', UrlGrammar::projectPath($slug, 'policies/' . rawurlencode($bundleId)), self::body($policy, $rules, $editorMode));
    }

    /**
     * @param array<string, mixed> $policy
     * @return array<string, mixed>
     */
    private static function body(array $policy, mixed $rules, ?string $editorMode): array
    {
        $body = ['policy' => $policy === [] ? new \stdClass() : $policy];
        if ($rules !== null) $body['rules'] = $rules;
        if ($editorMode !== null) $body['editor_mode'] = $editorMode;
        return $body;
    }

    /** Delete a draft bundle. Published bundles cannot be deleted. */
    public function delete(string $bundleId): Envelope
    {
        $slug = $this->requireProjectSlug();
        return HttpTransport::request($this->config, 'DELETE', UrlGrammar::projectPath($slug, 'policies/' . rawurlencode($bundleId)));
    }

    public function publish(string $bundleId): Envelope
    {
        $slug = $this->requireProjectSlug();
        return HttpTransport::request($this->config, 'POST', UrlGrammar::projectPath($slug, 'policies/' . rawurlencode($bundleId) . '/publish'));
    }
}
