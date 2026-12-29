<?php

declare(strict_types=1);

namespace K9o;

/**
 * `$client->projects->mode`. Read-only: a person changes the mode in the Console, one way (`test` to `live`), and the
 * gateway refuses `PUT /settings/mode` for every token but that Console session, so there is no setter here.
 */
final class ProjectMode
{
    public function __construct(private readonly HttpClientConfig $config)
    {
    }

    /**
     * GET /@<project>/settings/mode. `data` is `['mode' => 'test'|'live']`. Needs a `projectSlug` bound on the client
     * (throws `K9O_MISSING_PROJECT_CONTEXT` without one, sending nothing). A caller that may not read gets 403
     * `K9O_RBAC_DENY`.
     *
     * @throws KError
     */
    public function get(): Envelope
    {
        $slug = ApprovalChecks::projectSlug($this->config, 'projects.mode');
        UrlGrammar::validateSlug($slug, 'project');
        return HttpTransport::request($this->config, 'GET', UrlGrammar::projectPath($slug, 'settings/mode'));
    }
}
