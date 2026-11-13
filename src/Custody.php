<?php

declare(strict_types=1);

namespace K9o;

/**
 * Key custody — $client->custody.
 *
 *   status()    GET /@<slug>/custody/status
 *
 * Read-only; project admins and auditors only (another role answers 403, a non-member 404). `data` holds `mode`,
 * `attached`, `provider` (`platform`, `external_kms`, `hsm` or null), `lastJob` (null or `kind`, `status`,
 * `completedAt`) and `hsm`. `hsm` is null unless `provider` is `hsm`; then it holds `vendor`, `clusterId`, `region`,
 * `attestation` (`status`, `verifiedAt`) and `keys`, and `attestation` and `keys` are null for now. An answer without
 * an `hsm` key reads as `hsm` null. An attached project whose key manager cannot answer gives 502 K9O_UPSTREAM_UNAVAILABLE.
 * Changing custody is done in the Console.
 */
final class Custody
{
    public function __construct(private readonly HttpClientConfig $config) {}

    /** The project's key custody: mode, whether a provider is attached, the last job and HSM details. */
    public function status(): Envelope
    {
        $slug = Studio::require_project_slug($this->config, 'custody');
        $envelope = HttpTransport::request($this->config, 'GET', UrlGrammar::project_path($slug, 'custody/status'));
        if (is_array($envelope->data) && !array_key_exists('hsm', $envelope->data)) {
            return new Envelope($envelope->data + ['hsm' => null], $envelope->meta);
        }
        return $envelope;
    }
}
