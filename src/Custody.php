<?php

declare(strict_types=1);

namespace K9o;

/**
 * Key custody — $client->custody.
 *
 *   status()    GET /@<slug>/custody/status
 *   trust()     GET /@<slug>/vault/custody-trust
 *
 * Read-only; project admins and auditors only (another role answers 403, a non-member 404). `data` holds `mode`,
 * `attached`, `provider` (`platform`, `external_kms`, `hsm` or null), `last_job` (null or `kind`, `status`,
 * `completed_at`) and `hsm`. `hsm` is null unless `provider` is `hsm`; then it holds `vendor`, `cluster_id`, `region`,
 * `attestation` (`status`, `verified_at`) and `keys`, and `attestation` and `keys` are null for now. An answer without
 * an `hsm` key reads as `hsm` null. An attached project whose key manager cannot answer gives 502 K9O_UPSTREAM_UNAVAILABLE.
 * Changing custody is done in the Console.
 */
final class Custody
{
    public function __construct(private readonly HttpClientConfig $config) {}

    /** The project's key custody: mode, whether a provider is attached, the last job and HSM details. */
    public function status(): Envelope
    {
        $slug = Studio::requireProjectSlug($this->config, 'custody');
        $envelope = HttpTransport::request($this->config, 'GET', UrlGrammar::projectPath($slug, 'custody/status'));
        if (is_array($envelope->data) && !array_key_exists('hsm', $envelope->data)) {
            return new Envelope($envelope->data + ['hsm' => null], $envelope->meta);
        }
        return $envelope;
    }

    /**
     * What your key service's trust must name before you attach your own key: `data` is `['external_id', 'tenant_subject']`
     * plus `aws_principal` or `tenant_issuer` when the deployment has one (absent otherwise). The first read creates the
     * project's `external_id`; every later read returns the same value. Needs PROJECT_ADMIN and a person's credential.
     * Errors: 403 `K9O_RBAC_DENY` (other credential or role), 410 `K9O_PROJECT_ZEROIZED`, 502 `K9O_UPSTREAM_UNAVAILABLE`.
     */
    public function trust(): Envelope
    {
        $slug = Studio::requireProjectSlug($this->config, 'custody');
        return HttpTransport::request($this->config, 'GET', UrlGrammar::projectPath($slug, 'vault/custody-trust'));
    }
}
