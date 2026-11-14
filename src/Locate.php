<?php

declare(strict_types=1);

namespace K9o;

/**
 * Locating the end user's region for password sign-in.
 *
 * `Region` finds the org's regional API host. An end user can live in another region of the project, so
 * `gate->sign_in` first asks the project which region holds the address (`POST /@<project>/gate/locate { email }` at
 * that regional base, with no credential) and sends the password to the origin it names. The answer is the same for a
 * known and an unknown address.
 *
 * Rules:
 *  - The located origin is used for that one attempt. It is never cached. The one thing kept is a hint per refresh
 *    token (at most 64, in memory), so that refresh and sign-out reach the region that issued the session; a stale
 *    hint gets a 401.
 *  - An origin is used only if it is https (http only when the base is itself http on a loopback host and the origin
 *    is loopback too), has no userinfo, port, path, query or fragment, and its host is exactly the base host's org,
 *    family and apex with the region code `[a-z]{2}\d{2}` added or swapped in the gateway label, and that code equals
 *    the answer's `region`. Anything else, or `origin: null`, means the base is used. A password never goes to a host
 *    that fails this.
 */
final class Locate
{
    private const REGION_CODE = '/^[a-z]{2}\d{2}$/';
    private const HINT_LIMIT = 64;

    /** @var array<string, string> */
    private static array $hints = [];

    private function __construct() {}

    private static function is_loopback(string $host): bool
    {
        $h = strtolower($host);
        return $h === 'localhost' || str_ends_with($h, '.localhost') || $h === '127.0.0.1' || $h === '[::1]' || $h === '::1';
    }

    /**
     * The origin the credential goes to: the located one if it passes the rule, else `$base`. Pure; never throws.
     * `$answer` is the `data` of the locate envelope.
     */
    public static function choose_origin(string $base, mixed $answer): string
    {
        if (!is_array($answer)) {
            return $base;
        }
        $region = $answer['region'] ?? null;
        $origin = $answer['origin'] ?? null;
        if (!is_string($origin) || !is_string($region) || preg_match(self::REGION_CODE, $region) !== 1) {
            return $base;
        }
        if (preg_match('/[\x00-\x20\x7f\\\\]/', $origin) === 1) {
            return $base;
        }
        $b = parse_url($base);
        $u = parse_url($origin);
        if ($b === false || $u === false || !isset($b['scheme'], $b['host'], $u['scheme'], $u['host'])) {
            return $base;
        }
        // parse_url may swallow an empty userinfo or port; the origin must have neither.
        if (isset($u['user']) || isset($u['pass']) || isset($u['port']) || isset($u['query']) || isset($u['fragment'])
            || preg_match('#^[a-z]+://[^/?\#]*[@:]#i', $origin) === 1 || preg_match('/[?#]/', $origin) === 1) {
            return $base;
        }
        if (($u['path'] ?? '') !== '' && $u['path'] !== '/') {
            return $base;
        }
        $bs = strtolower($b['scheme']);
        $us = strtolower($u['scheme']);
        $bh = strtolower($b['host']);
        $uh = strtolower($u['host']);
        if ($us !== 'https' && !($us === 'http' && $bs === 'http' && self::is_loopback($bh) && self::is_loopback($uh))) {
            return $base;
        }
        if ($us === $bs && $uh === $bh && !isset($b['port'])) {
            return $bs . '://' . $bh;
        }
        $from = UrlGrammar::parse_api_host($bh);
        $to = UrlGrammar::parse_api_host($uh);
        if ($from === null || $to === null || $to['region'] !== $region) {
            return $base;
        }
        if ($from['org_slug'] !== $to['org_slug'] || $from['family'] !== $to['family'] || $from['apex'] !== $to['apex']) {
            return $base;
        }
        return $us . '://' . $uh;
    }

    /**
     * Ask the project which region holds `$email` and return the origin the credential goes to. A 404 from the door
     * means the locate door is off and the base is used. Any other non-2xx answer (429, 503, anything else) is thrown as any other gateway error is, and nothing is sent after it. A 2xx
     * answer that cannot be read means the base is used.
     */
    public static function origin_for(HttpClientConfig $config, string $email, string $path): string
    {
        $base = rtrim(Region::resolve($config), '/');
        try {
            $env = HttpTransport::request($config, 'POST', $path, ['email' => $email], [], [], true);
        } catch (KError $e) {
            if ($e->status === 404) {
                return $base;
            }
            if ($e->code === 'K9O_INTERNAL_ERROR' && $e->status !== null && $e->status >= 200 && $e->status < 300) {
                return $base;
            }
            throw $e;
        }
        return self::choose_origin($base, $env->data);
    }

    /** Remember which origin issued the session with this refresh token (a hint, not authority). */
    public static function remember(?string $refresh_token, string $origin): void
    {
        if ($refresh_token === null || $refresh_token === '') {
            return;
        }
        unset(self::$hints[$refresh_token]);
        self::$hints[$refresh_token] = $origin;
        while (count(self::$hints) > self::HINT_LIMIT) {
            unset(self::$hints[array_key_first(self::$hints)]);
        }
    }

    public static function hint(string $refresh_token): ?string
    {
        return self::$hints[$refresh_token] ?? null;
    }

    public static function forget(string $refresh_token): void
    {
        unset(self::$hints[$refresh_token]);
    }

    /**
     * A refresh answers with a new refresh token and the old one stops working: the hint follows the session. Data
     * without a new token changes nothing.
     */
    public static function rotate(string $old_refresh_token, mixed $data): void
    {
        $token = is_array($data) ? ($data['refreshToken'] ?? null) : null;
        $origin = self::hint($old_refresh_token);
        if (!is_string($token) || $token === '' || $origin === null) {
            return;
        }
        self::forget($old_refresh_token);
        self::remember($token, $origin);
    }

    /** The number of hints held (for tests). */
    public static function hint_count(): int
    {
        return count(self::$hints);
    }
}
