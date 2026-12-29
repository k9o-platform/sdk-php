<?php

declare(strict_types=1);

namespace K9o;

/**
 * KError — the closed-taxonomy exception thrown by every k9o surface
 * on non-2xx gateway responses or SDK-side validation failures.
 *
 * PHP idiomatic shape: throw K9o\KError.
 * Code-narrowing: callers catch K9o\KError and switch on $e->code.
 */
class KError extends \Exception
{
    // Parent Exception declares $code as int (untyped, default 0). We can't shadow
    // that with our typed string property — PHP 8.5 raises a fatal. Instead store
    // the K9O code under a different name and expose it via __get('code') so the
    // the documented `$e->code` access keeps working.
    private string $kerrorCode;
    public array $context;
    public ?string $recommendation;
    public ?int $status;
    public ?string $requestId;
    public ?float $retryAfterSec;

    public function __construct(
        string $code,
        string $message,
        array $context = [],
        ?string $recommendation = null,
        ?int $status = null,
        ?string $requestId = null,
        ?float $retryAfterSec = null
    ) {
        parent::__construct($message);
        $this->kerrorCode = $code;
        $this->context = $context;
        $this->recommendation = $recommendation;
        $this->status = $status;
        $this->requestId = $requestId;
        $this->retryAfterSec = $retryAfterSec;
    }

    /**
     * Magic property accessor — preserves the spec's `$e->code` shape.
     * Returns the K9O code string for `$e->code` (rather than parent
     * Exception's int code which defaults to 0).
     */
    public function __get(string $name): mixed
    {
        if ($name === 'code') {
            return $this->kerrorCode;
        }
        return null;
    }

    public function __isset(string $name): bool
    {
        return $name === 'code';
    }

    /** The step-up challenge of a 401 `K9O_STEP_UP_REQUIRED`, or null (any other error, or no challenge in it). */
    public function stepUp(): ?StepUpChallenge
    {
        return StepUpChallenge::fromError($this);
    }

    public function withRecommendation(string $rec): self
    {
        return new self(
            $this->kerrorCode,
            $this->getMessage(),
            $this->context,
            $rec,
            $this->status,
            $this->requestId,
            $this->retryAfterSec
        );
    }

    public function __toString(): string
    {
        if ($this->status !== null) {
            return sprintf('[%s] %s (status=%d)', $this->kerrorCode, $this->getMessage(), $this->status);
        }
        return sprintf('[%s] %s', $this->kerrorCode, $this->getMessage());
    }

    /**
     * Rehydrate a wire KError payload into a typed KError.
     *
     * The body's `request_id` wins; `$headerRequestId` (the `x-k9o-request-id` response header) fills it when the body has none.
     *
     * @param array<string, mixed> $wire
     */
    public static function fromWire(array $wire, ?int $status, ?string $headerRequestId = null): self
    {
        $rec = $wire['recommendation'] ?? null;
        $recommendation = null;
        $retry = null;
        if (is_string($rec)) {
            $recommendation = $rec;
        } elseif (is_array($rec) && !array_is_list($rec)) {
            if (isset($rec['action']) && is_string($rec['action'])) {
                $recommendation = $rec['action'];
            } elseif (isset($rec['note']) && is_string($rec['note'])) {
                $recommendation = $rec['note'];
            }
            $r = $rec['retry_after_sec'] ?? null;
            if ((is_int($r) || is_float($r)) && is_finite((float) $r) && $r >= 0) {
                $retry = (float) $r;
            }
        }
        $code = $wire['code'] ?? null;
        $message = $wire['message'] ?? null;
        $context = $wire['context'] ?? null;
        $rid = $wire['request_id'] ?? $wire['requestId'] ?? null;
        return new self(
            is_string($code) ? $code : 'K9O_INTERNAL_ERROR',
            is_string($message) ? $message : '',
            is_array($context) ? $context : [],
            $recommendation,
            $status,
            is_string($rid) && $rid !== '' ? $rid : ($headerRequestId !== null && $headerRequestId !== '' ? $headerRequestId : null),
            $retry
        );
    }
}
