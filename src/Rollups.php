<?php

declare(strict_types=1);

namespace K9o;

/**
 * Rollups — $client->rollups: find, read and follow the rollups of the project's datasets. Creating, listing per
 * dataset, deleting and re-attesting them is `$client->analytics->rollups`.
 *
 *   list()                                  GET /@<slug>/rollups
 *   read($rollupSlug, $from, $to, $dims)   GET /@<slug>/rollups/<rollup>/read
 *   subscribe($rollupSlug, $options)       GET /@<slug>/rollups/<rollup>/subscribe  (SSE)
 *
 * Callers must be members of the project; project service tokens and extension tokens cannot call these routes.
 * Reading and following need `datasets:read` on the rollup's dataset and `datasets:query`.
 */
final class Rollups
{
    public function __construct(private readonly HttpClientConfig $config) {}

    /** GET /@<slug>/rollups: every rollup whose dataset you can read, with its read and subscribe endpoints. */
    public function list(): Envelope
    {
        return HttpTransport::request($this->config, 'GET', DatasetChecks::path($this->config, 'rollups', 'rollups'));
    }

    /**
     * GET /@<slug>/rollups/<rollup>/read: the cells for a time range. `$from` and `$to` are ISO 8601 (default: the last 24
     * hours; at most 50000 cells). `$dims` projects dimensions (a list or a comma-separated string); only `count`,
     * `sum`, `min` and `max` measures combine under a projection. A cell below the cohort threshold comes back as
     * `['status' => 'suppressed', 'reason' => 'cohort_below_k']`; `coverage` reports the range, the last fold and
     * whether it is complete.
     *
     * @param list<string>|string|null $dims
     */
    public function read(string $rollupSlug, ?string $from = null, ?string $to = null, array|string|null $dims = null): Envelope
    {
        $seg = DatasetChecks::segment($rollupSlug, 'rollupSlug');
        $q = [];
        if ($from !== null) {
            $q['from'] = $from;
        }
        if ($to !== null) {
            $q['to'] = $to;
        }
        if ($dims !== null) {
            $q['dims'] = is_array($dims) ? implode(',', $dims) : $dims;
        }
        return HttpTransport::request($this->config, 'GET', DatasetChecks::path($this->config, 'rollups', 'rollups/' . $seg . '/read'), null, $q);
    }

    /**
     * Follow a rollup live: one event per closed cell (SSE event `cell`). Yields the frame's `payload` as an array with
     * `cellKey`, `bucket`, `dims`, `final`, `measures`, and these added fields: `suppressed` (bool; true when the cell
     * is below the cohort threshold, `status` is then `suppressed`, `reason` is `cohort_below_k` and `dims` and
     * `measures` are null) and `eventId` (the frame's id; the gateway resends the last 5 seconds on a reconnect, and
     * repeats are dropped by it). Fields the gateway adds later are kept as sent.
     *
     * It is the reader behind `realtime->subscribe`: it reconnects with `Last-Event-ID` (the frame's SSE `id`, the resume
     * cursor), ignores `:hb` heartbeats (every 15 seconds), reopens after the at most 300 seconds a connection lasts,
     * and gives up on a connection that is silent for the idle limit. A `resync` frame (action `reread-source`) means
     * the position is lost: `onResync` is called with `['reason' => ..., 'action' => ...]`; re-read the cells with
     * `read` there. A 4xx answer (for example 429 `K9O_SUBSCRIPTION_LIMIT_EXCEEDED` or 409 `K9O_STATE_CONFLICT`) is
     * thrown once as a KError. The stream ends when the access token expires; the next connection then fails with the
     * 401 as a KError. A rollup with no closed cell yet sends nothing but heartbeats. Stop by leaving the `foreach`.
     *
     * @param array{fromSequence?: int, onResync?: callable(array<string, mixed>): mixed, idleTimeoutMs?: int} $options
     * @return \Generator<int, array<string, mixed>>
     */
    public function subscribe(string $rollupSlug, array $options = []): \Generator
    {
        $seg = DatasetChecks::segment($rollupSlug, 'rollupSlug');
        $path = DatasetChecks::path($this->config, 'rollups', 'rollups/' . $seg . '/subscribe');
        foreach (array_keys($options) as $k) {
            if (!in_array($k, ['fromSequence', 'onResync', 'idleTimeoutMs'], true)) {
                throw DatasetChecks::invalid(sprintf('unknown option "%s"; allowed: fromSequence, onResync, idleTimeoutMs', (string) $k), ['option' => (string) $k]);
            }
        }
        $first = [];
        if (array_key_exists('fromSequence', $options)) {
            $from = $options['fromSequence'];
            if (!is_int($from) || $from < 0) {
                throw DatasetChecks::invalid('fromSequence must be a whole number, 0 or more', ['fromSequence' => $from]);
            }
            $first['from_sequence'] = (string) $from;
            unset($options['fromSequence']);
        }
        $accept = static function (array $frame, ?string $name, ?string $sseId): ?array {
            if ($name !== 'cell') {
                return null;
            }
            $cell = is_array($frame['payload'] ?? null) ? $frame['payload'] : [];
            $eventId = is_string($frame['event_id'] ?? null) && $frame['event_id'] !== '' ? $frame['event_id'] : null;
            $suppressed = ($cell['status'] ?? null) === 'suppressed';
            if (array_key_exists('cell_key', $cell)) {
                $cell['cellKey'] = $cell['cell_key'];
                unset($cell['cell_key']);
            }
            $cell = $cell + ['cellKey' => null, 'bucket' => null, 'dims' => null, 'final' => null, 'measures' => null];
            $cell['suppressed'] = $suppressed;
            if ($suppressed) {
                $cell['status'] = 'suppressed';
                $cell['reason'] = is_string($cell['reason'] ?? null) ? $cell['reason'] : null;
            }
            $cell['eventId'] = $eventId ?? ($sseId !== null && $sseId !== '' ? $sseId : null);
            $dedupe = $cell['eventId'];
            return [$cell, $dedupe, $sseId !== null && $sseId !== '' ? $sseId : $dedupe];
        };
        return Realtime::feed($this->config, $path, [], $options, $first, ['accept' => $accept]);
    }
}
