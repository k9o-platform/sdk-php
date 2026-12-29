<?php

declare(strict_types=1);

namespace K9o;

/**
 * A single-record write that was queued for approval instead of applied (HTTP 202): the change as it was proposed.
 * Decision fields (approver, decision time, reason, expiry) are not part of this answer; read the full change with
 * `$k9o->approvals->get($change->id)`.
 *
 * A write sent with `requireApproval()` answers with a queued change, or with the normal envelope of the write when
 * an `auto_approve` policy applied it at once. Tell them apart with `QueuedChange::isQueuedWrite($result)`:
 *
 * <code>
 * $result = $k9o->from('orders')->requireApproval()->insert(['total' => 90]);
 * if (QueuedChange::isQueuedWrite($result)) {
 *     $change = QueuedChange::fromEnvelope($result);
 *     $k9o->approvals->approve($change->id);
 * }
 * </code>
 */
final class QueuedChange
{
    /**
     * @param array<string|int, mixed> $proposedPayload insert: the record; update: the patch; delete: empty
     */
    public function __construct(
        /** `apr_<base62>`; pass it to `approvals->get`, `approve` or `reject`. */
        public readonly string $id,
        public readonly string $status,
        public readonly string $collection,
        /** `insert`, `update` or `delete`. */
        public readonly string $operation,
        public readonly string $makerId,
        public readonly array $proposedPayload,
        /** The record the change targets; null for an insert. */
        public readonly ?string $targetRecordId
    ) {}

    /** True when the write was queued for approval (HTTP 202) instead of applied. */
    public static function isQueuedWrite(Envelope $result): bool
    {
        $data = $result->data;
        return $result->meta->approval?->status === 'pending_approval'
            && is_array($data)
            && ($data['status'] ?? null) === 'pending_approval';
    }

    /** The queued change of a write answer. Throws KError K9O_INVALID_FIELD_VALUE when the write was applied. */
    public static function fromEnvelope(Envelope $result): self
    {
        if (!self::isQueuedWrite($result)) {
            throw new KError('K9O_INVALID_FIELD_VALUE', 'the write was applied, not queued; there is no queued change to read');
        }
        $d = $result->data;
        return new self(
            (string) ($d['id'] ?? ''),
            'pending_approval',
            (string) ($d['collection'] ?? ''),
            (string) ($d['operation'] ?? ''),
            (string) ($d['maker_id'] ?? ''),
            is_array($d['proposed_payload'] ?? null) ? $d['proposed_payload'] : [],
            isset($d['target_record_id']) ? (string) $d['target_record_id'] : null
        );
    }
}
