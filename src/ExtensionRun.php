<?php

declare(strict_types=1);

namespace K9o;

/** A run, as the platform reports it. A call to an extension that outlasts the request goes on as one. */
final readonly class ExtensionRun
{
    /** `queued`, `running`, `finished`, `failed` or `cancelled`. */
    public string $state;
    /** The status the extension answered with; null until the run is `finished`. */
    public ?int $httpStatus;
    /** Whether the platform kept the answer. False for a project whose keys are its own (BYOK, HYOK). */
    public bool $resultStored;
    /** Why the run is `failed`: one of the platform's own reasons. */
    public ?string $reason;
    /** The code the extension's function gave when it failed. Written by the extension, not the platform. */
    public ?string $functionCode;
    /** The message the extension's function gave when it failed. Written by the extension, not the platform. */
    public ?string $functionMessage;
    /** How much the run has written so far, as the platform counted it. */
    public ?array $writes;
    /** What the extension says about its progress. Written by the extension: show it as such, as plain text. */
    public ?string $extensionProgress;
    /** When the run was made, as the platform gives it (ISO 8601); null when not known. */
    public ?string $createdAt;
    /** When the run ended, as the platform gives it (ISO 8601); null when not known. */
    public ?string $endedAt;

    /** @internal @param array<string, mixed> $wire */
    public function __construct(public string $runId, array $wire)
    {
        $text = static fn (string $key): ?string => is_string($wire[$key] ?? null) ? $wire[$key] : null;
        $result = is_array($wire['result'] ?? null) ? $wire['result'] : [];
        $this->state = (string) $wire['state'];
        $this->httpStatus = is_int($result['http_status'] ?? null) ? $result['http_status'] : null;
        $this->resultStored = is_string($result['body'] ?? null);
        $this->reason = $text('reason');
        $this->functionCode = $text('function_code');
        $this->functionMessage = $text('function_message');
        $this->writes = is_array($wire['writes'] ?? null) ? $wire['writes'] : null;
        $this->extensionProgress = $text('progress');
        $this->createdAt = $text('created_at');
        $this->endedAt = $text('ended_at');
    }
}
