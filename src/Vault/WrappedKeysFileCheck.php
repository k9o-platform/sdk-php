<?php

declare(strict_types=1);

namespace K9o\Vault;

/**
 * The verdict on a wrapped-keys download file.
 *
 * `state` is `complete` (the `end` line and its one newline are the last bytes, and the item count and the digest on it
 * match the bytes), `incomplete` (the download stopped or was cut off: keep what you have and start a new download) or
 * `invalid` (the bytes are not this format or contradict themselves). `reason` is a machine code (`empty_file`,
 * `no_header`, `missing_end`, `end_without_newline`, `wrong_format`, `unknown_version`, `unknown_line`, `bad_json`,
 * `line_too_long`, `header_repeated`, `bytes_after_end`, `item_count_mismatch`, `digest_mismatch`, `bad_end_line`), or
 * null when the file is complete.
 */
final class WrappedKeysFileCheck
{
    public function __construct(
        public readonly string $state,
        public readonly ?string $reason,
        /** One sentence for a person. */
        public readonly string $message,
        /** From the `header` line; null when there is none. */
        public readonly ?string $downloadId,
        /** The `item` lines read. */
        public readonly int $itemCount,
        /** True when the file is complete and holds no items: this project has no keys under your own key. */
        public readonly bool $noKeys,
        /** SHA-256 (lowercase hex) of every byte before the `end` line, worked out here; null when no `end` line was read. */
        public readonly ?string $computedSha256,
        /** The `sha256` the `end` line states; null when there is none. */
        public readonly ?string $statedSha256
    ) {}
}
