<?php

declare(strict_types=1);

namespace K9o;

/**
 * Org lifecycle namespace (collection-style) — $client->orgs.
 * Distinct from $client->org (singular bound-org namespace).
 */
final class Orgs
{
    public function __construct(private readonly HttpClientConfig $config) {}

    public function list(): Envelope
    {
        return HttpTransport::request($this->config, 'GET', UrlGrammar::orgPath('orgs'));
    }

    public function get(string $orgSlug): Envelope
    {
        UrlGrammar::validateSlug($orgSlug, 'org');
        return HttpTransport::request($this->config, 'GET', UrlGrammar::orgPath('orgs/' . rawurlencode($orgSlug)));
    }

    public function restore(string $orgId): Envelope
    {
        return HttpTransport::request($this->config, 'POST', UrlGrammar::orgPath('orgs/' . rawurlencode($orgId) . '/restore'));
    }

    public function current(): Envelope
    {
        return HttpTransport::request($this->config, 'GET', UrlGrammar::orgPath('org'));
    }
}
