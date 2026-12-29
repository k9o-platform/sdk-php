<?php

declare(strict_types=1);

namespace K9o\Vault;

use K9o\DatasetChecks;
use K9o\Envelope;
use K9o\HttpClientConfig;
use K9o\HttpTransport;
use K9o\KError;
use K9o\StepUp;
use K9o\StepUpChallenge;
use K9o\UrlGrammar;
use K9o\Vault;

/**
 * The wrapped-keys download: `$k9o->vault->wrappedKeys`. Every key of the project that your own key protects, as the
 * platform stores it, in one file you keep.
 *
 *   download()      POST /@<slug>/vault/wrapped-keys/download      (org admin or owner, step-up `key_export.zk_download`)
 *   status($id)     GET  /@<slug>/vault/wrapped-keys/downloads/<id>
 *
 * The file is NDJSON: a `header` line, `item` lines, an `end` line; each line, `end` included, ends in one `\n`, and
 * nothing follows. It is complete only when the `end` line and its one newline are the last bytes. A download that stops
 * early has no `end` line. The file carries no signature: `sha256` on the `end` line covers every byte before it, and the
 * platform's audit record holds the same digest, so {@see WrappedKeysFileChecker} says "complete" from the file alone and
 * `compare()` says "matches the audit record" only after comparing it with the status.
 *
 * A download is long: keep reading. The platform ends it if you stop reading for 60 seconds. `download()` sets no time
 * limit of its own; write each chunk to disk as it arrives and give the same chunk to the checker.
 */
final class WrappedKeys
{
    private const GATEWAY_REPORT_TEXT = [
        'last_page_sent' => 'the gateway reported: last page sent',
        'disconnected' => 'the gateway reported: the connection was closed',
        'reader_too_slow' => 'the gateway reported: the connection was closed because no byte was taken for 60 seconds',
        'gateway_shutdown' => 'the gateway reported: the gateway was stopping',
    ];

    /** The header that carries a person's browser-approved hand-off proof. */
    public const STEP_UP_HANDOFF_HEADER = 'x-k9o-step-up-handoff';
    private const OP = 'vault.wrappedKeys.download';
    private const KNOWN_END_REASONS = ['reader_too_slow', 'disconnected', 'gateway_shutdown', 'subject_erased', 'project_discharged', 'idle_limit', 'time_limit', 'failed', 'interrupted'];

    public function __construct(private readonly HttpClientConfig $config) {}

    /**
     * Start a download and return its body as a stream. Needs an org admin or owner of the project's organization, the
     * `key:export` permission and a fresh step-up (401 `K9O_STEP_UP_REQUIRED`).
     *
     * `$stepUp` is the same hook as `keys->rotate`: on the 401 it is called once and the request is sent once more with
     * the `x-k9o-step-up-proof` header. `$stepUpHandoff` is a person's browser-approved hand-off proof (action
     * `key_export.zk_download`), sent once in `x-k9o-step-up-handoff`. Both together throw `K9O_INVALID_FIELD_VALUE`
     * before any request. The proof is one try: whatever the gateway answers is thrown.
     *
     * Errors before the first byte: 503 `K9O_WRAPPED_KEYS_DOWNLOAD_BUSY` and `K9O_WRAPPED_KEYS_PREPARE_TIMEOUT` (wait
     * `retryAfterSec`), 409 `K9O_WRAPPED_KEYS_CUSTODY_CHANGING`, 409 `K9O_WRAPPED_KEYS_STORE_INVALID`, 409
     * `K9O_PROJECT_CREDENTIALS_RETIRED`, 410 `K9O_PROJECT_ZEROIZED`, 409 `K9O_PROJECT_ERASED`, 503
     * `K9O_AUDIT_LEDGER_WRITE_FAILED`. Never retried by the SDK.
     *
     * @param (callable(StepUpChallenge, string, string): array{method: string, proof: array<string, mixed>})|null $stepUp
     */
    public function download(?callable $stepUp = null, #[\SensitiveParameter] ?string $stepUpHandoff = null): WrappedKeysDownload
    {
        if ($stepUpHandoff !== null) {
            if ($stepUp !== null) {
                throw DatasetChecks::invalid(self::OP . ': stepUp and stepUpHandoff cannot be used together: a request proves in one way', ['field' => 'stepUpHandoff']);
            }
            if (preg_match('/\A[A-Za-z0-9_-]{16,512}\z/', $stepUpHandoff) !== 1) {
                throw DatasetChecks::invalid(self::OP . ': stepUpHandoff must be the proof string from the approved hand-off', ['field' => 'stepUpHandoff']);
            }
        }
        $slug = Vault::requireProjectSlug($this->config, 'vault.wrappedKeys');
        $path = UrlGrammar::projectPath($slug, 'vault/wrapped-keys/download');
        $accept = 'application/x-ndjson';
        if ($stepUpHandoff !== null) {
            $opened = HttpTransport::openStream($this->config, 'POST', $path, $accept, [self::STEP_UP_HANDOFF_HEADER => $stepUpHandoff]);
        } else {
            try {
                $opened = HttpTransport::openStream($this->config, 'POST', $path, $accept);
            } catch (KError $e) {
                $challenge = $e->status === 401 ? $e->stepUp() : null;
                if ($stepUp === null || $challenge === null) {
                    throw $e;
                }
                $proof = StepUp::proofHeader($this->config, 'POST', $path, $challenge, $stepUp, self::OP);
                // Exactly once: whatever this answers is final.
                $opened = HttpTransport::openStream($this->config, 'POST', $path, $accept, ['x-k9o-step-up-proof' => $proof]);
            }
        }
        $id = $opened['headers']['x-k9o-download-id'] ?? null;
        return new WrappedKeysDownload($id !== null && $id !== '' ? $id : null, $opened['chunks']);
    }

    /**
     * How a download stands, from the audit record. No step-up. 404 `K9O_WRAPPED_KEYS_DOWNLOAD_NOT_FOUND`.
     *
     * `data` is the gateway's answer with its names: `download_id`, `state` (`running`, `generated` or `ended`),
     * `requested_by`, `started_at`, `generated_at`, `ended_at`, `ended_reason` (`reader_too_slow`, `disconnected`, `gateway_shutdown`, `subject_erased`, `project_discharged`,
     * `idle_limit`, `time_limit`, `failed` or `interrupted`; a value this SDK does not know reads as `failed` in `compare()`),
     * `bytes_delivered` (an integer or null: what the gateway says it sent, the gateway's claim and never proof that the
     * tenant has the bytes), `staged_rows_deleted_at` (a time or null: when the platform deleted the staged rows after the last
     * page), `gateway_report` (null, or `last_page_sent`, `disconnected`, `reader_too_slow` or `gateway_shutdown`: a claim shown
     * only through `gatewayReportText()`), `planned` (null, or `items` by key kind (`zk_wrapped`, `subject_field`, `blind_index`, `backup`,
     * `vault_secret`) as sent, `excluded_for_erasure`, `excluded_telemetry_day_keys` and, when sent, `excluded_platform_key`, `excluded_protected_values` (protected values the file leaves out; the project export covers them and may hold them in plain form, so protect that file. On our cloud, this isn't available yet for a project that uses its own key (BYOK or HYOK).) and `excluded_bus_seeds`; a count that is missing is not known, never 0), `final`,
     * `sha256` (the digest on the audit record once `generated`) and `ledger` (null, or `started` and `generated`, each
     * null or `event_type`, `sequence_number`, `hash`). A field left out reads as null; a field this SDK does not know is
     * kept.
     */
    public function status(string $downloadId): Envelope
    {
        $slug = Vault::requireProjectSlug($this->config, 'vault.wrappedKeys');
        if (preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', $downloadId) !== 1) {
            throw DatasetChecks::invalid('vault.wrappedKeys.status: downloadId must be the id the download gave', ['field' => 'downloadId']);
        }
        $r = HttpTransport::request($this->config, 'GET', UrlGrammar::projectPath($slug, 'vault/wrapped-keys/downloads/' . $downloadId));
        if (!is_array($r->data)) {
            return $r;
        }
        $d = $r->data;
        foreach (['download_id', 'state', 'requested_by', 'started_at', 'generated_at', 'ended_at', 'ended_reason', 'bytes_delivered', 'staged_rows_deleted_at', 'gateway_report', 'final', 'sha256'] as $f) {
            $d[$f] ??= null;
        }
        if (is_array($d['planned'] ?? null)) {
            $p = $d['planned'];
            foreach (['excluded_for_erasure', 'excluded_telemetry_day_keys'] as $f) {
                $p[$f] ??= null;
            }
            $p['items'] = is_array($p['items'] ?? null) ? $p['items'] : [];
            $d['planned'] = $p;
        } else {
            $d['planned'] = null;
        }
        if (is_array($d['ledger'] ?? null)) {
            $l = $d['ledger'];
            foreach (['started', 'generated'] as $f) {
                $e = is_array($l[$f] ?? null) ? $l[$f] : null;
                if ($e !== null) {
                    foreach (['event_type', 'sequence_number', 'hash'] as $g) {
                        $e[$g] ??= null;
                    }
                }
                $l[$f] = $e;
            }
            $d['ledger'] = $l;
        } else {
            $d['ledger'] = null;
        }
        return new Envelope($d, $r->meta);
    }

    /**
     * Check a whole file (a string), a readable stream, or an iterable of its chunks. To check while writing to disk, feed
     * each chunk to a {@see WrappedKeysFileChecker}.
     *
     * @param string|resource|iterable<string> $source
     */
    public function check(mixed $source): WrappedKeysFileCheck
    {
        return WrappedKeysFileChecker::check($source);
    }

    /**
     * Compare a checked file with `status($downloadId)` (the envelope or its `data`). Only a complete file can match, and
     * it matches only when the status is `generated` and its `sha256` equals the digest worked out from the bytes.
     *
     * @param Envelope|array<string, mixed> $status
     */
    public function compare(WrappedKeysFileCheck $check, Envelope|array $status): WrappedKeysCompare
    {
        $s = $status instanceof Envelope ? $status->data : $status;
        $s = is_array($s) ? $s : [];
        $r = $this->compareCore($check, $s);
        return new WrappedKeysCompare($r->result, $r->message, self::gatewayReportText($s));
    }

    /**
     * The one way the gateway's report is shown (the status or its `data`): `the gateway reported: ...`, or null for no report
     * or one this SDK does not know. It is the gateway's claim and never says the file was delivered or downloaded.
     *
     * @param Envelope|array<string, mixed> $status
     */
    public static function gatewayReportText(Envelope|array $status): ?string
    {
        $s = $status instanceof Envelope ? $status->data : $status;
        $r = is_array($s) ? ($s['gateway_report'] ?? null) : null;
        return is_string($r) ? (self::GATEWAY_REPORT_TEXT[$r] ?? null) : null;
    }

    /** @param array<string, mixed> $s */
    private function compareCore(WrappedKeysFileCheck $check, array $s): WrappedKeysCompare
    {
        if ($check->state !== 'complete') {
            return new WrappedKeysCompare('file_not_complete', 'The file is not complete, so it is not compared with the audit record.');
        }
        $state = $s['state'] ?? null;
        if ($state === 'running') {
            return new WrappedKeysCompare('not_generated_yet', 'The audit record does not show this download as generated yet; ask again in a few seconds.');
        }
        if ($state === 'ended') {
            $reason = $s['ended_reason'] ?? null;
            $r = is_string($reason) && in_array($reason, self::KNOWN_END_REASONS, true) ? $reason : 'failed';
            return new WrappedKeysCompare('download_ended_early', sprintf('The audit record says this download ended early (%s), but the file looks complete. Do not rely on this file; start a new download.', $r));
        }
        $stated = $s['sha256'] ?? null;
        if ($state === 'generated' && is_string($stated) && $stated === $check->computedSha256) {
            return new WrappedKeysCompare('matches_audit_record', "The file's digest matches the audit record of this download.");
        }
        return new WrappedKeysCompare('differs_from_audit_record', "The file's digest differs from the audit record of this download. Do not rely on this file; start a new download.");
    }
}
