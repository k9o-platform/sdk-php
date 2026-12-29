<?php

declare(strict_types=1);

namespace K9o\ExtensionBinding;

use K9o\Envelope;

/**
 * The only way a generated extension binding (K9o\ExtensionsGenerated) reaches the network. The implementation owns the
 * credential, the URL, redirects and retries; a generated file holds none of them. `$op` is one entry of the class's
 * OPERATIONS table. `K9o\ExtensionTransport` is the SDK's implementation.
 */
interface Transport
{
    /** @param array{method: string, path: string, params: list<string>, body: string} $op */
    public function call(array $op, array $pathParams, array $query, mixed $body): mixed;

    public function invoke(string $slug, string $function, mixed $payload): Envelope;
}
