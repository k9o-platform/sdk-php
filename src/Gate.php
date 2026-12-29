<?php

declare(strict_types=1);

namespace K9o;

/**
 * Gate (Identity-Aware Kernel) namespace. Project-scoped; the gateway closes each body to the fields shown.
 */
final class Gate
{
    public function __construct(private readonly HttpClientConfig $config) {}

    private function requireProject(): string
    {
        if ($this->config->projectSlug === null || $this->config->projectSlug === '') {
            throw new KError(
                'K9O_MISSING_PROJECT_CONTEXT',
                '$client->gate operations require projectSlug bound on the client'
            );
        }
        return $this->config->projectSlug;
    }

    /** POST /@<slug>/gate/signup { email, password, display_name? } */
    public function signUp(string $email, string $password, ?string $displayName = null): Envelope
    {
        $body = ['email' => $email, 'password' => $password];
        if ($displayName !== null) $body['display_name'] = $displayName;
        return HttpTransport::request(
            $this->config, 'POST', UrlGrammar::projectPath($this->requireProject(), 'gate/signup'), $body
        );
    }

    /**
     * POST /@<slug>/gate/signin { email, password }
     *
     * Asks the project which region holds the email first (POST /@<slug>/gate/locate, the email only, no credential),
     * then sends the password to that region's host if it is a host of your own org and apex, else to the base URL.
     * A 429 or 503 from that step is thrown as any gateway error is, nothing else is sent, and it is safe to retry.
     */
    public function signIn(string $email, string $password): Envelope
    {
        $slug = $this->requireProject();
        $origin = Locate::originFor($this->config, $email, UrlGrammar::projectPath($slug, 'gate/locate'));
        $out = HttpTransport::request(
            $this->config, 'POST', UrlGrammar::projectPath($slug, 'gate/signin'),
            ['email' => $email, 'password' => $password], [], [], false, $origin
        );
        $data = $out->data;
        $rt = is_array($data) && is_array($data['session'] ?? null) ? ($data['session']['refresh_token'] ?? null) : null;
        Locate::remember(is_string($rt) ? $rt : null, $origin);
        return $out;
    }

    /** POST /@<slug>/gate/signout { refresh_token } — the refresh token is required (the gateway answers 400 without it). */
    public function signOut(string $refreshToken): Envelope
    {
        $out = HttpTransport::request(
            $this->config, 'POST', UrlGrammar::projectPath($this->requireProject(), 'gate/signout'),
            ['refresh_token' => $refreshToken], [], [], false, Locate::hint($refreshToken)
        );
        Locate::forget($refreshToken);
        return $out;
    }

    /** GET /@<slug>/gate/whoami */
    public function whoami(): Envelope
    {
        return HttpTransport::request(
            $this->config, 'GET', UrlGrammar::projectPath($this->requireProject(), 'gate/whoami')
        );
    }

    /**
     * POST /@<slug>/auth/sessions/revoke-all
     *
     * Ends every live session of the signed-in end user, on every device, this one included. Call it with the end
     * user's access token as the client's `apiKey` (the token `whoami` uses), not a refresh token. The answer's `data`
     * is `{ revoked_count }`. Each ended session's next refresh throws a `KError` with code `K9O_SESSION_EXPIRED` and a
     * `reason` of `"revoked"` in its `context`; access tokens already issued keep working until they expire. An
     * operator's token throws `K9O_TRUST_ZONE_VIOLATION` (403), and a token issued for another project
     * `K9O_PROJECT_SCOPE_MISMATCH` (403).
     */
    public function revokeAllSessions(): Envelope
    {
        return HttpTransport::request(
            $this->config, 'POST', UrlGrammar::projectPath($this->requireProject(), 'auth/sessions/revoke-all')
        );
    }

    /**
     * POST /@<slug>/gate/refresh { refresh_token }
     *
     * The answer's `data` is `{ access_token, refresh_token, expires_at }`. The refresh token you sent stops working:
     * store the returned `refresh_token` before the next refresh, and refresh one at a time per session. A second call
     * with a secret that was already used is a replay: the session is revoked and the call throws a `KError` with code
     * `K9O_SESSION_EXPIRED` and a `reason` of `"replay"` in its `context`. The newer secret then gets `"revoked"`. The
     * other reasons are `"inactive"` and `"max_length"`; sign in again.
     */
    public function refreshToken(string $refreshToken): Envelope
    {
        $out = HttpTransport::request(
            $this->config, 'POST', UrlGrammar::projectPath($this->requireProject(), 'gate/refresh'),
            ['refresh_token' => $refreshToken], [], [], false, Locate::hint($refreshToken)
        );
        Locate::rotate($refreshToken, $out->data);
        return $out;
    }
}
