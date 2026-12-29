<?php

declare(strict_types=1);

namespace K9o;

/**
 * Operator-self namespace — $client->me. Cross-org; org-plane routes under /me.
 * Sub-namespaces: profile / sessions / apiTokens.
 *
 * Sub-namespace helper classes live in this file (loaded with Me;
 * instantiated only here) to avoid PSR-4 one-file-per-class ceremony.
 */
final class Me
{
    public readonly MeProfile $profile;
    public readonly MeSessions $sessions;
    public readonly MeApiTokens $apiTokens;

    public function __construct(HttpClientConfig $config)
    {
        $this->profile = new MeProfile($config);
        $this->sessions = new MeSessions($config);
        $this->apiTokens = new MeApiTokens($config);
    }
}

/** @internal */
final class MeProfile
{
    private const FIELDS = ['displayName' => 'display_name', 'locale' => 'locale', 'timezone' => 'timezone'];

    public function __construct(private readonly HttpClientConfig $config) {}

    public function get(): Envelope
    {
        return HttpTransport::request($this->config, 'GET', UrlGrammar::orgPath('me'));
    }

    /**
     * PATCH /me. Pass only the fields to change (displayName, locale, timezone); an explicit null is sent as null.
     *
     * @param array{displayName?: ?string, locale?: ?string, timezone?: ?string} $fields
     */
    public function update(array $fields): Envelope
    {
        $patch = [];
        foreach ($fields as $k => $v) {
            if (!is_string($k) || !isset(self::FIELDS[$k])) {
                throw new KError('K9O_INVALID_FIELD_VALUE', sprintf('unknown profile field "%s"', (string) $k),
                    ['field' => (string) $k, 'reason' => 'unknown_option']);
            }
            $patch[self::FIELDS[$k]] = $v;
        }
        return HttpTransport::request($this->config, 'PATCH', UrlGrammar::orgPath('me'), $patch === [] ? new \stdClass() : $patch);
    }
}

/** @internal */
final class MeSessions
{
    public function __construct(private readonly HttpClientConfig $config) {}

    public function list(): Envelope
    {
        return HttpTransport::request($this->config, 'GET', UrlGrammar::orgPath('me/sessions'));
    }

    /** DELETE /me/sessions/<id>: end one of your own sessions, with any client sessions started from it. `data` carries `revoked` and `ids`. */
    public function revoke(string $sessionId): Envelope
    {
        return HttpTransport::request($this->config, 'DELETE', UrlGrammar::orgPath('me/sessions/' . rawurlencode($sessionId)));
    }

    /** POST /me/sessions/revoke-all */
    public function revokeAll(): Envelope
    {
        return HttpTransport::request($this->config, 'POST', UrlGrammar::orgPath('me/sessions/revoke-all'));
    }
}

/** @internal */
final class MeApiTokens
{
    private const MANIFEST_FIELDS = [
        'tier' => 'tier', 'projects' => 'projects', 'resourceClasses' => 'resource_classes',
        'collections' => 'collections', 'cidrs' => 'cidrs',
    ];

    public function __construct(private readonly HttpClientConfig $config) {}

    public function list(): Envelope
    {
        return HttpTransport::request($this->config, 'GET', UrlGrammar::orgPath('me/api-tokens'));
    }

    /**
     * POST /me/api-tokens { label, scope_manifest, ttl_seconds? }. `$scopeManifest` is an array with the
     * keys (each may be null for "no restriction"): 'tier' (readonly / readwrite / admin, required), 'projects',
     * 'resourceClasses', 'collections', 'cidrs'. The response carries the token's plaintext once.
     *
     * @param array{tier?: ?string, projects?: ?list<string>, resourceClasses?: ?list<string>, collections?: ?array<string, mixed>, cidrs?: ?list<string>} $scopeManifest
     */
    public function create(string $label, array $scopeManifest, ?int $ttlSeconds = null): Envelope
    {
        $manifest = Options::wire($scopeManifest, self::MANIFEST_FIELDS, 'scopeManifest');
        $body = ['label' => $label, 'scope_manifest' => $manifest === [] ? new \stdClass() : $manifest];
        if ($ttlSeconds !== null) $body['ttl_seconds'] = $ttlSeconds;
        return HttpTransport::request($this->config, 'POST', UrlGrammar::orgPath('me/api-tokens'), $body);
    }

    public function delete(string $tokenId): Envelope
    {
        return HttpTransport::request($this->config, 'DELETE', UrlGrammar::orgPath('me/api-tokens/' . rawurlencode($tokenId)));
    }
}
