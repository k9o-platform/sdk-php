<?php

declare(strict_types=1);

namespace K9o\Vault;

/**
 * `result` is `matches_audit_record`, `differs_from_audit_record`, `not_generated_yet`, `download_ended_early` or
 * `file_not_complete`.
 *
 * `gatewayReport` is the gateway's claim in the words of `WrappedKeys::gatewayReportText()`, or null. It never changes
 * `result`: the file alone decides whether it is complete, and the report is never shown as delivered or downloaded.
 */
final class WrappedKeysCompare
{
    public function __construct(
        public readonly string $result,
        public readonly string $message,
        public readonly ?string $gatewayReport = null
    ) {}
}
