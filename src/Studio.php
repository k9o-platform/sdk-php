<?php

declare(strict_types=1);

namespace K9o;

/**
 * Studio namespace (workflows + dashboards).
 *
 * Composition: $client->studio->workflows + $client->studio->dashboards.
 * PHP idiom: camelCase methods + throw K9o\KError + Envelope return.
 */
final class Studio
{
    public readonly Studio\Workflows $workflows;
    public readonly Studio\Dashboards $dashboards;

    public function __construct(HttpClientConfig $config)
    {
        $this->workflows = new Studio\Workflows($config);
        $this->dashboards = new Studio\Dashboards($config);
    }

    /** @internal */
    public static function requireProjectSlug(HttpClientConfig $config, string $surface): string
    {
        if ($config->projectSlug === null || $config->projectSlug === '') {
            throw new KError(
                'K9O_MISSING_PROJECT_CONTEXT',
                $surface . ' operations require projectSlug bound on the client'
            );
        }
        return $config->projectSlug;
    }
}
