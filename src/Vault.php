<?php

declare(strict_types=1);

namespace K9o;

/**
 * Vault namespace — Kibo's secrets surface,
 * mirrors the TypeScript SDK's `client.kibo.vault` composition.
 *
 * The PHP SDK ships only the REST `secrets` family — the opaque ZK-DEK
 * store/fetch (`vault.zkDeks`,) is a separate
 * native-binding surface shipped as its own package in the languages that
 * have it (go/kibo, ruby's k9o/kibo.rb, kotlin's k9o-kibo, swift's
 * K9OKibo, dotnet-kibo, java-kibo); PHP has no such package yet, so
 * `zkDeks` is intentionally not part of this namespace.
 *
 * Composition: $client->vault->secrets, $client->vault->wrappedKeys (the wrapped-keys download, see Vault\WrappedKeys).
 *
 * Read-only views of the project's key vault (project plane, no body):
 *
 *   status()              GET /@<slug>/vault
 *   ledgerSigningKeys()   GET /@<slug>/vault/ledger-signing-key
 */
final class Vault
{
    public readonly Vault\Secrets $secrets;
    public readonly Vault\WrappedKeys $wrappedKeys;

    public function __construct(private readonly HttpClientConfig $config)
    {
        $this->secrets = new Vault\Secrets($config);
        $this->wrappedKeys = new Vault\WrappedKeys($config);
    }

    /**
     * The vault summary. `data` holds `custody_mode` and `ledger_event_count` (always present), and `active_key_id`,
     * `active_since`, `last_key_rotation`, `attestation`, `byok_ref`, `hyok_ref` and `last_completed_job`; a field the key
     * service leaves out reads as null.
     * Errors: 401, 403, 404 `K9O_NOT_FOUND`, 502 `K9O_UPSTREAM_UNAVAILABLE`.
     */
    public function status(): Envelope
    {
        $slug = self::requireProjectSlug($this->config, 'vault');
        $r = HttpTransport::request($this->config, 'GET', UrlGrammar::projectPath($slug, 'vault'));
        if (!is_array($r->data)) {
            return $r;
        }
        $data = $r->data;
        foreach (['active_key_id', 'active_since', 'last_key_rotation', 'attestation', 'byok_ref', 'hyok_ref', 'last_completed_job'] as $field) {
            $data[$field] ??= null;
        }
        return new Envelope($data, $r->meta);
    }

    /**
     * The public keys that verify the project's signed audit ledger, the active one and the retired ones. `data` is
     * `['keys' => [['key_id', 'algorithm', 'public_key_pem', 'effective_from', 'effective_to'], ...]]`; `effective_to` is
     * null while the key is the active one. An answer without `keys` reads as an empty list.
     * Errors: 401, 502 `K9O_UPSTREAM_UNAVAILABLE`.
     */
    public function ledgerSigningKeys(): Envelope
    {
        $slug = self::requireProjectSlug($this->config, 'vault');
        $r = HttpTransport::request($this->config, 'GET', UrlGrammar::projectPath($slug, 'vault/ledger-signing-key'));
        $keys = is_array($r->data) && is_array($r->data['keys'] ?? null) ? $r->data['keys'] : [];
        return new Envelope(['keys' => $keys], $r->meta);
    }

    /** @internal shared by Vault\Secrets (and any future vault sub-namespace). */
    public static function requireProjectSlug(HttpClientConfig $config, string $surface): string
    {
        if ($config->projectSlug === null || $config->projectSlug === '') {
            throw new KError(
                'K9O_MISSING_PROJECT_CONTEXT',
                $surface . ' operations require projectSlug bound on the client'
            );
        }
        return $config->projectSlug;
    }
}
