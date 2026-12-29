<?php

declare(strict_types=1);

namespace K9o;

/**
 * Standard envelope returned by every k9o surface on success.
 *
 * The `meta` properties are camelCase and are read from the gateway's snake_case names. `data` is the gateway's
 * own answer, decoded to arrays, with its field names.
 */
class Envelope
{
    public function __construct(
        public readonly mixed $data,
        public readonly Meta $meta
    ) {}

    /**
     * @param array<string, mixed> $wire
     */
    public static function fromWire(array $wire): self
    {
        $meta = $wire['meta'] ?? [];
        // A page that carries its cursor beside `data` (`next_cursor`) reads the same way as one that carries it in
        // `meta.cursor`: `$response->meta->cursor->next`.
        if (is_array($meta) && !isset($meta['cursor']) && array_key_exists('next_cursor', $wire)
            && ($wire['next_cursor'] === null || is_string($wire['next_cursor']))) {
            $meta['cursor'] = ['next' => $wire['next_cursor']];
        }
        return new self(
            $wire['data'] ?? null,
            Meta::fromWire($meta)
        );
    }
}

/**
 * Meta accessor sugar. Sub-namespaces are nullable; null
 * when the gateway didn't send the corresponding sub-namespace.
 */
class Meta
{
    public function __construct(
        public readonly ?MetaCursor $cursor = null,
        public readonly ?MetaSubscription $subscription = null,
        public readonly ?MetaIdempotency $idempotency = null,
        public readonly array $warnings = [],
        public readonly array $cost = [],
        public readonly ?MetaTiming $timing = null,
        public readonly ?MetaContext $context = null,
        public readonly ?MetaApproval $approval = null,
        public readonly ?string $projectId = null,
        /** Raw SQL: the row cap applied (`client->query`). */
        public readonly ?int $limit = null,
        /** Raw SQL: whether the result was cut. */
        public readonly ?bool $truncated = null,
        /** Raw SQL: which cap cut it, "rows" or "bytes"; null unless truncated. */
        public readonly ?string $truncatedBy = null
    ) {}

    /**
     * @param array<string, mixed> $wire
     */
    public static function fromWire(array $wire): self
    {
        $cursor = isset($wire['cursor']) && is_array($wire['cursor'])
            ? new MetaCursor($wire['cursor']['next'] ?? null, $wire['cursor']['total_count'] ?? null)
            : null;
        $sub = isset($wire['subscription']) && is_array($wire['subscription'])
            ? new MetaSubscription((bool) ($wire['subscription']['is_initial'] ?? false))
            : null;
        $idem = isset($wire['idempotency']) && is_array($wire['idempotency'])
            ? new MetaIdempotency((bool) ($wire['idempotency']['replayed'] ?? false))
            : null;
        $warnings = [];
        foreach ($wire['warnings'] ?? [] as $w) {
            if (is_array($w)) {
                $warnings[] = new MetaWarning($w['code'] ?? '', $w['message'] ?? '');
            }
        }
        $timing = isset($wire['timing']) && is_array($wire['timing'])
            ? new MetaTiming((int) ($wire['timing']['total_ms'] ?? 0))
            : null;
        $context = isset($wire['context']) && is_array($wire['context']) && isset($wire['context']['request_id'])
            ? new MetaContext((string) $wire['context']['request_id'])
            : null;
        $approval = isset($wire['approval']) && is_array($wire['approval']) && is_string($wire['approval']['status'] ?? null)
            ? new MetaApproval($wire['approval']['status'])
            : null;
        $pid = $wire['context']['project_id'] ?? $wire['project_id'] ?? null;
        $projectId = is_string($pid) ? $pid : null;
        $limit = is_int($wire['limit'] ?? null) ? $wire['limit'] : null;
        $truncated = is_bool($wire['truncated'] ?? null) ? $wire['truncated'] : null;
        $truncatedBy = is_string($wire['truncated_by'] ?? null) ? $wire['truncated_by'] : null;
        return new self($cursor, $sub, $idem, $warnings, $wire['cost'] ?? [], $timing, $context, $approval, $projectId, $limit, $truncated, $truncatedBy);
    }
}

class MetaCursor
{
    public function __construct(public readonly ?string $next, public readonly ?int $totalCount) {}
}

class MetaSubscription
{
    public function __construct(public readonly bool $isInitial) {}
}

class MetaIdempotency
{
    public function __construct(public readonly bool $replayed) {}
}

class MetaWarning
{
    public function __construct(public readonly string $code, public readonly string $message) {}
}

class MetaTiming
{
    public function __construct(public readonly int $totalMs) {}
}

/** Present on a write that was queued for approval: repeats the queued change's status. */
class MetaApproval
{
    public function __construct(public readonly string $status) {}
}

class MetaContext
{
    public function __construct(public readonly string $requestId) {}
}
