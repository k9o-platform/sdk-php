<?php

declare(strict_types=1);

namespace K9o\Compute;

use K9o\Envelope;
use K9o\HttpClientConfig;
use K9o\HttpTransport;
use K9o\KError;
use K9o\Studio;
use K9o\UrlGrammar;

/**
 * client->compute->llms->*. list/read/invoke + streaming invokeStream (a Generator). Error code:
 * K9O_LLM_PROVIDER_UNAVAILABLE when the inference endpoint is unavailable.
 */
final class Llms
{
    public function __construct(private readonly HttpClientConfig $config) {}

    /** Inference parameters the gateway reads (top-level body fields next to `prompt`). */
    private const PARAM_FIELDS = [
        'maxTokens' => 'max_tokens',
        'temperature' => 'temperature',
        'usageType' => 'usage_type',
    ];

    /**
     * GET /@<slug>/compute/llms. Each model in the envelope's data is `['id', 'provider' (self_hosted, anthropic or
     * openai), 'provider_class' (platform or tenant_key), 'modality' (text_completion, text_completion_with_tools or
     * embeddings), 'invocable', 'price_in', 'price_out' (US dollars per million tokens, or null), 'price_unit' (always
     * usd_per_million_tokens)]`; `reason` (tenant_key_only) is present only when `invocable` is false.
     */
    public function list(): Envelope
    {
        $slug = Studio::requireProjectSlug($this->config, 'compute.llms');
        return HttpTransport::request($this->config, 'GET',
            UrlGrammar::projectPath($slug, 'compute/llms'));
    }

    /** GET /@<slug>/compute/llms/<id>. The model has the same fields as an item of list(). */
    public function read(string $modelId): Envelope
    {
        $slug = Studio::requireProjectSlug($this->config, 'compute.llms');
        return HttpTransport::request($this->config, 'GET',
            UrlGrammar::projectPath($slug, 'compute/llms/' . rawurlencode($modelId)));
    }

    /**
     * Synchronous inference: POST /@<slug>/compute/llms/<id>/invoke { prompt, max_tokens?, temperature?, usage_type? }.
     * `$params` takes maxTokens / temperature / usageType. The envelope's data
     * is `['model_id', 'content', 'finish_reason', 'usage' => ['prompt_tokens', 'completion_tokens', 'total_tokens'],
     * 'usage_type']`.
     *
     * @param array{maxTokens?: int, temperature?: float|int, usageType?: string} $params
     */
    public function invoke(string $modelId, string $prompt, array $params = []): Envelope
    {
        $slug = Studio::requireProjectSlug($this->config, 'compute.llms');
        $body = $this->invokeBody($prompt, $params);
        return HttpTransport::request($this->config, 'POST',
            UrlGrammar::projectPath($slug, 'compute/llms/' . rawurlencode($modelId) . '/invoke'),
            $body);
    }

    /**
     * Streaming inference (SSE per-token). Yields parsed chunk arrays. Consume with
     * `foreach ($llms->invokeStream(...) as $chunk)`. Throws KError when the stream ends with an error or before the
     * reply is complete: discard the text received so far.
     *
     * @param array{maxTokens?: int, temperature?: float|int, usageType?: string} $params
     * @return \Generator<int, array<string, mixed>>
     */
    public function invokeStream(string $modelId, string $prompt, array $params = []): \Generator
    {
        $slug = Studio::requireProjectSlug($this->config, 'compute.llms');
        $body = $this->invokeBody($prompt, $params);
        yield from HttpTransport::streamSse($this->config, 'POST',
            UrlGrammar::projectPath($slug, 'compute/llms/' . rawurlencode($modelId) . '/invoke-stream'),
            $body, complete: true);
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function invokeBody(string $prompt, array $params): array
    {
        $body = ['prompt' => $prompt];
        foreach ($params as $k => $v) {
            if (!is_string($k) || !isset(self::PARAM_FIELDS[$k])) {
                throw new KError('K9O_INVALID_FIELD_VALUE', sprintf('unknown inference parameter "%s"', (string) $k),
                    ['field' => (string) $k, 'reason' => 'unknown_option']);
            }
            if ($v !== null) $body[self::PARAM_FIELDS[$k]] = $v;
        }
        return $body;
    }
}
