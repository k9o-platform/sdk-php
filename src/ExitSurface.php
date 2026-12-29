<?php

declare(strict_types=1);

namespace K9o;

/**
 * Exit — $client->exit. Read-only: the signed deletion receipts of a project.
 *
 *   attestations->list()      GET /@<slug>/exit/attestations
 *   attestations->get($id)    GET /@<slug>/exit/attestations/<id>
 *
 * Needs the project-auditor role or higher. A deployment without the key service answers 501 `K9O_NOT_IMPLEMENTED`.
 * (The class is named ExitSurface because `Exit` is a reserved word in PHP.)
 */
final class ExitSurface
{
    public readonly ExitAttestations $attestations;

    public function __construct(HttpClientConfig $config)
    {
        $this->attestations = new ExitAttestations($config);
    }
}
