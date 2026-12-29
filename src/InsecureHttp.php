<?php

declare(strict_types=1);

namespace K9o;

/**
 * Plain http off loopback: the one rule every PHP client takes (PHP parallel of `@k9o/core` `insecure-http`).
 *
 * A base URL that is `http:` and whose host is not loopback is refused when a client is built, unless the caller opts in
 * on purpose. Loopback is a string match on the host, never a DNS answer: `localhost`, `127.0.0.1`, `[::1]` and any
 * `*.localhost`. `localhost.evil.com` is not loopback, and neither is `127.0.0.2`.
 *
 * The opt-in is the environment variable `K9O_ALLOW_INSECURE_HTTP` set to exactly `1` or `true`, or the client option
 * `allowInsecureHttp: true`. An explicit option (true or false) wins over the environment. The opt-in is never read
 * from or written to a stored profile. When it lets a non-loopback http host through, one warning per process per host
 * names the host and nothing else.
 *
 * Redirects follow one policy (`classifySameOriginRedirect`, `sendFollowing`): a redirect to plain http off loopback is
 * refused unless the hop is http to http under the opt-in, an https to http hop is always refused, a redirect to another
 * origin is refused (K9O_REDIRECT_REFUSED, reason cross_origin, naming the origin only), and a same-origin hop keeps
 * every header. The one exception is a presigned read (`PRESIGNED_READ_ROUTES`, `isPresignedReadPath`): its one hop to
 * the object store is followed as a GET with no body and only a short allow-list of headers.
 */
final class InsecureHttp
{
    public const ENV = 'K9O_ALLOW_INSECURE_HTTP';
    public const CODE = 'K9O_INVALID_BASE_URL';
    public const REDIRECT_REFUSED_CODE = 'K9O_REDIRECT_REFUSED';
    public const MAX_REDIRECTS = 5;
    public const HINT = 'Use an https:// base URL. An install that serves only plain http can opt in with K9O_ALLOW_INSECURE_HTTP=1 or the client option allowInsecureHttp: true; credentials and tokens then travel unencrypted.';

    /** The fixed hint on a refused address that never takes the opt-in (a Vault address, a key-set URL). Names no opt-in. */
    public const STRICT_HINT = 'Use an https:// address. This address does not take the plain-http opt-in.';

    /** Headers a cross-origin redirect hop keeps. Every other header (authorization, dpop, cookie, x-api-key, x-k9o-*) is dropped. */
    public const REDIRECT_KEEP_HEADERS = [
        'accept', 'accept-encoding', 'accept-language', 'cache-control', 'pragma',
        'if-none-match', 'if-modified-since', 'if-match', 'if-unmodified-since', 'if-range',
        'range', 'user-agent', 'traceparent', 'tracestate', 'k9o-api-version',
    ];

    private const FOLLOWED = [301, 302, 303, 307, 308];

    /**
     * The routes whose answer is a redirect to a presigned object URL on another origin: the only calls that follow a
     * redirect to another origin. Each route is a list of segment patterns: `@` is one segment starting with `@` followed
     * by at least one character (a project root), `*` is one non-empty segment, `**` is one or more non-empty segments
     * (last position only), and any other entry is a literal segment.
     */
    public const PRESIGNED_READ_ROUTES = [
        // GET /@<projectSlug>/storage/public/<bucket>/<object key>: the public storage read.
        ['@', 'storage', 'public', '*', '**'],
    ];

    private const WHY = [
        'no_location' => 'the response has no Location',
        'bad_location' => 'the Location is not an http(s) URL',
        'downgrade' => 'it leaves https for plain http',
        'insecure_http' => 'it goes to plain http off loopback',
        'body_cross_origin' => 'it would send the request body to another origin',
        'loop' => 'it loops',
        'too_many' => 'more than 5 redirects',
        'cross_origin' => 'it goes to another origin, and this call stays on one origin',
        'presigned_one_hop' => 'a presigned read follows one redirect, as a GET without a body',
        'not_a_redirect' => 'this status is not a redirect the client follows',
        'not_home_region' => "the target is not this organization's home-region gateway host for the same request",
        'refused_here' => "this route's answer is never followed as a redirect: it would send the request to a host the route chose",
    ];

    /** @var array<string, true> */
    private static array $warned = [];

    private function __construct() {}

    public static function isLoopbackHost(string $hostname): bool
    {
        $h = strtolower($hostname);
        if ($h === 'localhost' || $h === '127.0.0.1' || $h === '[::1]') {
            return true;
        }
        return strlen($h) > strlen('.localhost') && str_ends_with($h, '.localhost') && $h[0] !== '.';
    }

    /** True only for the exact strings `1` and `true`. */
    public static function parseOptIn(?string $value): bool
    {
        return $value === '1' || $value === 'true';
    }

    public static function optInFromEnv(?array $env = null): bool
    {
        if ($env === null) {
            $v = getenv(self::ENV);
            return self::parseOptIn($v === false ? null : $v);
        }
        $v = $env[self::ENV] ?? null;
        return self::parseOptIn(is_string($v) ? $v : null);
    }

    /** An explicit true or false wins over the environment; null leaves it to the environment; anything else is off. */
    public static function resolveOptIn(mixed $option = null, ?array $env = null): bool
    {
        if ($option === true) {
            return true;
        }
        if ($option !== null) {
            return false;
        }
        return self::optInFromEnv($env);
    }

    /** @return array{scheme:string, host:string, hostport:string, userinfo:bool}|null */
    private static function parts(string $url): ?array
    {
        $p = parse_url($url);
        if ($p === false || !isset($p['scheme'], $p['host'])) {
            return null;
        }
        $scheme = strtolower($p['scheme']);
        if ($scheme !== 'http' && $scheme !== 'https') {
            return null;
        }
        $host = strtolower($p['host']);
        if ($host === '') {
            return null;
        }
        $hostport = isset($p['port']) ? $host . ':' . $p['port'] : $host;
        return ['scheme' => $scheme, 'host' => $host, 'hostport' => $hostport, 'userinfo' => isset($p['user']) || isset($p['pass'])];
    }

    /** `allowed`, `refused` or `allowed-with-warning`. Pure. */
    public static function classifyBaseUrlTransport(string $baseUrl, bool $optIn): string
    {
        $p = self::parts($baseUrl);
        if ($p === null) {
            return 'refused';
        }
        if ($p['scheme'] === 'https') {
            return 'allowed';
        }
        if (self::isLoopbackHost($p['host'])) {
            return 'allowed';
        }
        return $optIn ? 'allowed-with-warning' : 'refused';
    }

    public static function refusal(string $host, bool $strict = false): KError
    {
        return new KError(
            self::CODE,
            sprintf('Plain http to %s is refused: it is not a loopback host, so credentials and tokens would travel unencrypted.', $host),
            ['host' => $host],
            $strict ? self::STRICT_HINT : self::HINT
        );
    }

    public static function warning(string $host): string
    {
        return sprintf('warning: %s is reached over plain http; credentials and tokens travel unencrypted. Set up TLS where you can.', $host);
    }

    /** Print the warning once per process per host (to standard error, or `$sink`). True when it printed. */
    public static function warnOnce(string $host, ?callable $sink = null): bool
    {
        $key = strtolower($host);
        if (isset(self::$warned[$key])) {
            return false;
        }
        self::$warned[$key] = true;
        $line = self::warning($host);
        if ($sink !== null) {
            $sink($line);
        } else {
            fwrite(STDERR, $line . "\n");
        }
        return true;
    }

    /** Tests only. */
    public static function resetWarningsForTest(): void
    {
        self::$warned = [];
    }

    /**
     * Apply the rule to a base URL at client construction.
     *
     * @param array<string, string>|null $env
     * @throws KError K9O_INVALID_BASE_URL
     */
    public static function assertSecureBaseUrl(string $baseUrl, mixed $allowInsecureHttp = null, ?array $env = null, ?callable $warn = null, bool $strict = false): void
    {
        // `$strict` is for an address that never takes the opt-in (a Vault address, a key-set URL).
        $optIn = $strict ? false : self::resolveOptIn($allowInsecureHttp, $env);
        $verdict = self::classifyBaseUrlTransport($baseUrl, $optIn);
        $p = self::parts($baseUrl);
        $host = $p === null ? '' : $p['hostport'];
        if ($verdict === 'allowed-with-warning') {
            self::warnOnce($host, $warn);
        } elseif ($verdict === 'refused') {
            throw self::refusal($host, $strict);
        }
    }

    // --- redirects ---------------------------------------------------------------------------------------------

    public static function isCredentialHeader(string $name): bool
    {
        return !in_array(strtolower($name), self::REDIRECT_KEEP_HEADERS, true);
    }

    /**
     * @param list<string> $headerLines `name: value` lines
     * @return list<string>
     */
    public static function stripCredentialHeaders(array $headerLines): array
    {
        $out = [];
        foreach ($headerLines as $line) {
            $name = strtolower(trim(explode(':', $line, 2)[0]));
            if (!self::isCredentialHeader($name)) {
                $out[] = $line;
            }
        }
        return $out;
    }

    /** `follow-keep-credentials`, `follow-drop-credentials` or `refuse`. Pure. */
    public static function classifyRedirect(string $fromUrl, string $toUrl, bool $optIn): string
    {
        $f = self::parts($fromUrl);
        $t = self::parts($toUrl);
        if ($f === null || $t === null || $t['userinfo']) {
            return 'refuse';
        }
        if ($t['scheme'] === 'http') {
            if ($f['scheme'] !== 'http') {
                return 'refuse';
            }
            if (!self::isLoopbackHost($t['host']) && !$optIn) {
                return 'refuse';
            }
        }
        return self::origin($fromUrl) === self::origin($toUrl) ? 'follow-keep-credentials' : 'follow-drop-credentials';
    }

    /**
     * The decision for one hop of an ordinary call: a hop to another origin is refused instead of followed without
     * credentials. Same-origin hops decide as `classifyRedirect` does. Pure.
     */
    public static function classifySameOriginRedirect(string $fromUrl, string $toUrl, bool $optIn): string
    {
        $d = self::classifyRedirect($fromUrl, $toUrl, $optIn);
        return $d === 'follow-drop-credentials' ? 'refuse' : $d;
    }

    /**
     * True when a request path is one of `PRESIGNED_READ_ROUTES`. The query and fragment are ignored. The path must be
     * absolute with no empty segment and no `.` or `..` segment (percent-encoded or not), so an object key or slug cannot
     * turn another route into a match. The match is exact and case-sensitive. Pure.
     */
    public static function isPresignedReadPath(string $path): bool
    {
        $p = (string) preg_split('/[?#]/', $path, 2)[0];
        if (!str_starts_with($p, '/')) {
            return false;
        }
        $segs = explode('/', substr($p, 1));
        foreach ($segs as $x) {
            $dots = str_ireplace('%2e', '.', $x);
            if ($x === '' || $dots === '.' || $dots === '..') {
                return false;
            }
        }
        foreach (self::PRESIGNED_READ_ROUTES as $route) {
            $n = count($route);
            if ($route[$n - 1] === '**' ? count($segs) < $n : count($segs) !== $n) {
                continue;
            }
            $ok = true;
            foreach ($route as $i => $pat) {
                $seg = $segs[$i];
                $ok = match ($pat) {
                    '@' => strlen($seg) > 1 && str_starts_with($seg, '@'),
                    '*', '**' => true,
                    default => $seg === $pat,
                };
                if (!$ok) {
                    break;
                }
            }
            if ($ok) {
                return true;
            }
        }
        return false;
    }

    private static function origin(string $url): string
    {
        $p = parse_url($url);
        $scheme = strtolower((string) ($p['scheme'] ?? ''));
        $host = strtolower((string) ($p['host'] ?? ''));
        $port = $p['port'] ?? ($scheme === 'https' ? 443 : ($scheme === 'http' ? 80 : 0));
        return $scheme . '://' . $host . ':' . $port;
    }

    /** Resolve a Location against the URL it answered. Null when it cannot be read as an absolute URL. */
    public static function resolveLocation(string $base, string $location): ?string
    {
        $location = trim($location);
        if ($location === '') {
            return null;
        }
        if (preg_match('#^[a-zA-Z][a-zA-Z0-9+.-]*:#', $location) === 1) {
            return $location;
        }
        $b = parse_url($base);
        if ($b === false || !isset($b['scheme'], $b['host'])) {
            return null;
        }
        $root = $b['scheme'] . '://' . $b['host'] . (isset($b['port']) ? ':' . $b['port'] : '');
        if (str_starts_with($location, '//')) {
            return $b['scheme'] . ':' . $location;
        }
        if (str_starts_with($location, '/')) {
            return $root . $location;
        }
        $path = $b['path'] ?? '/';
        $dir = substr($path, 0, (int) strrpos($path, '/') + 1);
        return $root . $dir . $location;
    }

    private static function originLabel(?string $url): ?string
    {
        if ($url === null) {
            return null;
        }
        $p = parse_url($url);
        if ($p === false || !isset($p['scheme'])) {
            return null;
        }
        if (isset($p['host']) && in_array(strtolower($p['scheme']), ['http', 'https'], true)) {
            return strtolower($p['scheme']) . '://' . strtolower($p['host']) . (isset($p['port']) ? ':' . $p['port'] : '');
        }
        return strtolower($p['scheme']);
    }

    public static function redirectRefusal(int $status, ?string $locationOrigin, string $reason): KError
    {
        $where = $locationOrigin === null ? 'no usable Location' : 'Location ' . $locationOrigin;
        return new KError(
            self::REDIRECT_REFUSED_CODE,
            sprintf('The server answered %d (%s); not followed: %s.', $status, $where, self::WHY[$reason]),
            ['status' => $status, 'locationOrigin' => $locationOrigin, 'reason' => $reason],
            in_array($reason, ['downgrade', 'insecure_http'], true) ? 'Serve the redirect target over https.' : null,
            $status
        );
    }

    /**
     * One exchange for a route whose answer is the callee's own: every 3xx (304 too) is refused, nothing is followed.
     *
     * @param callable(string, string, list<string>, ?string): array<string, mixed> $send
     * @param list<string> $headers
     * @return array<string, mixed>
     */
    public static function sendRefusing(callable $send, string $method, string $url, #[\SensitiveParameter] array $headers, ?string $body): array
    {
        $res = $send($method, $url, $headers, $body);
        $status = (int) ($res['status'] ?? 0);
        if (($res['error'] ?? '') !== '' || $status < 300 || $status > 399) {
            return $res;
        }
        $location = $res['location'] ?? null;
        $origin = is_string($location) ? self::originLabel(self::resolveLocation($url, $location)) : null;
        throw self::redirectRefusal($status, $origin, 'refused_here');
    }

    /**
     * Send one request and follow redirects by hand under the policy. `$send` is one exchange that never follows
     * redirects: `fn(string $method, string $url, list<string> $headers, ?string $body): array` with `status`,
     * `location` and the rest of what `HttpTransport::send` returns. A hop to another origin is refused as cross_origin
     * before anything is sent there; a hop the policy refuses for another reason keeps that reason. With
     * `$presignedRead` true (`isPresignedReadPath`) one hop to another origin is followed, as a GET with no body and only
     * `REDIRECT_KEEP_HEADERS`; a body-carrying hop is refused (body_cross_origin), and no redirect after it is followed
     * (presigned_one_hop).
     *
     * @param callable(string, string, list<string>, ?string): array<string, mixed> $send
     * @param list<string> $headers
     * @return array<string, mixed>
     * @throws KError K9O_REDIRECT_REFUSED
     */
    public static function sendFollowing(callable $send, bool $optIn, string $method, string $url, #[\SensitiveParameter] array $headers, ?string $body, bool $presignedRead = false): array
    {
        $visited = [$url => true];
        $hops = 0;
        $leftOrigin = false;
        while (true) {
            $res = $send($method, $url, $headers, $body);
            $status = (int) ($res['status'] ?? 0);
            if (($res['error'] ?? '') !== '') {
                return $res;
            }
            if ($status < 300 || $status > 399 || $status === 304) {
                return $res;
            }
            $location = $res['location'] ?? null;
            if (!in_array($status, self::FOLLOWED, true)) {
                throw self::redirectRefusal($status, is_string($location) ? self::originLabel(self::resolveLocation($url, $location)) : null, 'not_a_redirect');
            }
            if (!is_string($location) || trim($location) === '') {
                throw self::redirectRefusal($status, null, 'no_location');
            }
            $next = self::resolveLocation($url, $location);
            if ($next === null) {
                throw self::redirectRefusal($status, null, 'bad_location');
            }
            $label = self::originLabel($next);
            $decision = self::classifyRedirect($url, $next, $optIn);
            if ($decision === 'refuse') {
                $np = self::parts($next);
                if ($np === null || $np['userinfo']) {
                    $reason = 'bad_location';
                } else {
                    $reason = (self::parts($url)['scheme'] ?? '') === 'https' ? 'downgrade' : 'insecure_http';
                }
                throw self::redirectRefusal($status, $label, $reason);
            }
            if ($leftOrigin) {
                throw self::redirectRefusal($status, $label, 'presigned_one_hop');
            }
            if ($decision === 'follow-drop-credentials' && !$presignedRead) {
                throw self::redirectRefusal($status, $label, 'cross_origin');
            }
            if ($hops + 1 > self::MAX_REDIRECTS) {
                throw self::redirectRefusal($status, $label, 'too_many');
            }
            if (isset($visited[$next])) {
                throw self::redirectRefusal($status, $label, 'loop');
            }
            $visited[$next] = true;
            $hops++;
            if (($status === 303 && $method !== 'HEAD') || (in_array($status, [301, 302], true) && $method === 'POST')) {
                $method = 'GET';
                $body = null;
                $headers = array_values(array_filter($headers, static function (string $line): bool {
                    $n = strtolower(trim(explode(':', $line, 2)[0]));
                    return $n !== 'content-type' && $n !== 'content-length';
                }));
            }
            if ($decision === 'follow-drop-credentials') {
                if ($body !== null) {
                    throw self::redirectRefusal($status, $label, 'body_cross_origin');
                }
                if ($method !== 'GET') {
                    throw self::redirectRefusal($status, $label, 'presigned_one_hop');
                }
                $headers = self::stripCredentialHeaders($headers);
                $leftOrigin = true;
            }
            $url = $next;
        }
    }

    // --- the home-region redirect ------------------------------------------------------------------------------

    /** True when `$target` is another gateway host of the same organization, family and apex as `$asked`, and a regional one. */
    private static function isSameOrgRegionalHost(string $asked, string $target): bool
    {
        $from = UrlGrammar::parseApiHost($asked);
        $to = UrlGrammar::parseApiHost($target);
        return $from !== null && $to !== null && $to['region'] !== null && $from['orgSlug'] !== null
            && $to['orgSlug'] === $from['orgSlug'] && $to['family'] === $from['family'] && $to['apex'] === $from['apex'];
    }

    /**
     * The URL a `308` may send the request to, or the refusal. Only an https URL with no userinfo, port or fragment, on
     * another regional gateway host of the same organization, for the same path and query, is accepted.
     *
     * @throws KError K9O_REDIRECT_REFUSED
     */
    private static function homeTarget(string $asked, ?string $location, int $status): string
    {
        if ($location === null || trim($location) === '') {
            throw self::redirectRefusal($status, null, 'no_location');
        }
        $next = self::resolveLocation($asked, $location);
        if ($next === null) {
            throw self::redirectRefusal($status, null, 'bad_location');
        }
        $label = self::originLabel($next);
        $to = parse_url($next);
        $from = parse_url($asked);
        if ($to === false || $from === false) {
            throw self::redirectRefusal($status, $label, 'bad_location');
        }
        $authority = explode('/', substr($next, (int) strpos($next, '//') + 2), 2)[0];
        if (strtolower((string) ($to['scheme'] ?? '')) !== 'https' || !isset($to['host']) || $to['host'] === ''
            || str_contains($authority, '@') || isset($to['port']) || str_contains($next, '#')) {
            throw self::redirectRefusal($status, $label, 'bad_location');
        }
        $sameRequest = ($to['path'] ?? '') === ($from['path'] ?? '') && ($to['query'] ?? '') === ($from['query'] ?? '');
        if (strtolower($to['host']) === strtolower((string) ($from['host'] ?? ''))
            || !$sameRequest
            || !self::isSameOrgRegionalHost((string) ($from['host'] ?? ''), $to['host'])) {
            throw self::redirectRefusal($status, $label, 'not_home_region');
        }
        return $next;
    }

    /**
     * Send one request to a route that answers only at the project's home region. A `308` is followed once, with the
     * same method, headers (the credential included) and body, only to an https regional gateway host of the same
     * organization for the same path and query. Every other redirect, a second `308` and any other target throw
     * K9O_REDIRECT_REFUSED before the credential is sent there. 304 and every non-3xx answer are returned.
     *
     * @param callable(string, string, list<string>, ?string): array<string, mixed> $send one exchange that never follows redirects
     * @param list<string> $headers
     * @return array<string, mixed>
     * @throws KError K9O_REDIRECT_REFUSED
     */
    public static function sendHomeRegion(callable $send, string $method, string $url, #[\SensitiveParameter] array $headers, ?string $body): array
    {
        $res = $send($method, $url, $headers, $body);
        foreach ([false, true] as $followed) {
            $status = (int) ($res['status'] ?? 0);
            if (($res['error'] ?? '') !== '' || $status < 300 || $status > 399 || $status === 304) {
                return $res;
            }
            $location = $res['location'] ?? null;
            if ($status !== 308 || $followed) {
                $origin = is_string($location) ? self::originLabel(self::resolveLocation($url, $location)) : null;
                throw self::redirectRefusal($status, $origin, $followed && $status === 308 ? 'too_many' : 'not_a_redirect');
            }
            $url = self::homeTarget($url, is_string($location) ? $location : null, $status);
            $res = $send($method, $url, $headers, $body);
        }
        return $res;
    }
}
