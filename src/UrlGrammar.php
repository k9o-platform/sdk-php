<?php

declare(strict_types=1);

namespace K9o;

/**
 * URL grammar helpers.
 */
final class UrlGrammar
{
    private const SLUG_RE = '/^[a-z][a-z0-9-]{1,62}$/D';

    /** The convenience default when the caller passes no baseUrl. A default value only: never used to parse a host. */
    public const DEFAULT_BASE_URL = 'https://api.k9o.dev';

    /** `api` or `api-staging`, optionally followed by `-<rgn>`: the label that marks a gateway host. */
    private const API_LABEL = '/^(api|api-staging)(?:-([a-z]{2}[0-9]{2}))?$/D';

    private function __construct() {}

    /**
     * Validate + normalise a baseUrl (scheme + host + optional port; no path, query or fragment).
     *
     * @throws KError K9O_INVALID_BASE_URL on violation
     */
    public static function validateBaseUrl(string $baseUrl): string
    {
        $parsed = parse_url($baseUrl);
        if ($parsed === false || !isset($parsed['scheme']) || !isset($parsed['host'])) {
            throw new KError(
                'K9O_INVALID_BASE_URL',
                sprintf('baseUrl "%s" is not a valid URL', $baseUrl),
                ['baseUrl' => $baseUrl],
                'Pass scheme + host like "https://api.k9o.dev".'
            );
        }
        if (!in_array($parsed['scheme'], ['http', 'https'], true)) {
            throw new KError(
                'K9O_INVALID_BASE_URL',
                sprintf('baseUrl "%s" uses unsupported scheme "%s"; expected http or https', $baseUrl, $parsed['scheme']),
                ['baseUrl' => $baseUrl, 'scheme' => $parsed['scheme']]
            );
        }
        if (isset($parsed['path']) && $parsed['path'] !== '' && $parsed['path'] !== '/') {
            throw new KError(
                'K9O_INVALID_BASE_URL',
                sprintf('baseUrl "%s" must not contain a path segment; got "%s"', $baseUrl, $parsed['path']),
                ['baseUrl' => $baseUrl, 'path' => $parsed['path']]
            );
        }
        if (isset($parsed['query']) || isset($parsed['fragment'])) {
            throw new KError(
                'K9O_INVALID_BASE_URL',
                sprintf('baseUrl "%s" must not contain query or fragment', $baseUrl),
                ['baseUrl' => $baseUrl]
            );
        }
        $hostPort = isset($parsed['port']) ? $parsed['host'] . ':' . $parsed['port'] : $parsed['host'];
        return $parsed['scheme'] . '://' . $hostPort;
    }

    /**
     * Read the org slug and region out of a gateway host without knowing its apex. The gateway label is `api` or
     * `api-staging`, optionally followed by `-<rgn>`; the label before it is the org slug and whatever follows it is
     * the apex. Returns null for any other shape (localhost, an IP, a single-label host, a host with no gateway
     * label), which callers use exactly as given.
     *
     * @return array{orgSlug: ?string, family: string, region: ?string, apex: string}|null
     */
    public static function parseApiHost(string $host): ?array
    {
        $labels = explode('.', strtolower($host));
        foreach ($labels as $l) {
            if ($l === '') {
                return null;
            }
        }
        $build = static function (string $gatewayLabel, ?string $orgSlug, array $rest): ?array {
            if (preg_match(self::API_LABEL, $gatewayLabel, $m) !== 1 || $rest === []) {
                return null;
            }
            return ['orgSlug' => $orgSlug, 'family' => $m[1], 'region' => ($m[2] ?? '') === '' ? null : $m[2], 'apex' => implode('.', $rest)];
        };
        $n = count($labels);
        // Org host first: <org>.<api[-rgn]>.<apex>.
        if ($n >= 3 && preg_match(self::SLUG_RE, $labels[0]) === 1 && !str_ends_with($labels[0], '-')
            && preg_match(self::API_LABEL, $labels[1]) === 1) {
            return $build($labels[1], $labels[0], array_slice($labels, 2));
        }
        // Platform host: api.<apex>.
        if ($n >= 2 && preg_match(self::API_LABEL, $labels[0]) === 1) {
            return $build($labels[0], null, array_slice($labels, 1));
        }
        return null;
    }

    /**
     * Resolve the effective baseUrl. baseUrl is OPTIONAL: omitted, it defaults to DEFAULT_BASE_URL (the public
     * cloud, a convenience only). When the (validated) host is a platform host (`api.<apex>` or
     * `api-staging.<apex>`, any apex) and an orgSlug is supplied, the canonical org host `<orgSlug>.<host>` is
     * composed. Any other host (an org host already, an internal or air-gapped host, localhost) passes through
     * unchanged; orgSlug is then only sent as a header.
     *
     * @throws KError K9O_INVALID_BASE_URL on path/scheme/query/fragment violation
     * @throws KError K9O_INVALID_FIELD_VALUE on malformed orgSlug during derivation
     */
    public static function resolveBaseUrl(?string $baseUrl, ?string $orgSlug = null): string
    {
        $validated = self::validateBaseUrl($baseUrl ?? self::DEFAULT_BASE_URL);
        $parsed = parse_url($validated);
        $host = isset($parsed['host']) ? self::parseApiHost($parsed['host']) : null;
        if ($host !== null && $host['orgSlug'] === null && $host['region'] === null && $orgSlug !== null && $orgSlug !== '') {
            self::validateSlug($orgSlug, 'org');
            $hostPort = $parsed['host'] . (isset($parsed['port']) ? ':' . $parsed['port'] : '');
            return $parsed['scheme'] . '://' . $orgSlug . '.' . $hostPort;
        }
        return $validated;
    }

    /**
     * Validate an org/project slug.
     *
     * @throws KError K9O_INVALID_FIELD_VALUE on violation
     */
    public static function validateSlug(string $slug, string $kind): void
    {
        if (!preg_match(self::SLUG_RE, $slug) || str_ends_with($slug, '-')) {
            throw new KError(
                'K9O_INVALID_FIELD_VALUE',
                sprintf('%s_slug "%s" does not match required format ^[a-z][a-z0-9-]{1,62}$ (must not end with hyphen)', $kind, $slug),
                ['slug' => $slug, 'kind' => $kind]
            );
        }
    }

    public static function projectPath(string $projectSlug, string $subResource): string
    {
        $cleaned = ltrim($subResource, '/');
        return '/@' . $projectSlug . '/' . $cleaned;
    }

    public static function orgPath(string $resource): string
    {
        return '/' . ltrim($resource, '/');
    }

    public static function platformPath(string $resource): string
    {
        return '/' . ltrim($resource, '/');
    }
}
