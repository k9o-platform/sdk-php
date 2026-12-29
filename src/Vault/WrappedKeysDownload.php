<?php

declare(strict_types=1);

namespace K9o\Vault;

/**
 * A started wrapped-keys download. Read `body` to the end without long pauses: the platform ends the download if you stop
 * reading for 60 seconds. Write each chunk to disk and give the same chunk to a {@see WrappedKeysFileChecker}.
 */
final class WrappedKeysDownload
{
    /**
     * @param \Generator<int, string> $body the file's bytes, chunk by chunk; it can be read once
     */
    public function __construct(
        /** From the `x-k9o-download-id` header; use it for `status()`. Null if the gateway sent none. */
        public readonly ?string $downloadId,
        public readonly \Generator $body
    ) {}
}
