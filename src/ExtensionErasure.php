<?php

declare(strict_types=1);

namespace K9o;

/** $client->extensions->erasure: what an open erasure delivery matches in the extension's declared data. */
final class ExtensionErasure
{
    public function __construct(private readonly HttpClientConfig $config) {}

    /**
     * What an open erasure delivery matches in the extension's declared tables and collections. Call it with the plugin
     * token sent with the delivery. Errors: 401, 403 `K9O_EXTENSION_PERMISSION_DENIED`, 404 `K9O_NOT_FOUND` (unknown,
     * settled or past its deadline).
     */
    public function matches(string $slug, string $deliveryId): Envelope
    {
        $op = 'erasure.matches';
        $p = Vault::requireProjectSlug($this->config, 'extensions');
        $ext = ExtensionChecks::segment($op, 'slug', $slug);
        $d = ExtensionChecks::segment($op, 'deliveryId', $deliveryId);
        return HttpTransport::request($this->config, 'GET', UrlGrammar::projectPath($p, 'extensions/' . $ext . '/erasure/' . $d . '/matches'));
    }
}
