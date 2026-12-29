<?php

declare(strict_types=1);

namespace K9o\Vault;

/**
 * Reads the download's bytes as they arrive, holding at most one line, with an incremental SHA-256. `update()` each chunk
 * exactly as received; `finish()` once at the end of the stream.
 *
 * The file is NDJSON: a `header` line, `item` lines, an `end` line, each ending in one `\n`, and nothing after. Empty lines
 * are skipped when reading, but their bytes are covered by the digest. It is complete from the file alone; nothing here
 * says more than that, because the file is not signed.
 */
final class WrappedKeysFileChecker
{
    public const FORMAT = 'k9o.wrapped-keys-download';
    public const VERSION = 1;
    /** The longest line the checker reads. A longer one is not this format. */
    public const MAX_LINE_BYTES = 1 << 20;

    private \HashContext $hash;
    private string $line = '';
    private int $lineBytes = 0;
    private bool $sawHeader = false;
    private bool $afterEnd = false;
    private bool $endNewline = false;
    private int $items = 0;
    private int $total = 0;
    private ?string $downloadId = null;
    private ?string $computed = null;
    private ?string $stated = null;
    private int|float|null $statedCount = null;
    /** @var array{reason: string, message: string}|null */
    private ?array $bad = null;

    public function __construct()
    {
        $this->hash = hash_init('sha256');
    }

    public function update(string $chunk): void
    {
        $length = strlen($chunk);
        $this->total += $length;
        $start = 0;
        while ($start < $length && ($i = strpos($chunk, "\n", $start)) !== false) {
            $this->push(substr($chunk, $start, $i - $start));
            $this->endLine(true);
            $start = $i + 1;
        }
        if ($start < $length) {
            $this->push($start === 0 ? $chunk : substr($chunk, $start));
        }
    }

    private function push(string $part): void
    {
        if ($this->bad !== null || $part === '') {
            return;
        }
        if ($this->afterEnd) {
            $this->fail('bytes_after_end', 'There are bytes after the end line.');
            return;
        }
        $this->lineBytes += strlen($part);
        if ($this->lineBytes > self::MAX_LINE_BYTES) {
            $this->fail('line_too_long', 'A line is longer than this format allows.');
            return;
        }
        $this->line .= $part;
    }

    private function fail(string $reason, string $message): void
    {
        $this->bad ??= ['reason' => $reason, 'message' => $message];
    }

    private function reset(): void
    {
        $this->line = '';
        $this->lineBytes = 0;
    }

    private function endLine(bool $hadNewline): void
    {
        if ($this->bad !== null) {
            $this->reset();
            return;
        }
        if ($this->afterEnd) {
            // The newline that ends the end line is the last byte; any further byte, a second newline included, is invalid.
            if ($this->endNewline) {
                $this->fail('bytes_after_end', 'There are bytes after the end line.');
            } else {
                $this->endNewline = true;
            }
            $this->reset();
            return;
        }
        $bytes = $this->line;
        $this->reset();
        if ($bytes === '') {
            // An empty line is skipped when reading, but the digest covers it.
            if ($hadNewline) {
                hash_update($this->hash, "\n");
            }
            return;
        }
        $parsed = json_decode($bytes, false);
        if ($parsed === null && json_last_error() !== JSON_ERROR_NONE) {
            // The last line, cut off before its newline, is a download that stopped; any other line that is not JSON is not this format.
            if (!$hadNewline) {
                return;
            }
            $this->fail('bad_json', 'A line is not JSON.');
            return;
        }
        if (!$parsed instanceof \stdClass) {
            $this->fail('bad_json', 'A line is not a JSON object.');
            return;
        }
        $o = (array) $parsed;
        $kind = $o['line'] ?? null;
        if (!$this->sawHeader) {
            if ($kind !== 'header') {
                $this->fail('no_header', 'The file does not start with a header line.');
                return;
            }
            if (($o['format'] ?? null) !== self::FORMAT) {
                $this->fail('wrong_format', 'This is not a wrapped-keys download.');
                return;
            }
            $version = $o['version'] ?? null;
            if (!(is_int($version) || is_float($version)) || $version != self::VERSION) {
                $shown = array_key_exists('version', $o) ? (is_scalar($version) ? json_encode($version) : 'unknown') : 'undefined';
                $this->fail('unknown_version', sprintf('This file is version %s; this SDK reads version %d. Update the SDK.', $shown, self::VERSION));
                return;
            }
            $this->sawHeader = true;
            $this->downloadId = is_string($o['download_id'] ?? null) ? $o['download_id'] : null;
        } elseif ($kind === 'header') {
            $this->fail('header_repeated', 'The file has a second header line.');
            return;
        } elseif ($kind === 'item') {
            $this->items++;
        } elseif ($kind === 'end') {
            $this->computed = hash_final($this->hash);
            $this->stated = is_string($o['sha256'] ?? null) ? $o['sha256'] : null;
            $count = $o['item_count'] ?? null;
            $this->statedCount = is_int($count) || is_float($count) ? $count : null;
            $this->afterEnd = true;
            $this->endNewline = $hadNewline;
            return;
        } else {
            $this->fail('unknown_line', sprintf('The file has a line this SDK does not know (%s). Update the SDK.', is_string($kind) ? $kind : 'no name'));
            return;
        }
        // Not the end line: its bytes and its newline are covered by the digest.
        hash_update($this->hash, $bytes);
        if ($hadNewline) {
            hash_update($this->hash, "\n");
        }
    }

    /** The verdict at the end of the stream. Call once. */
    public function finish(): WrappedKeysFileCheck
    {
        // A last line that never got its newline is read now.
        if ($this->bad === null && !$this->afterEnd && $this->lineBytes > 0) {
            $this->endLine(false);
        }
        $make = fn (string $state, ?string $reason, string $message, bool $noKeys = false): WrappedKeysFileCheck =>
            new WrappedKeysFileCheck($state, $reason, $message, $this->downloadId, $this->items, $noKeys, $this->computed, $this->stated);
        if ($this->bad !== null) {
            return $make('invalid', $this->bad['reason'], $this->bad['message']);
        }
        if ($this->total === 0) {
            return $make('incomplete', 'empty_file', 'The file is empty: the download did not start or was cut off. Start a new download.');
        }
        if (!$this->sawHeader) {
            return $make('incomplete', 'no_header', 'The file has no header line: the download was cut off. Start a new download.');
        }
        if (!$this->afterEnd) {
            return $make('incomplete', 'missing_end', 'The file has no end line: the download stopped early. Keep what you have and start a new download.');
        }
        if (!$this->endNewline) {
            return $make('incomplete', 'end_without_newline', 'The end line has no newline after it: the download was cut off. Start a new download.');
        }
        if ($this->statedCount === null || $this->stated === null) {
            return $make('invalid', 'bad_end_line', 'The end line has no item count or digest.');
        }
        if ((float) $this->statedCount !== (float) $this->items) {
            return $make('invalid', 'item_count_mismatch', sprintf('The end line says %s items and the file holds %d.', json_encode($this->statedCount), $this->items));
        }
        if ($this->stated !== $this->computed) {
            return $make('invalid', 'digest_mismatch', 'The digest on the end line does not match the bytes before it.');
        }
        if ($this->items === 0) {
            return $make('complete', null, 'This project has no keys under your own key.', true);
        }
        return $make('complete', null, sprintf('Complete: %d wrapped keys, and the end line is the last line. The file is not signed; compare its digest with the status to check it against the audit record.', $this->items));
    }

    /**
     * Check a whole file held in memory (a string), a readable stream resource, or any iterable of string chunks (an
     * array, a generator, `WrappedKeysDownload::$body`).
     *
     * @param string|resource|iterable<string> $source
     */
    public static function check(mixed $source): WrappedKeysFileCheck
    {
        $c = new self();
        if (is_string($source)) {
            $c->update($source);
        } elseif (is_resource($source)) {
            while (!feof($source)) {
                $chunk = fread($source, 65536);
                if ($chunk === false) {
                    break;
                }
                $c->update($chunk);
            }
        } elseif (is_iterable($source)) {
            foreach ($source as $chunk) {
                if (!is_string($chunk)) {
                    throw new \K9o\KError('K9O_INVALID_FIELD_VALUE', 'vault.wrappedKeys.check: every chunk must be a string', ['field' => 'source']);
                }
                $c->update($chunk);
            }
        } else {
            throw new \K9o\KError('K9O_INVALID_FIELD_VALUE', 'vault.wrappedKeys.check: source must be a string, a stream or an iterable of string chunks', ['field' => 'source']);
        }
        return $c->finish();
    }
}
