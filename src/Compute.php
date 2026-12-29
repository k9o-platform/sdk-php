<?php

declare(strict_types=1);

namespace K9o;

/**
 * Compute namespace (Compute LLMs registry). Composition: $client->compute->llms.
 *
 * LLM registry (ids come from list()) + invoke (sync) + invokeStream (Generator).
 */
final class Compute
{
    public readonly Compute\Llms $llms;

    public function __construct(HttpClientConfig $config)
    {
        $this->llms = new Compute\Llms($config);
    }
}
