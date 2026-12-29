<?php

declare(strict_types=1);

namespace K9o\Org;

use K9o\Envelope;
use K9o\HttpClientConfig;
use K9o\HttpTransport;
use K9o\UrlGrammar;

/** client->org->defaultLlm (ORG_ADMIN; tier-gated). */
final class DefaultLlm
{
    public function __construct(private readonly HttpClientConfig $config) {}

    /** GET /default-llm — the org-default LLM. */
    public function get(): Envelope
    {
        return HttpTransport::request($this->config, 'GET', UrlGrammar::orgPath('default-llm'));
    }

    /** PATCH /default-llm { model_id } (ORG_ADMIN; tier-gated). */
    public function set(string $modelId): Envelope
    {
        return HttpTransport::request($this->config, 'PATCH', UrlGrammar::orgPath('default-llm'),
            ['model_id' => $modelId]);
    }
}
