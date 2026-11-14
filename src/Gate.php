<?php

declare(strict_types=1);

namespace K9o;

/**
 * Gate (Identity-Aware Kernel) namespace. Project-scoped; the gateway closes each body to the fields shown.
 */
final class Gate
{
    public function __construct(private readonly HttpClientConfig $config) {}

    private function require_project(): string
    {
        if ($this->config->project_slug === null || $this->config->project_slug === '') {
            throw new KError(
                'K9O_MISSING_PROJECT_CONTEXT',
                '$client->gate operations require project_slug bound on the client'
            );
        }
        return $this->config->project_slug;
    }

    /** POST /@<slug>/gate/signup { email, password, displayName? } */
    public function sign_up(string $email, string $password, ?string $display_name = null): Envelope
    {
        $body = ['email' => $email, 'password' => $password];
        if ($display_name !== null) $body['displayName'] = $display_name;
        return HttpTransport::request(
            $this->config, 'POST', UrlGrammar::project_path($this->require_project(), 'gate/signup'), $body
        );
    }

    /**
     * POST /@<slug>/gate/signin { email, password }
     *
     * Asks the project which region holds the email first (POST /@<slug>/gate/locate, the email only, no credential),
     * then sends the password to that region's host if it is a host of your own org and apex, else to the base URL.
     * A 429 or 503 from that step is thrown as any gateway error is, nothing else is sent, and it is safe to retry.
     */
    public function sign_in(string $email, string $password): Envelope
    {
        $slug = $this->require_project();
        $origin = Locate::origin_for($this->config, $email, UrlGrammar::project_path($slug, 'gate/locate'));
        $out = HttpTransport::request(
            $this->config, 'POST', UrlGrammar::project_path($slug, 'gate/signin'),
            ['email' => $email, 'password' => $password], [], [], false, $origin
        );
        $data = $out->data;
        $rt = is_array($data) && is_array($data['session'] ?? null) ? ($data['session']['refreshToken'] ?? null) : null;
        Locate::remember(is_string($rt) ? $rt : null, $origin);
        return $out;
    }

    /** POST /@<slug>/gate/signout { refreshToken } — the refresh token is required (the gateway answers 400 without it). */
    public function sign_out(string $refresh_token): Envelope
    {
        $out = HttpTransport::request(
            $this->config, 'POST', UrlGrammar::project_path($this->require_project(), 'gate/signout'),
            ['refreshToken' => $refresh_token], [], [], false, Locate::hint($refresh_token)
        );
        Locate::forget($refresh_token);
        return $out;
    }

    /** GET /@<slug>/gate/whoami */
    public function whoami(): Envelope
    {
        return HttpTransport::request(
            $this->config, 'GET', UrlGrammar::project_path($this->require_project(), 'gate/whoami')
        );
    }

    /**
     * POST /@<slug>/auth/sessions/revoke-all
     *
     * Ends every live session of the signed-in end user, on every device, this one included. Call it with the end
     * user's access token as the client's `api_key` (the token `whoami` uses), not a refresh token. The answer's `data`
     * is `{ revokedCount }`. Each ended session's next refresh throws a `KError` with code `K9O_SESSION_EXPIRED` and a
     * `reason` of `"revoked"` in its `context`; access tokens already issued keep working until they expire. An
     * operator's token throws `K9O_TRUST_ZONE_VIOLATION` (403), and a token issued for another project
     * `K9O_PROJECT_SCOPE_MISMATCH` (403).
     */
    public function revoke_all_sessions(): Envelope
    {
        return HttpTransport::request(
            $this->config, 'POST', UrlGrammar::project_path($this->require_project(), 'auth/sessions/revoke-all')
        );
    }

    /**
     * POST /@<slug>/gate/refresh { refreshToken }
     *
     * The answer's `data` is `{ accessToken, refreshToken, expiresAt }`. The refresh token you sent stops working:
     * store the returned `refreshToken` before the next refresh, and refresh one at a time per session. A second call
     * with a secret that was already used is a replay: the session is revoked and the call throws a `KError` with code
     * `K9O_SESSION_EXPIRED` and a `reason` of `"replay"` in its `context`. The newer secret then gets `"revoked"`. The
     * other reasons are `"inactive"` and `"max_length"`; sign in again.
     */
    public function refresh_token(string $refresh_token): Envelope
    {
        $out = HttpTransport::request(
            $this->config, 'POST', UrlGrammar::project_path($this->require_project(), 'gate/refresh'),
            ['refreshToken' => $refresh_token], [], [], false, Locate::hint($refresh_token)
        );
        Locate::rotate($refresh_token, $out->data);
        return $out;
    }
}
