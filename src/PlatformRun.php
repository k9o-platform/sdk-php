<?php

declare(strict_types=1);

namespace K9o;

/** @internal A call the platform moved to a run, and where the call was sent. */
final readonly class PlatformRun
{
    public function __construct(
        public string $runId,
        public ?int $retryAfterSec,
        public string $url
    ) {}
}
