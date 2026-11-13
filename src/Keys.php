<?php

declare(strict_types=1);

namespace K9o;

/**
 * Key inventory — $client->keys: the encryption keys that wrap the project's data keys, as metadata. No key
 * material is ever returned, and neither is the identifier of your external key (use `externalKeyFingerprint` to
 * match it).
 *
 *   list($status)        GET  /@<slug>/vault/keys[?status=all]
 *   get($key_id)         GET  /@<slug>/vault/keys/<key id>
 *   rotate($key_id, $options)  POST /@<slug>/vault/keys/<key id>/rotate
 *
 * A key is `['id', 'version', 'status', 'custodyMode', 'createdAt', 'rotatedAt', 'byokRef', 'hyokRef']`:
 *   - `status`: `active` (new data keys are wrapped under it), `rotating` or `revoked` (rotated out).
 *   - `custodyMode`: `PLATFORM_MANAGED`, `SKR`, `BYOK` or `HYOK`.
 *   - `byokRef` `['provider', 'region', 'externalKeyFingerprint']` for your own key (BYOK); `hyokRef`
 *     `['clusterId', 'clusterName', 'externalKeyFingerprint']` for a key held in your HSM cluster (HYOK); otherwise null.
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
        if (is_array($r->data) && array_key_exists('nextCursor', $r->data)) {
            $data = $r->data;
            unset($data['nextCursor']); // the list is unpaged; a cursor the gateway may still send is not exposed
            return new Envelope($data, $r->meta);
        }
        return $r;
    }

    /** GET /@<slug>/vault/keys/<key id>: one key by its id (`vkey_...`). */
    public function get(string $key_id): Envelope
    {
        return HttpTransport::request($this->config, 'GET', $this->key_path($key_id, ''));
    }

    /**
     * POST /@<slug>/vault/keys/<key id>/rotate: create a new key version, re-wrap every data key under it and make it
     * active; the previous version is revoked. `data` is `['keyId', 'previousVersion', 'newVersion', 'status' => 'rotated']`.
     * Writes to the project's encrypted data wait while it runs.
     *
     * A rotation needs a step-up proof. The first request carries none; the gateway answers 401
     * `K9O_STEP_UP_REQUIRED` with a challenge. Pass `step_up`, a callable
     * `fn (StepUpChallenge $challenge, string $http_method, string $url): array` that makes the proof and returns
     * `['method' => 'webauthn'|'dpop'|'mtls', 'proof' => '<the method's proof>']`. The SDK sends the same request again,
     * once, with the header `x-k9o-step-up-proof` (base64url, no padding, of `{scopeSetRoot, nonce, method, proof}`
     * with the challenge's `scopeSetRoot` and `nonce` echoed). `$http_method` and `$url` are the request being made:
     * a DPoP proof binds to them. The SDK makes no proof itself and never logs one. The challenge lives 120 seconds
     * (`max_age_sec`) and is single use, so make the proof when the hook is called. If the hook throws, its exception
     * propagates and nothing is sent. A refusal of the second request, including a second 401, is thrown as it is:
     * there is no third request.
     *
     * Without `step_up` the 401 is thrown as a KError; the challenge is on `$e->step_up()` (a `StepUpChallenge`) and in
     * `$e->context['stepUp']`.
     *
     * Other refusals arrive as KError:
     *   - 401 `K9O_STEP_UP_PROOF_MALFORMED`: the proof could not be read (a generic answer; it says nothing more).
     *   - 409 `K9O_STATE_CONFLICT`: `context['reason']` is `key_not_active` (only the active key rotates) or
     *     `rotation_in_flight` (one rotation at a time per project).
     *   - 429 `K9O_RATE_LIMITED` with `context['reason'] === 'rotation_rate_cap'`: at most 3 rotations in a rolling 24
     *     hours. `$e->retry_after_sec` holds the wait in seconds, from `Retry-After` (or the body's `retryAfterSec`).
     *   - 403 `K9O_TRUST_ZONE_VIOLATION`: the credential is not a person's.
     *
     * A rotation is not retried by the SDK beyond the one step-up retry.
     *
     * @param array{step_up?: callable(StepUpChallenge, string, string): array{method: string, proof: string}} $options
     */
    public function rotate(string $key_id, array $options = []): Envelope
    {
        foreach (array_keys($options) as $k) {
            if ($k !== 'step_up') {
                throw DatasetChecks::invalid(sprintf('unknown option "%s"; allowed: step_up', (string) $k), ['option' => (string) $k]);
            }
        }
        $hook = $options['step_up'] ?? null;
        if ($hook !== null && !is_callable($hook)) {
            throw DatasetChecks::invalid('step_up must be a callable', ['field' => 'step_up']);
        }
        $path = $this->key_path($key_id, '/rotate');
        try {
            return HttpTransport::request($this->config, 'POST', $path);
        } catch (KError $e) {
            $challenge = $e->status === 401 ? $e->step_up() : null;
            if ($hook === null || $challenge === null) {
                throw $e;
            }
            $url = rtrim(Region::resolve($this->config), '/') . $path;
            $answer = $hook($challenge, 'POST', $url);
            $method = is_array($answer) ? ($answer['method'] ?? null) : null;
            $proof = is_array($answer) ? ($answer['proof'] ?? null) : null;
            if (!is_string($method) || $method === '' || !is_string($proof) || $proof === ''
                || ($challenge->methods !== [] && !in_array($method, $challenge->methods, true))) {
                throw DatasetChecks::invalid('step_up must return [\'method\' => one of the offered methods, \'proof\' => the proof]', ['field' => 'step_up', 'offered' => $challenge->methods]);
            }
            $json = json_encode(['scopeSetRoot' => $challenge->scope_set_root, 'nonce' => $challenge->nonce, 'method' => $method, 'proof' => $proof], JSON_UNESCAPED_SLASHES);
            $header = rtrim(strtr(base64_encode((string) $json), '+/', '-_'), '=');
            return HttpTransport::request($this->config, 'POST', $path, null, [], ['x-k9o-step-up-proof' => $header]);
        }
    }

    private function key_path(string $key_id, string $suffix): string
    {
        $seg = DatasetChecks::segment($key_id, 'key_id');
        return DatasetChecks::path($this->config, 'keys', 'vault/keys/' . $seg . $suffix);
    }
}
