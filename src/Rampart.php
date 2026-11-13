<?php

declare(strict_types=1);

namespace K9o;

/**
 * Rampart — $client->rampart.
 *
 *   classify($input, $label)               POST /@<slug>/rampart/classify
 *   jwks()                                 GET  /rampart/jwks (public, no project prefix, no credential sent)
 *   verify_receipt($receipt, $input, ...)  checks a receipt locally
 *
 * Rampart is advisory: it returns a verdict and blocks nothing; the caller decides what to do with it. It fails
 * closed in the sense that an unavailable classifier is an error (`K9O_RAMPART_CLASSIFIER_UNAVAILABLE`, HTTP 503),
 * never a pass. A long input is scored in overlapping windows and the highest injection score decides; past 16
 * windows the answer is 413 `K9O_RAMPART_INPUT_TOO_LONG` and carries no verdict.
 */
final class Rampart
{
    public const RECEIPT_TYP = 'k9o.rampart.classify.v1';

    /** @var array<string, array<string, mixed>> keys by kid, kept for the life of the client */
    private array $keys = [];
    private ?string $feed_issuer = null;

    public function __construct(private readonly HttpClientConfig $config) {}

    /**
     * Classify `$input` (an array that encodes as a JSON object). `$label` is optional context, 1 to 128 characters.
     *
     * @param array<string, mixed>|\stdClass $input
     * @throws KError `K9O_INVALID_FIELD_VALUE` before any request when `$input` is not an object (a string, number, bool,
     *         null or list); `K9O_RAMPART_CLASSIFIER_UNAVAILABLE` (503) when the classifier is down; `K9O_RAMPART_INPUT_TOO_LONG`
     *         (413, `context['reason']` is `rampart_input_too_long`) when the input needs more than 16 windows
     */
    public function classify(mixed $input, ?string $label = null): ClassifyResult
    {
        $slug = Studio::require_project_slug($this->config, 'rampart');
        if (!($input instanceof \stdClass) && (!is_array($input) || ($input !== [] && array_is_list($input)))) {
            throw new KError('K9O_INVALID_FIELD_VALUE', 'rampart->classify "input" must be an object (an array with string keys or a stdClass), not a string, number, list or null', ['field' => 'input', 'reason' => 'not_an_object']);
        }
        if ($label !== null) {
            $len = preg_match_all('/./su', $label);
            if ($len === false || $len < 1 || $len > 128) {
                throw new KError('K9O_INVALID_FIELD_VALUE', 'rampart->classify "label" must be 1 to 128 characters');
            }
        }
        $body = ['input' => $input === [] ? new \stdClass() : $input];
        if ($label !== null) {
            $body['label'] = $label;
        }
        $envelope = HttpTransport::request($this->config, 'POST', UrlGrammar::project_path($slug, 'rampart/classify'), $body);
        $d = $envelope->data;
        if (!is_array($d) || !is_string($d['classification'] ?? null) || !is_int($d['riskScore'] ?? null)
            || !is_int($d['confidence'] ?? null) || !is_array($d['categories'] ?? null)
            || !is_string($d['calibrationVersion'] ?? null) || !is_string($d['classificationReceipt'] ?? null)
            || (isset($d['projectId']) && !is_string($d['projectId']))) {
            throw new KError('K9O_INTERNAL_ERROR', 'Malformed rampart classify response');
        }
        return new ClassifyResult(
            $d['classification'],
            $d['riskScore'],
            $d['confidence'],
            array_values(array_map('strval', $d['categories'])),
            $d['calibrationVersion'],
            $d['classificationReceipt'],
            $d['projectId'] ?? null,
            $envelope->meta,
            is_int($d['windows'] ?? null) ? $d['windows'] : null
        );
    }

    /**
     * The receipt key feed: `['keys' => [...], 'issuer' => ...]`, each key a JWK with a `kid` and `issuer` the
     * deployment's receipt issuer (null when the feed does not advertise one). Public; no credential is sent.
     *
     * @return array{keys: list<array<string, mixed>>, issuer: ?string}
     * @throws KError when the feed cannot be read
     */
    public function jwks(): array
    {
        $url = rtrim(Region::resolve($this->config), '/') . '/rampart/jwks';
        $res = HttpTransport::send($this->config, 'GET', $url, ['accept: application/json'], null);
        if ($res['error'] !== '') {
            throw new KError('K9O_UPSTREAM_UNAVAILABLE', sprintf('Network error reaching %s: %s', $url, $res['error']), ['url' => $url]);
        }
        $parsed = json_decode($res['body'], true);
        if ($res['status'] < 200 || $res['status'] >= 300) {
            if (is_array($parsed) && is_string($parsed['code'] ?? null) && is_string($parsed['message'] ?? null)) {
                throw KError::fromWire($parsed, $res['status'], $res['request_id'] ?? null);
            }
            throw new KError('K9O_INTERNAL_ERROR', sprintf('Upstream returned %d with non-KError body', $res['status']), ['url' => $url, 'status' => $res['status']], null, $res['status'], $res['request_id'] ?? null);
        }
        if (!is_array($parsed) || !isset($parsed['keys']) || !is_array($parsed['keys'])) {
            throw new KError('K9O_INTERNAL_ERROR', 'Malformed rampart key feed', ['url' => $url], null, $res['status']);
        }
        $keys = [];
        foreach ($parsed['keys'] as $k) {
            if (is_array($k)) {
                $keys[] = $k;
            }
        }
        $issuer = is_string($parsed['issuer'] ?? null) && $parsed['issuer'] !== '' ? $parsed['issuer'] : null;
        return ['keys' => $keys, 'issuer' => $issuer];
    }

    /**
     * Check a receipt and return the verdict read from its signed claims.
     *
     * Checks, in this order, each failure a `RampartRefusal` with a `reason` and no verdict: the key named by the
     * header `kid` (from the key feed; a key carried in the receipt is never used), `alg` is EdDSA, `typ` is
     * `k9o.rampart.classify.v1`, the Ed25519 signature, then `iss`, `project_id`, the time window and finally that
     * `input_sha256` equals the SHA-256 of the canonical form of `$input` under the Kilimanjaro JCS code-point profile
     * (an input that cannot be canonicalised, such as one holding a fractional number, is refused as `input_hash`).
     *
     * The expected issuer is the one the key feed advertises, or the `issuer` option. The expected project is the
     * `project_id` option, else the project id carried by the `ClassifyResult` passed in; a bare receipt string with
     * neither is refused as `project_unknown`.
     *
     * Options:
     *   key_set         a key set you already fetched (`['keys' => [...], 'issuer' => ...]` or a list of JWKs); no fetch happens
     *   issuer          the expected `iss`; overrides the issuer in the key feed
     *   project_id      the expected project id; overrides the one carried by a `ClassifyResult`
     *   clock_skew_sec  seconds of tolerance on `iat` and `exp` (default 60)
     *   clock           a callable returning the current Unix time in seconds (tests)
     *
     * Without `key_set` the keys are fetched on first use and kept for the life of the client; an unknown `kid`
     * triggers one refetch.
     *
     * @param string|ClassifyResult $receipt
     * @param array<string, mixed>|\stdClass $input the exact input that was classified
     * @param array{key_set?: array<mixed>, issuer?: string, project_id?: string, clock_skew_sec?: int, clock?: callable} $options
     * @throws RampartRefusal
     * @throws KError when the key feed has to be fetched and cannot be
     */
    public function verify_receipt(string|ClassifyResult $receipt, array|\stdClass $input, array $options = []): VerifiedReceipt
    {
        $project_hint = null;
        if ($receipt instanceof ClassifyResult) {
            $project_hint = $receipt->project_id;
            $receipt = $receipt->classification_receipt;
        }
        $options_issuer = $options['issuer'] ?? null;

        // Parse.
        if (preg_match('/^([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)$/D', $receipt, $m) !== 1) {
            throw new RampartRefusal('malformed', 'the receipt is not a compact JWS');
        }
        $header = self::json_object(self::b64url($m[1]));
        $claims = self::json_object(self::b64url($m[2]));
        $sig = self::b64url($m[3]);
        if ($header === null || $claims === null || $sig === null) {
            throw new RampartRefusal('malformed', 'the receipt header, claims or signature cannot be decoded');
        }

        // (1) the key, by kid.
        $kid = $header['kid'] ?? null;
        if (!is_string($kid) || $kid === '') {
            throw new RampartRefusal('malformed', 'the receipt header has no kid');
        }
        $feed_issuer = $this->feed_issuer;
        $jwk = $this->find_key($kid, $options['key_set'] ?? null, $feed_issuer);
        if ($jwk === null) {
            throw new RampartRefusal('key_unknown', 'no key in the key set has the receipt kid');
        }

        // (2) alg, (3) typ.
        if (($header['alg'] ?? null) !== 'EdDSA' || (isset($jwk['alg']) && $jwk['alg'] !== 'EdDSA')) {
            throw new RampartRefusal('alg', 'the receipt must be signed with EdDSA');
        }
        if (($header['typ'] ?? null) !== self::RECEIPT_TYP) {
            throw new RampartRefusal('typ', 'the receipt typ is not ' . self::RECEIPT_TYP);
        }

        // The signature, before any claim is believed.
        $pub = (($jwk['kty'] ?? null) === 'OKP' && ($jwk['crv'] ?? null) === 'Ed25519' && is_string($jwk['x'] ?? null))
            ? self::b64url($jwk['x']) : null;
        if ($pub === null || strlen($pub) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new RampartRefusal('key_unknown', 'the key for this kid is not an Ed25519 public key');
        }
        if (strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES || !sodium_crypto_sign_verify_detached($sig, $m[1] . '.' . $m[2], $pub)) {
            throw new RampartRefusal('signature', 'the signature does not verify');
        }

        // Claims shape.
        foreach (['iss', 'input_sha256', 'classification', 'calibration_version', 'project_id'] as $f) {
            if (!is_string($claims[$f] ?? null)) {
                throw new RampartRefusal('malformed', 'claim ' . $f . ' is missing or not a string');
            }
        }
        // `windows` is optional (a receipt without it is accepted); when present it must be a whole number of at least 1.
        // Any other claim the SDK does not know is ignored.
        if (array_key_exists('windows', $claims)
            && !((is_int($claims['windows']) || (is_float($claims['windows']) && floor($claims['windows']) === $claims['windows'])) && $claims['windows'] >= 1)) {
            throw new RampartRefusal('malformed', 'claim windows is not a whole number of at least 1');
        }
        foreach (['iat', 'exp', 'risk_bp', 'confidence_bp'] as $f) {
            if (!is_int($claims[$f] ?? null) && !(is_float($claims[$f] ?? null) && floor($claims[$f]) === $claims[$f])) {
                throw new RampartRefusal('malformed', 'claim ' . $f . ' is missing or not an integer');
            }
        }
        if (!is_array($claims['categories'] ?? null) || !array_is_list($claims['categories'])) {
            throw new RampartRefusal('malformed', 'claim categories is missing or not a list');
        }
        foreach ($claims['categories'] as $c) {
            if (!is_string($c)) {
                throw new RampartRefusal('malformed', 'claim categories holds a non-string');
            }
        }

        // (4) issuer, project, time.
        $issuer = $options_issuer ?? $feed_issuer;
        if ($issuer === null) {
            throw new RampartRefusal('issuer', 'no issuer is advertised by the key feed and none was given: pass the issuer option');
        }
        if (!hash_equals($issuer, $claims['iss'])) {
            throw new RampartRefusal('issuer', 'the receipt issuer is not the expected issuer');
        }
        $project = $options['project_id'] ?? $project_hint;
        if ($project === null) {
            throw new RampartRefusal('project_unknown', 'no expected project id: pass the classify result or the project_id option');
        }
        if (!hash_equals($project, $claims['project_id'])) {
            throw new RampartRefusal('project', 'the receipt belongs to another project');
        }
        $skew = $options['clock_skew_sec'] ?? 60;
        $now = isset($options['clock']) ? (int) ($options['clock'])() : time();
        $iat = (int) $claims['iat'];
        $exp = (int) $claims['exp'];
        if ($now > $exp + $skew) {
            throw new RampartRefusal('expired', 'the receipt has expired');
        }
        if ($now < $iat - $skew) {
            throw new RampartRefusal('not_yet_valid', 'the receipt is issued in the future');
        }

        // (5) the input digest, recomputed here.
        try {
            $digest = hash('sha256', Jcs::canonicalize($input === [] ? new \stdClass() : $input));
        } catch (\InvalidArgumentException $e) {
            throw new RampartRefusal('input_hash', 'the input cannot be canonicalised: ' . $e->getMessage());
        }
        if (!hash_equals($digest, $claims['input_sha256'])) {
            throw new RampartRefusal('input_hash', 'the receipt does not attest this input');
        }

        // (6) the verdict comes from the verified claims.
        return new VerifiedReceipt(
            $claims['classification'],
            (int) $claims['risk_bp'],
            (int) $claims['confidence_bp'],
            $claims['categories'],
            $claims['calibration_version'],
            $claims['project_id'],
            $claims['input_sha256'],
            $claims['iss'],
            $iat,
            $exp,
            $kid,
            isset($claims['windows']) ? (int) $claims['windows'] : null
        );
    }

    /**
     * @param array<mixed>|null $injected
     * @return array<string, mixed>|null
     */
    private function find_key(string $kid, ?array $injected, ?string &$issuer): ?array
    {
        if ($injected !== null) {
            $issuer = is_string($injected['issuer'] ?? null) && $injected['issuer'] !== '' ? $injected['issuer'] : null;
            $list = isset($injected['keys']) && is_array($injected['keys']) ? $injected['keys'] : $injected;
            foreach ($list as $k) {
                if (is_array($k) && ($k['kid'] ?? null) === $kid) {
                    return $k;
                }
            }
            return null;
        }
        if (!isset($this->keys[$kid])) {
            // One fetch: the first use, or a kid the cached keys do not hold.
            $this->keys = [];
            $feed = $this->jwks();
            $this->feed_issuer = $feed['issuer'];
            foreach ($feed['keys'] as $k) {
                if (is_string($k['kid'] ?? null)) {
                    $this->keys[$k['kid']] = $k;
                }
            }
        }
        $issuer = $this->feed_issuer;
        return $this->keys[$kid] ?? null;
    }

    private static function b64url(string $s): ?string
    {
        $r = base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
        return $r === false ? null : $r;
    }

    /** @return array<string, mixed>|null */
    private static function json_object(?string $json): ?array
    {
        if ($json === null) {
            return null;
        }
        $v = json_decode($json, true);
        return is_array($v) && !array_is_list($v) ? $v : null;
    }
}
