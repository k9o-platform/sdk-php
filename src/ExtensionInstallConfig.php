<?php

declare(strict_types=1);

namespace K9o;

/**
 * $client->extensions->installConfig: a person reads and writes an installed extension's declared settings.
 * `list` and `set` answer `['install_id', 'extension_slug', 'revision', 'manifest_version', 'items' => [...]]`; `get` and `setKey`
 * answer the same with one `item` instead of `items`. An item is `['key', 'declaration', 'stored', 'effective', 'needs_review']`.
 */
final class ExtensionInstallConfig
{
    public function __construct(private readonly HttpClientConfig $config) {}

    /** Every declared setting with its stored and effective value. Errors: 401, 403 `K9O_EXTENSION_PERMISSION_DENIED`, 404 `K9O_NOT_FOUND`. */
    public function list(string $slug): Envelope
    {
        return HttpTransport::request($this->config, 'GET', $this->base('installConfig.list', $slug));
    }

    /**
     * Write several settings in one transaction, against the revision you read. Errors: 400 `K9O_INVALID_FIELD_VALUE`
     * (nothing written), 401, 403 `K9O_EXTENSION_PERMISSION_DENIED`, 404 `K9O_NOT_FOUND`, 409 `K9O_STATE_CONFLICT` (the
     * revision moved: read again and retry).
     *
     * @param array{expectedRevision: int, values: array<string, mixed>} $input `values` holds at least one setting key
     */
    public function set(string $slug, array $input): Envelope
    {
        $op = 'installConfig.set';
        $path = $this->base($op, $slug);
        Options::check($input, ['expectedRevision', 'values'], $op);
        $revision = ExtensionChecks::revision($op, $input['expectedRevision'] ?? null);
        $values = $input['values'] ?? null;
        if (!is_array($values) || $values === [] || array_is_list($values)) {
            throw ExtensionChecks::refuse($op, 'values', 'required', 'values must be an object of at least one setting key to value');
        }
        return HttpTransport::request($this->config, 'PUT', $path, ['expected_revision' => $revision, 'values' => $values]);
    }

    /** One declared setting. Errors: 401, 403 `K9O_EXTENSION_PERMISSION_DENIED`, 404 `K9O_NOT_FOUND` (also an undeclared key). */
    public function get(string $slug, string $key): Envelope
    {
        $op = 'installConfig.get';
        $path = $this->base($op, $slug);
        return HttpTransport::request($this->config, 'GET', $path . '/' . ExtensionChecks::segment($op, 'key', $key));
    }

    /**
     * Write one setting against the revision you read. Errors as `set`.
     *
     * @param array{expectedRevision: int, value: mixed} $input `value` is the declared type's JSON (null is a value; leaving the key out is refused)
     */
    public function setKey(string $slug, string $key, array $input): Envelope
    {
        $op = 'installConfig.setKey';
        $path = $this->base($op, $slug);
        $k = ExtensionChecks::segment($op, 'key', $key);
        Options::check($input, ['expectedRevision', 'value'], $op);
        $revision = ExtensionChecks::revision($op, $input['expectedRevision'] ?? null);
        if (!array_key_exists('value', $input)) {
            throw ExtensionChecks::refuse($op, 'value', 'required', 'value is required (the declared type\'s JSON)');
        }
        return HttpTransport::request($this->config, 'PUT', $path . '/' . $k, ['expected_revision' => $revision, 'value' => $input['value']]);
    }

    private function base(string $op, string $slug): string
    {
        $p = Vault::requireProjectSlug($this->config, 'extensions');
        return UrlGrammar::projectPath($p, 'extensions-admin/' . ExtensionChecks::segment($op, 'slug', $slug) . '/install-config');
    }
}
