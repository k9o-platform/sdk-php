<?php

declare(strict_types=1);

namespace K9o\Studio;

use K9o\Envelope;
use K9o\HttpClientConfig;
use K9o\HttpTransport;
use K9o\Studio;
use K9o\UrlGrammar;

/** client->studio->workflows->runs->*. */
final class WorkflowRuns
{
    public function __construct(private readonly HttpClientConfig $config) {}

    /** GET /@<slug>/workflows/<id>/runs — pages with `limit` / `cursor` (the route has no status filter). */
    public function list(string $workflowId, ?int $limit = null, ?string $cursor = null): Envelope
    {
        $slug = Studio::requireProjectSlug($this->config, 'studio.workflows');
        $q = [];
        if ($limit !== null) $q['limit'] = (string) $limit;
        if ($cursor !== null) $q['cursor'] = $cursor;
        return HttpTransport::request($this->config, 'GET',
            UrlGrammar::projectPath($slug, 'workflows/' . rawurlencode($workflowId) . '/runs'),
            null, $q);
    }

    public function read(string $workflowId, string $runId): Envelope
    {
        $slug = Studio::requireProjectSlug($this->config, 'studio.workflows');
        return HttpTransport::request($this->config, 'GET',
            UrlGrammar::projectPath($slug,
                'workflows/' . rawurlencode($workflowId) . '/runs/' . rawurlencode($runId)));
    }

    public function cancel(string $workflowId, string $runId): Envelope
    {
        $slug = Studio::requireProjectSlug($this->config, 'studio.workflows');
        return HttpTransport::request($this->config, 'POST',
            UrlGrammar::projectPath($slug,
                'workflows/' . rawurlencode($workflowId) . '/runs/' . rawurlencode($runId) . '/cancel'));
    }
}
