<?php

declare(strict_types=1);

namespace K9o;

/**
 * Key inventory — $client->keys: the encryption keys that wrap the project's data keys, as metadata. No key
 * material is ever returned, and neither is the identifier of your external key (use `externalKeyFingerprint` to
 * match it).
 *
 *   list($status)        GET  /@<slug>/vault/keys[?status=all]
 *   get($keyId)         GET  /@<slug>/vault/keys/<key id>
 *   rotate($keyId, $options)  POST /@<slug>/vault/keys/<key id>/rotate
 *
 * A key is `['id', 'version', 'status', 'custody_mode', 'created_at', 'rotated_at', 'byok_ref', 'hyok_ref']`:
 *   - `status`: `active` (new data keys are wrapped under it), `rotating` or `revoked` (rotated out).
 *   - `custody_mode`: `PLATFORM_MANAGED`, `SKR`, `BYOK` or `HYOK`.
 *   - `byok_ref` `['provider', 'region', 'external_key_fingerprint']` for your own key (BYOK); `hyok_ref`
 *     `['cluster_id', 'cluster_name', 'external_key_fingerprint']` for a key held in your HSM cluster (HYOK); otherwise null.
 *
 * Reading needs the PROJECT_ADMIN or PROJECT_AUDITOR project role; rotating needs PROJECT_ADMIN and a fresh step-up
 * proof. Only a person's credential works: end-user, extension, service and workload tokens are refused
 * (403 `K9O_TRUST_ZONE_VIOLATION`).
 */
final class Keys
{
    public function __construct(private readonly HttpClientConfig $config) {}

    /**
     * GET /@<slug>/vault/keys: `data` is `['items' => [...]]`; the list is not paged. By default only the active key is
     * listed; pass `'all'` to add the rotating and revoked versions.
     *
     * @param string|null $status `active` (default) or `all`
     */
    public function list(?string $status = null): Envelope
    {
        $path = DatasetChecks::path($this->config, 'keys', 'vault/keys');
        if ($status !== null && !in_array($status, ['active', 'all'], true)) {
            throw DatasetChecks::invalid('status must be active or all', ['field' => 'status']);
        }
        $r = HttpTransport::request($this->config, 'GET', $path, null, $status !== null ? ['status' => $status] : []);
        if (is_array($r->data) && array_key_exists('next_cursor', $r->data)) {
            $data = $r->data;
            unset($data['next_cursor']); // the list is unpaged; a cursor the gateway may still send is not exposed
            return new Envelope($data, $r->meta);
        }
        return $r;
    }

    /** GET /@<slug>/vault/keys/<key id>: one key by its id (`vkey_...`). */
    public function get(string $keyId): Envelope
    {
        return HttpTransport::request($this->config, 'GET', $this->keyPath($keyId, ''));
    }

    /**
     * POST /@<slug>/vault/keys/<key id>/rotate: create a new key version, re-wrap every data key under it and make it
     * active; the previous version is revoked. `data` is `['key_id', 'previous_version', 'new_version', 'status' => 'rotated']`.
     * Writes to the project's encrypted data wait while it runs.
     *
     * A rotation needs a step-up proof. The first request carries none; the gateway answers 401
     * `K9O_STEP_UP_REQUIRED` with a challenge. Pass `stepUp`, a callable
     * `fn (StepUpChallenge $challenge, string $http_method, string $url): array` that makes the proof and returns
     * `['method' => 'webauthn'|'dpop', 'proof' => <the method's proof as an object>]` (`['jws' => ...]` for dpop,
     * `['response' => ...]` for webauthn; a string is refused). The SDK sends the same request again,
     * once, with the header `x-k9o-step-up-proof` (base64url, no padding, of `{scope_set_root, nonce, method, proof}`
     * with the challenge's `scopeSetRoot` and `nonce` echoed). `$http_method` and `$url` are the request being made:
     * a DPoP proof binds to them. The SDK makes no proof itself and never logs one. The challenge lives 120 seconds
     * (`maxAgeSec`) and is single use, so make the proof when the hook is called. If the hook throws, its exception
     * propagates and nothing is sent. A refusal of the second request, including a second 401, is thrown as it is:
     * there is no third request.
     *
     * Without `stepUp` the 401 is thrown as a KError; the challenge is on `$e->stepUp()` (a `StepUpChallenge`) and in
     * `$e->context['step_up']`.
     *
     * Other refusals arrive as KError:
     *   - 401 `K9O_STEP_UP_PROOF_MALFORMED`: the proof could not be read (a generic answer; it says nothing more).
     *   - 409 `K9O_STATE_CONFLICT`: `context['reason']` is `key_not_active` (only the active key rotates) or
     *     `rotation_in_flight` (one rotation at a time per project).
     *   - 429 `K9O_RATE_LIMITED` with `context['reason'] === 'rotation_rate_cap'`: at most 3 rotations in a rolling 24
     *     hours. `$e->retryAfterSec` holds the wait in seconds, from `Retry-After` (or the body's `retryAfterSec`).
     *   - 403 `K9O_TRUST_ZONE_VIOLATION`: the credential is not a person's.
     *
     * A rotation is not retried by the SDK beyond the one step-up retry.
     *
     * @param array{stepUp?: callable(StepUpChallenge, string, string): array{method: string, proof: array<string, mixed>}} $options
     */
    public function rotate(string $keyId, array $options = []): Envelope
    {
        foreach (array_keys($options) as $k) {
            if ($k !== 'stepUp') {
                throw DatasetChecks::invalid(sprintf('unknown option "%s"; allowed: stepUp', (string) $k), ['option' => (string) $k]);
            }
        }
        $hook = $options['stepUp'] ?? null;
        if ($hook !== null && !is_callable($hook)) {
            throw DatasetChecks::invalid('stepUp must be a callable', ['field' => 'stepUp']);
        }
        $path = $this->keyPath($keyId, '/rotate');
        return StepUp::send($this->config, 'POST', $path, null, $hook);
    }

    private function keyPath(string $keyId, string $suffix): string
    {
        $seg = DatasetChecks::segment($keyId, 'keyId');
        return DatasetChecks::path($this->config, 'keys', 'vault/keys/' . $seg . $suffix);
    }
}
