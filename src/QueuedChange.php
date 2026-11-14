<?php

declare(strict_types=1);

namespace K9o;

/**
 * A single-record write that was queued for approval instead of applied (HTTP 202): the change as it was proposed.
 * Decision fields (approver, decision time, reason, expiry) are not part of this answer; read the full change with
 * `$k9o->approvals->get($change->id)`.
 *
 * A write sent with `require_approval()` answers with a queued change, or with the normal envelope of the write when
 * an `auto_approve` policy applied it at once. Tell them apart with `QueuedChange::is_queued_write($result)`:
 *
 * <code>
 * $result = $k9o->from('orders')->require_approval()->insert(['total' => 90]);
 * if (QueuedChange::is_queued_write($result)) {
 *     $change = QueuedChange::from_envelope($result);
 *     $k9o->approvals->approve($change->id);
 * }
 * </code>
 */
final class QueuedChange
{
    /**
     * @param array<string|int, mixed> $proposed_payload insert: the record; update: the patch; delete: empty
     */
    public function __construct(
        /** `apr_<base62>`; pass it to `approvals->get`, `approve` or `reject`. */
        public readonly string $id,
        public readonly string $status,
        public readonly string $collection,
        /** `insert`, `update` or `delete`. */
        public readonly string $operation,
        public readonly string $maker_id,
        public readonly array $proposed_payload,
        /** The record the change targets; null for an insert. */
        public readonly ?string $target_record_id
    ) {}

    /** True when the write was queued for approval (HTTP 202) instead of applied. */
    public static function is_queued_write(Envelope $result): bool
    {
        $data = $result->data;
        return $result->meta->approval?->status === 'pending_approval'
            && is_array($data)
            && ($data['status'] ?? null) === 'pending_approval';
    }

    /** The queued change of a write answer. Throws KError K9O_INVALID_FIELD_VALUE when the write was applied. */
    public static function from_envelope(Envelope $result): self
    {
        if (!self::is_queued_write($result)) {
            throw new KError('K9O_INVALID_FIELD_VALUE', 'the write was applied, not queued; there is no queued change to read');
        }
        $d = $result->data;
        return new self(
            (string) ($d['id'] ?? ''),
            'pending_approval',
            (string) ($d['collection'] ?? ''),
            (string) ($d['operation'] ?? ''),
            (string) ($d['makerId'] ?? ''),
            is_array($d['proposedPayload'] ?? null) ? $d['proposedPayload'] : [],
            isset($d['targetRecordId']) ? (string) $d['targetRecordId'] : null
        );
    }
}
