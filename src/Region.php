<?php

declare(strict_types=1);

namespace K9o;

/**
 * Regional host resolution.
 *
 * A region-free org host `<org>.api.<rest>` (or `<org>.api-staging.<rest>`) redirects GET/HEAD only and refuses a
 * request carrying a body, Authorization or cookie. The SDK learns the region with ONE unauthenticated `HEAD /` that
 * does NOT follow redirects, takes the 308 `Location`, caches the regional origin per client config, and sends every
 * request there.
 *
 * Nothing here knows an apex: the host comes from the configured baseUrl and `<rest>` is whatever follows the
 * gateway label, so public-cloud, internal-apex, air-gapped and localhost deployments all work. Only a region-free
 * org host (see UrlGrammar::parseApiHost) is probed; the probe carries no credential and no default header; the
 * Location is trusted only if https, no userinfo, no port, and its host is exactly the same org and the same
 * remainder with a region code appended to the gateway label. A definite answer is cached; a network failure of the
 * probe is not. `421 K9O_WRONG_REGION` (the organization or its project is in another region): `followRefusal`.
 */
final class Region
{
    /** Routes whose answer can come from code behind the gateway (an extension, a function, an MCP server, a model, billing): a 421 there is not the gateway's. The key set is read from one address only. */
    private const PASS_THROUGH = '#\A(/@[^/]+)?/(billing(/|\z)|(extensions/|mcp/?\z|mcp/servers/[^/]+/call/?\z|functions/[^/]+/invoke/?\z|compute/llms/[^/]+/invoke(-stream)?/?\z|ai/|data/[^/]+/actions/[^/]+/?\z|showroom/agent/invoke/?\z|rampart/jwks/?\z))#';

    /** A dot segment, a backslash or a control character can move a path to another route. */
    private const MOVES_THE_PATH = '~[\x00-\x1f\\\\\x7f]|(\A|/)\.\.?(/|\z)~';
    private const PLAIN_ESCAPE = '~%(2[de]|3[0-9]|4[0-9a-f]|5[0-9af]|6[1-9a-f]|7[0-9ae])~i';

    private const PROOF_HEADERS = ['x-k9o-step-up-proof', 'x-k9o-step-up-handoff'];
    private const REPEATABLE_METHODS = ['GET', 'HEAD', 'PUT', 'DELETE'];

    /** @var \WeakMap<HttpClientConfig, string>|null */
    private static ?\WeakMap $cache = null;

    private function __construct() {}

    /** The regional origin a `Location` may name for `$host`, or null if it is not exactly that. Pure. */
    public static function originFromLocation(string $host, string $location, string $base): ?string
    {
        $from = UrlGrammar::parseApiHost($host);
        if ($from === null || $from['orgSlug'] === null || $from['region'] !== null) {
            return null;
        }
        if (preg_match('/[\x00-\x20\x7f\\\\]/', $location) === 1) {
            return null;
        }
        $abs = $location;
        if (preg_match('#^[A-Za-z][A-Za-z0-9+.-]*:#', $abs) !== 1) {
            // Relative reference: resolve against the configured base.
            $b = parse_url($base);
            if ($b === false || !isset($b['scheme'], $b['host'])) {
                return null;
            }
            $origin = $b['scheme'] . '://' . $b['host'] . (isset($b['port']) ? ':' . $b['port'] : '');
            if (str_starts_with($abs, '//')) {
                $abs = $b['scheme'] . ':' . $abs;
            } elseif (str_starts_with($abs, '/')) {
                $abs = $origin . $abs;
            } else {
                $abs = $origin . '/' . $abs;
            }
        }
        $u = parse_url($abs);
        if ($u === false || ($u['scheme'] ?? '') !== 'https' || isset($u['user']) || isset($u['pass'])
            || isset($u['port']) || !isset($u['host'])) {
            return null;
        }
        if (preg_match('#^[a-z]+://[^/?\#]*[@:]#i', $abs) === 1) {
            return null; // userinfo or an (empty) port that parse_url may have swallowed
        }
        $h = strtolower($u['host']);
        $to = UrlGrammar::parseApiHost($h);
        if ($to === null || $to['region'] === null || $to['orgSlug'] !== $from['orgSlug']
            || $to['family'] !== $from['family'] || $to['apex'] !== $from['apex']) {
            return null;
        }
        return 'https://' . $h;
    }

    /** The regional address `$baseUrl` (a 421's `context.base_url`) names for the organization `$asked` was sent to, or null. Pure. */
    public static function originFromRefusal(string $asked, mixed $baseUrl): ?string
    {
        // The registry's address, exactly: no user information, port, path, query or fragment can be spelled this way.
        if (!is_string($baseUrl) || preg_match('#\Ahttps://([a-z0-9.-]+)/?\z#', $baseUrl, $named) !== 1) {
            return null;
        }
        $askedHost = strtolower((string) parse_url($asked, PHP_URL_HOST));
        $host = $named[1];
        $from = UrlGrammar::parseApiHost($askedHost);
        $to = UrlGrammar::parseApiHost($host);
        if ($from === null || $from['orgSlug'] === null || $to === null || $to['region'] === null || $host === $askedHost) {
            return null;
        }
        if ($to['orgSlug'] !== $from['orgSlug'] || $to['family'] !== $from['family'] || $to['apex'] !== $from['apex']) {
            return null;
        }
        return 'https://' . $host;
    }

    /** Decided on the path as a server may read it. In doubt it passes through: the only cost is a 421 that is not followed. */
    public static function passesThrough(string $path): bool
    {
        $read = (string) preg_replace_callback(
            self::PLAIN_ESCAPE,
            static fn (array $m): string => chr((int) hexdec($m[1])),
            substr($path, 0, strcspn($path, '?#')),
        );
        $read = strtolower((string) preg_replace('~/{2,}~', '/', $read));
        return preg_match(self::MOVES_THE_PATH, $read) === 1 || preg_match(self::PASS_THROUGH, $read) === 1;
    }

    /**
     * True for a call that is safe to send twice and carries no single-use proof.
     *
     * @param list<string> $headerLines
     */
    public static function maySendAgain(string $method, #[\SensitiveParameter] array $headerLines): bool
    {
        foreach ($headerLines as $line) {
            if (in_array(strtolower(trim(explode(':', $line, 2)[0])), self::PROOF_HEADERS, true)) {
                return false;
            }
        }
        return in_array(strtoupper($method), self::REPEATABLE_METHODS, true);
    }

    /**
     * Answer the gateway's `421 K9O_WRONG_REGION`: remember the regional address it names for this client, and give
     * back the URL to send the same call to once, or null when the answer stays the caller's. A call that is not safe
     * to repeat gets null, and the next call goes to the new address. Nothing is sent to an address that is not this
     * organization's own, nor again to the host that answered.
     *
     * @param list<string> $headerLines
     * @param bool $followed one flag per call: a call follows one 421 at most, however often it is retried
     * @param bool $track false for a call sent to an origin of its own, which must not move the client
     * @param string|null $answered the URL that answered, when a followed redirect may have left `$url`
     */
    public static function followRefusal(
        HttpClientConfig $config,
        int $status,
        string $content,
        string $method,
        string $url,
        string $path,
        #[\SensitiveParameter] array $headerLines,
        bool &$followed,
        bool $track = true,
        ?string $answered = null
    ): ?string {
        if ($status !== 421 || $followed || self::passesThrough($path)) {
            return null;
        }
        $body = json_decode($content, true);
        if (!is_array($body) || ($body['code'] ?? null) !== 'K9O_WRONG_REGION' || !is_string($body['message'] ?? null)) {
            return null;
        }
        $context = $body['context'] ?? null;
        $origin = self::originFromRefusal($url, is_array($context) ? ($context['base_url'] ?? null) : null);
        if ($origin === null) {
            return null;
        }
        $followed = true;
        if ($track) {
            self::$cache ??= new \WeakMap();
            self::$cache[$config] = $origin;
        }
        // A followed redirect may already have ended at that address.
        if ('https://' . strtolower((string) parse_url($answered ?? $url, PHP_URL_HOST)) === $origin) {
            return null;
        }
        if (!self::maySendAgain($method, $headerLines)) {
            return null;
        }
        return $origin . preg_replace('#^[a-zA-Z][a-zA-Z0-9+.-]*://[^/?\#]*#', '', $url);
    }

    /**
     * The address a request is sent to. A `.` or `..` segment in the path, percent-encoded or not, is refused before
     * anything is sent; the query is not checked.
     *
     * @throws KError K9O_INVALID_FIELD_VALUE
     */
    public static function requestUrl(HttpClientConfig $config, string $path, ?string $origin = null): string
    {
        foreach (explode('/', substr($path, 0, strcspn($path, '?#'))) as $segment) {
            if (DatasetChecks::isDotSegment($segment)) {
                throw new KError('K9O_INVALID_FIELD_VALUE', 'request path must not contain a dot segment');
            }
        }
        return rtrim($origin ?? self::resolve($config), '/') . $path;
    }

    /** The origin requests for this client go to: the cached regional origin once learned, else the configured base. */
    public static function resolve(HttpClientConfig $config): string
    {
        self::$cache ??= new \WeakMap();
        if (isset(self::$cache[$config])) {
            return self::$cache[$config];
        }
        $configured = $config->baseUrl;
        $parts = parse_url($configured);
        $host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';
        $parsedHost = $host === '' ? null : UrlGrammar::parseApiHost($host);
        if ($parsedHost === null || $parsedHost['orgSlug'] === null || $parsedHost['region'] !== null) {
            self::$cache[$config] = $configured;
            return $configured;
        }
        // The probe: no Authorization, no cookie, none of the configured default headers.
        $res = HttpTransport::send($config, 'HEAD', rtrim($configured, '/') . '/', ['accept: */*'], null);
        if ($res['error'] !== '' || $res['status'] === 429 || $res['status'] >= 500) {
            return $configured; // says nothing about the address: not cached
        }
        $origin = $configured;
        if ($res['status'] === 308 && $res['location'] !== null) {
            $origin = self::originFromLocation($host, $res['location'], $configured) ?? $configured;
        }
        self::$cache[$config] = $origin;
        return $origin;
    }
}
