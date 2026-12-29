<?php

declare(strict_types=1);

namespace K9o\Vault;

use K9o\Envelope;
use K9o\HttpClientConfig;
use K9o\HttpTransport;
use K9o\KError;
use K9o\StepUp;
use K9o\StepUpChallenge;
use K9o\DatasetChecks;
use K9o\UrlGrammar;
use K9o\Vault;

/**
 * $client->vault->secrets->* - the typed secrets surface.
 * Full family: list /
 * get / create / revealChallenge / reveal / update / rotate / move /
 * delete. The same surface as the TypeScript SDK's `vault.secrets`.
 *
 * `region` is OPTIONAL on every named-secret operation: the gateway ignores
 * any caller-supplied region and uses its own. It is sent on the query
 * string only when the caller passes one (never by `get`).
 *
 * PHP idiom: camelCase methods + throw K9o\KError + Envelope return,
 * matching Studio\Workflows / Gate / Compute\Llms.
 */
final class Secrets
{
    private const MAX_GET_PAGES = 20;

    public function __construct(private readonly HttpClientConfig $config) {}

    /**
     * List secrets (metadata only — never lists ciphertext).
     * `GET /@<projectSlug>/vault/secrets`.
     */
    public function list(?string $prefix = null, ?string $cursor = null, ?int $limit = null): Envelope
    {
        $slug = Vault::requireProjectSlug($this->config, 'vault.secrets');
        $query = [];
        if ($prefix !== null) $query['prefix'] = $prefix;
        if ($cursor !== null) $query['cursor'] = $cursor;
        if ($limit !== null) $query['limit'] = (string) $limit;
        return HttpTransport::request(
            $this->config, 'GET', UrlGrammar::projectPath($slug, 'vault/secrets'), null, $query
        );
    }

    /**
     * Read a secret's metadata (never its value - use `revealChallenge` +
     * `reveal` for that).
     *
     * `GET /@<projectSlug>/vault/secrets/<name>` is a reveal and always
     * demands an `X-K9O-Reveal-Challenge` header, so metadata is read from
     * the list route: list with the exact name as `prefix` (limit 100,
     * following `nextCursor` for up to 20 pages) and return the secret whose
     * `name` equals `$name`. Throws `KError` `K9O_NOT_FOUND` (status 404)
     * when none matches. `$region` is accepted for symmetry and not sent.
     */
    public function get(string $name, ?string $region = null): Envelope
    {
        $cursor = null;
        for ($page = 0; $page < self::MAX_GET_PAGES; $page++) {
            $env = $this->list($name, $cursor, 100);
            $data = is_array($env->data) ? $env->data : [];
            foreach ($data['secrets'] ?? [] as $secret) {
                if (is_array($secret) && ($secret['name'] ?? null) === $name) {
                    return new Envelope($secret, $env->meta);
                }
            }
            $next = $data['next_cursor'] ?? null;
            if (!is_string($next) || $next === '') break;
            $cursor = $next;
        }
        throw new KError(
            'K9O_NOT_FOUND',
            "No secret named '" . $name . "' in this project.",
            ['name' => $name],
            null,
            404
        );
    }

    /**
     * Create a secret under the caller's own auth.
     * `POST /@<projectSlug>/vault/secrets/<name>` (+ `region` when given) -> the
     * `sec_<base62>` summary.
     *
     * `$value` is the caller-facing plaintext; this method base64-encodes
     * it for the wire.
     *
     * @param array{kind: string, principals?: array<int, string>, roles?: array<int, string>}|null $visibility
     * @param array<string, string>|null $metadata
     */
    public function create(string $name, string $value, ?string $region = null, ?array $visibility = null, ?array $metadata = null): Envelope
    {
        $slug = Vault::requireProjectSlug($this->config, 'vault.secrets');
        $body = ['value' => self::encodeValue($value)];
        if ($visibility !== null) $body['visibility'] = $visibility;
        if ($metadata !== null) $body['metadata'] = $metadata;
        return HttpTransport::request(
            $this->config, 'POST',
            UrlGrammar::projectPath($slug, self::pathFor($name)),
            $body, self::regionQuery($region)
        );
    }

    /**
     * Mint a single-use reveal challenge — present it as
     * `X-K9O-Reveal-Challenge` on the immediately-following `reveal()`
     * call. `POST .../<name>?op=reveal-challenge`.
     */
    public function revealChallenge(string $name, ?string $region = null): Envelope
    {
        $slug = Vault::requireProjectSlug($this->config, 'vault.secrets');
        return HttpTransport::request(
            $this->config, 'POST',
            UrlGrammar::projectPath($slug, self::pathFor($name)),
            null, self::regionQuery($region, 'reveal-challenge')
        );
    }

    /** The header that carries a person's browser-approved hand-off proof. */
    public const STEP_UP_HANDOFF_HEADER = 'x-k9o-step-up-handoff';

    /**
     * Reveal a secret's plaintext value using a single-use challenge from
     * `revealChallenge()`. `GET .../<name>` with
     * `X-K9O-Reveal-Challenge`. Decodes the wire's base64 `value` back to
     * plaintext (the reveal response's `value` is base64,
     * symmetric with `create`'s encode) — the caller-facing API
     * always deals in plaintext, never base64.
     *
     * The reveal needs a fresh step-up. Without a proof it throws 401
     * `K9O_STEP_UP_REQUIRED` (the challenge is `$e->stepUp()`). The gateway checks
     * this before the reveal challenge is used, so the reveal challenge stays
     * unspent: prove, then reveal again with the SAME challenge (do not mint a
     * new one). A 401 whose context marks the step-up unsatisfiable (reason
     * `secret_id_unresolved`) has no challenge to answer and is thrown as it is.
     *
     * `$stepUp` is the same hook as `keys->rotate`: on the 401 it is called once
     * and the same GET is sent once more with the same `X-K9O-Reveal-Challenge`
     * and the `x-k9o-step-up-proof` header. `$stepUpHandoff` is a person's
     * browser-approved hand-off proof (action `vault.reveal`), sent once in
     * `x-k9o-step-up-handoff`. Either way the proof is one try: whatever the
     * gateway answers (a second 401 or `K9O_STEP_UP_PROOF_MALFORMED` included)
     * is thrown or returned. The step-up challenge expires (`maxAgeSec`), so
     * approve promptly. Both together, or a hand-off that is not
     * `[A-Za-z0-9_-]{16,512}`, throw `K9O_INVALID_FIELD_VALUE` before any
     * request. The proof is never logged or put into an error, and the reveal challenge, the hand-off and every header
     * list on the way to the wire are `#[\SensitiveParameter]`, so an exception's trace shows them masked. A redirect to
     * another origin is refused (`K9O_REDIRECT_REFUSED`) before anything is sent there.
     *
     * @param (callable(StepUpChallenge, string, string): array{method: string, proof: array<string, mixed>})|null $stepUp
     */
    public function reveal(string $name, #[\SensitiveParameter] string $challenge, ?string $region = null, ?callable $stepUp = null, #[\SensitiveParameter] ?string $stepUpHandoff = null): Envelope
    {
        if ($stepUpHandoff !== null) {
            if ($stepUp !== null) {
                throw DatasetChecks::invalid('kibo.vault.secrets.reveal: stepUp and stepUpHandoff cannot be used together: a request proves in one way', ['field' => 'stepUpHandoff']);
            }
            if (preg_match('/\A[A-Za-z0-9_-]{16,512}\z/', $stepUpHandoff) !== 1) {
                throw DatasetChecks::invalid('kibo.vault.secrets.reveal: stepUpHandoff must be the proof string from the approved hand-off', ['field' => 'stepUpHandoff']);
            }
        }
        $slug = Vault::requireProjectSlug($this->config, 'vault.secrets');
        $path = UrlGrammar::projectPath($slug, self::pathFor($name));
        $query = self::regionQuery($region);
        $headers = self::revealHeader($challenge);
        if ($stepUpHandoff !== null) {
            $headers[self::STEP_UP_HANDOFF_HEADER] = $stepUpHandoff;
        }
        try {
            $envelope = HttpTransport::request($this->config, 'GET', $path, null, $query, $headers);
        } catch (KError $e) {
            $stepChallenge = $e->status === 401 ? $e->stepUp() : null;
            if ($stepUp === null || $stepChallenge === null) {
                throw $e;
            }
            $proof = StepUp::proofHeader($this->config, 'GET', $path, $stepChallenge, $stepUp, 'kibo.vault.secrets.reveal');
            // Exactly once, with the same reveal challenge: whatever this answers is final.
            $envelope = HttpTransport::request($this->config, 'GET', $path, null, $query, self::revealHeader($challenge) + ['x-k9o-step-up-proof' => $proof]);
        }
        $data = $envelope->data;
        if (is_array($data) && isset($data['value']) && is_string($data['value'])) {
            $data['value'] = self::decodeValue($data['value']);
        }
        return new Envelope($data, $envelope->meta);
    }

    /**
     * Update a secret's value (bumps version) — owner-only.
     * `PUT .../<name>`.
     *
     * Returns only `{id, name, version}`, narrower than a full
     * `SecretSummary`.
     * Call `get()` after if the full summary is needed. `$value` is
     * base64-encoded for the wire, same as `create`.
     *
     * @param array<string, string>|null $metadata
     */
    public function update(string $name, string $value, ?string $region = null, ?array $metadata = null): Envelope
    {
        $slug = Vault::requireProjectSlug($this->config, 'vault.secrets');
        $body = ['value' => self::encodeValue($value)];
        if ($metadata !== null) $body['metadata'] = $metadata;
        return HttpTransport::request(
            $this->config, 'PUT',
            UrlGrammar::projectPath($slug, self::pathFor($name)),
            $body, self::regionQuery($region)
        );
    }

    /**
     * Rotate a secret's wrapping key (re-wraps under a fresh `kid`;
     * content unchanged) — owner-only. `POST .../<name>?op=rotate`.
     *
     * Response shape: `{id, name, version, rotatedAt,
     * ledgerSequenceNumber}`.
     */
    public function rotate(string $name, ?string $region = null): Envelope
    {
        $slug = Vault::requireProjectSlug($this->config, 'vault.secrets');
        return HttpTransport::request(
            $this->config, 'POST',
            UrlGrammar::projectPath($slug, self::pathFor($name)),
            null, self::regionQuery($region, 'rotate')
        );
    }

    /**
     * Move (rename) a secret's hierarchical path — owner-only.
     * `POST .../<name>?op=move`.
     *
     * Response shape: `{id, name, event}`. `event` is the string
     * `"SECRET_PATH_CHANGED"` — treated as a plain string, not a closed enum.
     */
    public function move(string $name, string $newPath, ?string $region = null): Envelope
    {
        $slug = Vault::requireProjectSlug($this->config, 'vault.secrets');
        return HttpTransport::request(
            $this->config, 'POST',
            UrlGrammar::projectPath($slug, self::pathFor($name)),
            ['new_path' => $newPath], self::regionQuery($region, 'move')
        );
    }

    /**
     * Retire a secret - owner-only. `DELETE .../<name>`; any 2xx is success
     * (204 No Content maps to a null `data`).
     */
    public function delete(string $name, ?string $region = null): Envelope
    {
        $slug = Vault::requireProjectSlug($this->config, 'vault.secrets');
        return HttpTransport::request(
            $this->config, 'DELETE',
            UrlGrammar::projectPath($slug, self::pathFor($name)),
            null, self::regionQuery($region)
        );
    }

    /**
     * Build the `vault/secrets/<name>` sub-resource path, matching the TS
     * reference's `encodeURIComponent` — `rawurlencode` also percent-encodes
     * `/`, so a hierarchical name like `db/pw` becomes `db%2Fpw` (the
     * gateway addresses the whole hierarchical name as a single path
     * segment). Exposed `public static` (rather than `private`) purely so
     * the exact wire encoding is directly unit-testable without a live
     * HTTP round-trip, matching HttpTransport's own
     * isRetryable/computeDelayMs testability pattern.
     */
    public static function pathFor(string $name): string
    {
        return 'vault/secrets/' . rawurlencode($name);
    }

    /**
     * Build the (optional) `op` + `region` query for a named-secret
     * operation. `region` is sent only when the caller passes a non-empty
     * one. `op` (when present) is ordered first to match the TS reference's
     * query shape.
     *
     * @return array<string, string>
     */
    public static function regionQuery(?string $region = null, ?string $op = null): array
    {
        $query = $op !== null ? ['op' => $op] : [];
        if ($region !== null && $region !== '') {
            $query['region'] = $region;
        }
        return $query;
    }

    /**
     * Build the single-use `X-K9O-Reveal-Challenge` header presented on
     * `reveal()`. Exposed `public static` for direct unit testing.
     *
     * @return array<string, string>
     */
    public static function revealHeader(string $challenge): array
    {
        return ['X-K9O-Reveal-Challenge' => $challenge];
    }

    /**
     * UTF-8-safe base64 encode of a caller-facing plaintext `value` for
     * the wire - the vault-secrets wire `value` field is base64 in BOTH
     * directions. Exposed
     * `public static` for direct unit testing (round-trip with
     * `decodeValue`).
     */
    public static function encodeValue(string $plaintext): string
    {
        return base64_encode($plaintext);
    }

    /**
     * Inverse of {@see encodeValue} — decodes a revealed wire `value`
     * back to plaintext.
     */
    public static function decodeValue(string $wireValue): string
    {
        return base64_decode($wireValue);
    }
}
