<?php

declare(strict_types=1);

namespace K9o;

/**
 * Auth migrations — $client->authMigrations. Move end users from another auth vendor (Auth0, Clerk, Firebase, Supabase,
 * Stytch) onto the project, keeping their passwords (`hash_import`) or having them set new ones (`reset`).
 *
 *   create($input)                          POST /@<slug>/auth-migrations                        (the migration extension's plugin token)
 *   get($runId)                            GET  /@<slug>/auth-migrations/<run id>
 *   createUsers($runId, $input)           POST /@<slug>/auth-migrations/<run id>/users         (the migration extension's plugin token)
 *   setHashParameters($runId, $params)   PUT  /@<slug>/auth-migrations/<run id>/hash-parameters
 *   uploadSecrets($runId, $file, $opts)   POST /@<slug>/auth-migrations/<run id>/secrets       (multipart `file`, fresh step-up)
 *   rollback($runId, $options)             POST /@<slug>/auth-migrations/<run id>/rollback      (fresh step-up; approval first)
 *   finalize($runId)                       POST /@<slug>/auth-migrations/<run id>/finalize
 *   end($runId)                            POST /@<slug>/auth-migrations/<run id>/end
 *
 * Argument keys are camelCase (`passwordHandling`, `sourceId`) and any other key is refused; the answer is the gateway's, with its snake_case field names
 * (`extension_slug`, `snapshot_state`). Hash parameters and the vendor export are secrets: they travel only in a request
 * body, never in a URL or query string, and no error this class raises carries them. A request the SDK refuses before
 * sending (a bad run id, an out-of-range parameter, a signer key given in clear, a file name that is not `.csv` or `.json`)
 * sends nothing; the error is `K9O_INVALID_FIELD_VALUE` and its `context` names the `field` and the `reason`, never the value.
 */
final class AuthMigrations
{
    private const PASSWORD_HANDLING = ['hash_import', 'reset'];
    private const HASH_PARAMETER_FIELDS = ['signerKeyRef', 'saltSeparator', 'rounds', 'memCost'];
    private const CREATE_FIELDS = ['passwordHandling', 'credentialRole', 'hashExpiresInDays', 'rollbackRetentionDays'];
    private const USERS_INPUT_FIELDS = ['users'];
    private const USER_FIELDS = ['sourceId', 'email'];
    private const MAX_USERS_PER_CALL = 1000;
    private const MAX_UPLOAD_BYTES = 50 * 1024 * 1024;

    public function __construct(private readonly HttpClientConfig $config) {}

    /**
     * Register a migration run. Called with the migration extension's plugin token; the source vendor comes from the
     * installed extension. Errors: 400 `K9O_INVALID_REQUEST_SHAPE`, 401 `K9O_UNAUTHENTICATED`, 403
     * `K9O_PROJECT_SCOPE_MISMATCH`, 409 `K9O_CREDENTIAL_ROLE_UNBOUND`, 501 `K9O_NOT_IMPLEMENTED`, 502 `K9O_UPSTREAM_UNAVAILABLE`.
     *
     * @param array{passwordHandling: string, credentialRole: string, hashExpiresInDays?: int, rollbackRetentionDays?: int} $input
     *     `passwordHandling` is `hash_import` or `reset`; `credentialRole` matches `^[a-z0-9-]{1,64}$`; the two day counts are 1 to 365 (default 90).
     */
    public function create(array $input): Envelope
    {
        $slug = Vault::requireProjectSlug($this->config, 'authMigrations');
        self::refuseUnknown('create', 'input', array_keys($input), self::CREATE_FIELDS);
        if (!in_array($input['passwordHandling'] ?? null, self::PASSWORD_HANDLING, true)) {
            throw self::refuse('create', 'passwordHandling', 'invalid', 'passwordHandling must be hash_import or reset');
        }
        $role = $input['credentialRole'] ?? null;
        if (!is_string($role) || preg_match('/^[a-z0-9-]{1,64}\z/', $role) !== 1) {
            throw self::refuse('create', 'credentialRole', 'invalid', 'credentialRole must be 1 to 64 characters of a-z, 0-9 and -');
        }
        $body = ['password_handling' => $input['passwordHandling'], 'credential_role' => $role];
        foreach (['hashExpiresInDays' => 'hash_expires_in_days', 'rollbackRetentionDays' => 'rollback_retention_days'] as $k => $wire) {
            $v = $input[$k] ?? null;
            if ($v === null) {
                continue;
            }
            if (!self::intIn($v, 1, 365)) {
                throw self::refuse('create', $k, 'out_of_range', $k . ' must be a whole number from 1 to 365');
            }
            $body[$wire] = $v;
        }
        return HttpTransport::request($this->config, 'POST', UrlGrammar::projectPath($slug, 'auth-migrations'), $body);
    }

    /** One run. Errors: 401 `K9O_UNAUTHENTICATED`, 403 `K9O_RBAC_DENY`, 404 `K9O_NOT_FOUND`. */
    public function get(string $runId): Envelope
    {
        return HttpTransport::request($this->config, 'GET', $this->runPath('get', $runId, ''));
    }

    /**
     * Have the platform create the run's end users, 1 to 1000 per call. Called with the migration extension's plugin
     * token. `data` is `['users' => [['source_id', 'end_user_id', 'status' => 'created'|'already_created'|'email_exists']]]`.
     * Errors: 400 `K9O_INVALID_REQUEST_SHAPE`, 401 `K9O_UNAUTHENTICATED`, 403 `K9O_EXTENSION_PERMISSION_DENIED`,
     * 404 `K9O_NOT_FOUND`, 409 `K9O_STATE_CONFLICT` (the run is closed).
     *
     * @param array{users: list<array{sourceId: string, email: string}>} $input `sourceId` is 1 to 256 characters, `email` 3 to 254
     */
    public function createUsers(string $runId, array $input): Envelope
    {
        $path = $this->runPath('createUsers', $runId, '/users');
        self::refuseUnknown('createUsers', 'input', array_keys($input), self::USERS_INPUT_FIELDS);
        $users = $input['users'] ?? null;
        if (!is_array($users) || !array_is_list($users) || count($users) < 1 || count($users) > self::MAX_USERS_PER_CALL) {
            throw self::refuse('createUsers', 'users', 'count', 'users must hold 1 to ' . self::MAX_USERS_PER_CALL . ' entries');
        }
        $wire = [];
        foreach ($users as $i => $u) {
            if (!is_array($u)) {
                throw self::refuse('createUsers', "users[$i]", 'invalid', "users[$i] must be [sourceId, email]");
            }
            self::refuseUnknown('createUsers', "users[$i]", array_keys($u), self::USER_FIELDS);
            $sid = $u['sourceId'] ?? null;
            if (!is_string($sid) || mb_strlen($sid) < 1 || mb_strlen($sid) > 256) {
                throw self::refuse('createUsers', "users[$i].sourceId", 'invalid', "users[$i].sourceId must be 1 to 256 characters");
            }
            $email = $u['email'] ?? null;
            if (!is_string($email) || mb_strlen($email) < 3 || mb_strlen($email) > 254 || !str_contains($email, '@')) {
                throw self::refuse('createUsers', "users[$i].email", 'invalid', "users[$i].email must be an address of 3 to 254 characters");
            }
            $wire[] = ['source_id' => $sid, 'email' => $email];
        }
        return HttpTransport::request($this->config, 'POST', $path, ['users' => $wire]);
    }

    /**
     * Enter Firebase's scrypt hash parameters (a project admin signed in as a person). The values are secret: they are sent
     * in the body only and never appear in an error this SDK raises. The signer key is never sent: give its `kibo://`
     * reference. Errors: 400 `K9O_INVALID_REQUEST_SHAPE`, 401 `K9O_UNAUTHENTICATED`, 403 `K9O_RBAC_DENY`, 404
     * `K9O_NOT_FOUND`, 409 `K9O_STATE_CONFLICT`, 501 `K9O_NOT_IMPLEMENTED`.
     *
     * @param array{signerKeyRef: string, saltSeparator: string, rounds: int, memCost: int} $params
     *     `signerKeyRef` matches `^kibo://[A-Za-z0-9._/-]{1,200}$`, `saltSeparator` is at most 128 characters of
     *     `[A-Za-z0-9+/=_-]`, `rounds` is 1 to 8 and `memCost` is 1 to 14. Any other key is refused.
     */
    public function setHashParameters(string $runId, #[\SensitiveParameter] array $params): Envelope
    {
        $op = 'setHashParameters';
        $path = $this->runPath($op, $runId, '/hash-parameters');
        foreach (array_keys($params) as $k) {
            if (!in_array($k, self::HASH_PARAMETER_FIELDS, true)) {
                throw self::refuse($op, 'params', 'unknown_field', 'params holds a field that is not a hash parameter; only signerKeyRef, saltSeparator, rounds and memCost are sent (the field is not named here, in case it is a value)');
            }
        }
        $ref = $params['signerKeyRef'] ?? null;
        if (!is_string($ref) || preg_match('#^kibo://[A-Za-z0-9._/-]{1,200}\z#', $ref) !== 1) {
            throw self::refuse($op, 'signerKeyRef', 'reference_required', 'signerKeyRef must be the signer key\'s kibo:// reference, never the key itself');
        }
        $salt = $params['saltSeparator'] ?? null;
        if (!is_string($salt) || strlen($salt) > 128 || preg_match('#^[A-Za-z0-9+/=_-]*\z#', $salt) !== 1) {
            throw self::refuse($op, 'saltSeparator', 'invalid', 'saltSeparator must be base64 of at most 128 characters');
        }
        if (!self::intIn($params['rounds'] ?? null, 1, 8)) {
            throw self::refuse($op, 'rounds', 'out_of_range', 'rounds must be a whole number from 1 to 8');
        }
        if (!self::intIn($params['memCost'] ?? null, 1, 14)) {
            throw self::refuse($op, 'memCost', 'out_of_range', 'memCost must be a whole number from 1 to 14');
        }
        $body = ['signer_key_ref' => $ref, 'salt_separator' => $salt, 'rounds' => $params['rounds'], 'mem_cost' => $params['memCost']];
        return HttpTransport::request($this->config, 'PUT', $path, $body);
    }

    /**
     * Upload the vendor's export (Clerk CSV, `firebase auth:export` JSON, or Supabase `auth.users` rows as JSON or CSV), at
     * most 50 MB, as multipart `file`. A project admin signed in as a person, with a fresh step-up. The gateway never
     * stores the file and the answer is counts only. `$file` is the bytes (a string) or a stream resource.
     *
     * Options: `filename` (required) is a name that ends in `.csv` or `.json`, which is how the gateway reads the export's
     * type; only the extension matters, and the part is always sent as `export.csv` or `export.json`, so a local file name
     * never goes out. `stepUp` answers the step-up challenge as in `keys->rotate`, which is asked for with the same request sent
     * without the file, so the export goes out once, with the proof; without it the 401 is thrown.
     *
     * Errors: 400 `K9O_INVALID_FIELD_VALUE` (names a row and a reason, never a value), 401 `K9O_UNAUTHENTICATED` or
     * `K9O_STEP_UP_REQUIRED`, 403 `K9O_RBAC_DENY`, 404 `K9O_NOT_FOUND`, 409 `K9O_STATE_CONFLICT`, 413
     * `K9O_REQUEST_BODY_TOO_LARGE`, 429 `K9O_RATE_LIMITED`.
     *
     * @param string|resource $file
     * @param array{filename: string, stepUp?: callable(StepUpChallenge, string, string): array{method: string, proof: array<string, mixed>}} $options
     */
    public function uploadSecrets(string $runId, #[\SensitiveParameter] mixed $file, array $options): Envelope
    {
        $op = 'uploadSecrets';
        $path = $this->runPath($op, $runId, '/secrets');
        $hook = self::stepUpHook($op, $options, ['filename', 'stepUp']);
        $filename = $options['filename'] ?? null;
        if (!is_string($filename) || preg_match('/\.(csv|json)\z/i', $filename, $m) !== 1) {
            throw self::refuse($op, 'filename', 'extension', 'filename must end in .csv or .json; the gateway reads the export\'s type from it');
        }
        $ext = strtolower($m[1]);
        if (is_resource($file)) {
            $file = (string) stream_get_contents($file, self::MAX_UPLOAD_BYTES + 1);
        } elseif (!is_string($file)) {
            throw self::refuse($op, 'file', 'invalid', 'file must be a string of bytes or a stream resource');
        }
        if ($file === '') {
            throw self::refuse($op, 'file', 'empty', 'file is empty');
        }
        if (strlen($file) > self::MAX_UPLOAD_BYTES) {
            throw self::refuse($op, 'file', 'too_large', 'file is over 50 MB');
        }
        $mime = $ext === 'csv' ? 'text/csv' : 'application/json';
        $boundary = '----k9o' . bin2hex(random_bytes(16));
        $body = "--$boundary\r\nContent-Disposition: form-data; name=\"file\"; filename=\"export.$ext\"\r\nContent-Type: $mime\r\n\r\n$file\r\n--$boundary--\r\n";
        return StepUp::send($this->config, 'POST', $path, new RawBody($body, 'multipart/form-data; boundary=' . $boundary), $hook, 'authMigrations.' . $op, true);
    }

    /**
     * Roll the migration back to its source (a project admin signed in as a person, with a fresh step-up). The first call
     * asks for approval and answers `['status' => 'pending_approval', 'approval_id', 'action_type', 'summary']` (202); once
     * approved, the same call pushes the snapshot and answers `['status' => 'pushed', 'counts', 'notice']`. Errors: 401
     * `K9O_UNAUTHENTICATED` or `K9O_STEP_UP_REQUIRED`, 403 `K9O_RBAC_DENY`, 404 `K9O_NOT_FOUND`, 409 `K9O_STATE_CONFLICT`,
     * 501 `K9O_NOT_IMPLEMENTED`, 502 `K9O_UPSTREAM_UNAVAILABLE`.
     *
     * @param array{stepUp?: callable(StepUpChallenge, string, string): array{method: string, proof: array<string, mixed>}} $options
     */
    public function rollback(string $runId, array $options = []): Envelope
    {
        $op = 'rollback';
        $path = $this->runPath($op, $runId, '/rollback');
        $hook = self::stepUpHook($op, $options, ['stepUp']);
        return StepUp::send($this->config, 'POST', $path, null, $hook, 'authMigrations.' . $op);
    }

    /**
     * Finalize: delete the rollback snapshot. Errors: 401 `K9O_UNAUTHENTICATED`, 403 `K9O_RBAC_DENY`, 404 `K9O_NOT_FOUND`,
     * 409 `K9O_STATE_CONFLICT` (already closed), 502 `K9O_UPSTREAM_UNAVAILABLE`.
     */
    public function finalize(string $runId): Envelope
    {
        return HttpTransport::request($this->config, 'POST', $this->runPath('finalize', $runId, '/finalize'));
    }

    /**
     * End the migration: unused hashes, the snapshot and the signer key go. Errors: 401 `K9O_UNAUTHENTICATED`, 403
     * `K9O_RBAC_DENY`, 404 `K9O_NOT_FOUND`, 502 `K9O_UPSTREAM_UNAVAILABLE`.
     */
    public function end(string $runId): Envelope
    {
        return HttpTransport::request($this->config, 'POST', $this->runPath('end', $runId, '/end'));
    }

    /**
     * The SDK's own refusal: `K9O_INVALID_FIELD_VALUE` naming the field and the reason. The value is never put in the
     * message or the context.
     */
    private static function refuse(string $op, string $field, string $reason, string $message): KError
    {
        return DatasetChecks::invalid('authMigrations.' . $op . ': ' . $message, ['field' => $field, 'reason' => $reason]);
    }

    /**
     * An unknown field is refused before anything is sent. The field is not named: it could be a value.
     *
     * @param array<int|string> $keys
     * @param list<string> $known
     */
    private static function refuseUnknown(string $op, string $where, array $keys, array $known): void
    {
        foreach ($keys as $k) {
            if (!in_array($k, $known, true)) {
                throw self::refuse($op, $where, 'unknown_field', $where . ' holds a field that is not accepted; only ' . implode(', ', $known) . ' are sent (the field is not named here, in case it is a value)');
            }
        }
    }

    private static function intIn(mixed $v, int $min, int $max): bool
    {
        return is_int($v) && $v >= $min && $v <= $max;
    }

    private function runPath(string $op, mixed $runId, string $tail): string
    {
        $slug = Vault::requireProjectSlug($this->config, 'authMigrations');
        if (!is_string($runId) || $runId === '' || strlen($runId) > 128) {
            throw self::refuse($op, 'runId', 'required', 'runId must be a non-empty string (amr_...)');
        }
        if (DatasetChecks::isDotSegment($runId)) {
            throw self::refuse($op, 'runId', 'dot_segment', 'runId must not be a dot segment');
        }
        return UrlGrammar::projectPath($slug, 'auth-migrations/' . rawurlencode($runId) . $tail);
    }

    /**
     * @param array<mixed> $options
     * @param list<string> $allowed
     */
    private static function stepUpHook(string $op, array $options, array $allowed): ?callable
    {
        foreach (array_keys($options) as $k) {
            if (!in_array($k, $allowed, true)) {
                throw self::refuse($op, 'options', 'unknown_option', 'unknown option; allowed: ' . implode(', ', $allowed));
            }
        }
        $hook = $options['stepUp'] ?? null;
        if ($hook !== null && !is_callable($hook)) {
            throw self::refuse($op, 'stepUp', 'invalid', 'stepUp must be a callable');
        }
        return $hook;
    }
}
