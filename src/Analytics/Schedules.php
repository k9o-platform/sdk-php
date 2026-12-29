<?php

declare(strict_types=1);

namespace K9o\Analytics;

use K9o\DatasetChecks;
use K9o\Envelope;
use K9o\HttpClientConfig;
use K9o\HttpTransport;

/**
 * Recurring materializations into one dataset — $client->analytics->schedules. Each run copies a collection into the
 * dataset with its creator's current access.
 *
 * A schedule keeps running only while it is re-attested within `reattestIntervalDays`. `reattest` is for people:
 * a service, workload or extension token gets 403 `K9O_RBAC_DENY` with reason `human_only` (a personal access token
 * acts as its person). A schedule created from the SDK with such a token pauses when its interval ends, until a
 * person re-attests it.
 */
final class Schedules
{
    public function __construct(private readonly HttpClientConfig $config) {}

    /**
     * POST .../analytics/<dataset>/schedules. A second schedule for the same dataset and collection answers
     * 409 `K9O_PENDING_CHANGE_ALREADY_EXISTS`.
     *
     * @param int $intervalSeconds at least 60
     * @param int|null $reattestIntervalDays 7, 30, 90 or 365
     */
    public function create(string $datasetSlug, string $fromCollection, int $intervalSeconds, ?int $reattestIntervalDays = null): Envelope
    {
        $seg = DatasetChecks::segment($datasetSlug, 'datasetSlug');
        if ($fromCollection === '' || strlen($fromCollection) > 128) {
            throw DatasetChecks::invalid('fromCollection must be 1 to 128 characters', ['field' => 'fromCollection']);
        }
        if ($intervalSeconds < 60) {
            throw DatasetChecks::invalid('intervalSeconds must be 60 or more', ['field' => 'intervalSeconds']);
        }
        DatasetChecks::reattestDays($reattestIntervalDays);
        $body = ['from_collection' => $fromCollection, 'interval_seconds' => $intervalSeconds];
        if ($reattestIntervalDays !== null) {
            $body['reattest_interval_days'] = $reattestIntervalDays;
        }
        return HttpTransport::request($this->config, 'POST', DatasetChecks::path($this->config, 'analytics', 'analytics/' . $seg . '/schedules'), $body);
    }

    /** GET .../analytics/<dataset>/schedules: with `last_run_at`, `last_run_status`, `next_run_at`, `attested_at`, `expires_at` and `attestation_status`. */
    public function list(string $datasetSlug): Envelope
    {
        $seg = DatasetChecks::segment($datasetSlug, 'datasetSlug');
        return HttpTransport::request($this->config, 'GET', DatasetChecks::path($this->config, 'analytics', 'analytics/' . $seg . '/schedules'));
    }

    /** DELETE .../analytics/<dataset>/schedules/<schedule id>. `data` is `['id' => ..., 'deleted' => true]`. */
    public function delete(string $datasetSlug, string $scheduleId): Envelope
    {
        return HttpTransport::request($this->config, 'DELETE', $this->itemPath($datasetSlug, $scheduleId, ''));
    }

    /**
     * POST .../analytics/<dataset>/schedules/<schedule id>/reattest: reset the attestation to now and optionally set a new
     * interval (7, 30, 90 or 365 days). A paused schedule resumes.
     *
     * Only a person can re-attest. A service, workload or extension token gets 403 `K9O_RBAC_DENY` with
     * `context['reason'] === 'human_only'`; the SDK does not special-case it.
     */
    public function reattest(string $datasetSlug, string $scheduleId, ?int $reattestIntervalDays = null): Envelope
    {
        DatasetChecks::reattestDays($reattestIntervalDays);
        $path = $this->itemPath($datasetSlug, $scheduleId, '/reattest');
        return HttpTransport::request($this->config, 'POST', $path, $reattestIntervalDays === null ? new \stdClass() : ['reattest_interval_days' => $reattestIntervalDays]);
    }

    private function itemPath(string $datasetSlug, string $scheduleId, string $suffix): string
    {
        $d = DatasetChecks::segment($datasetSlug, 'datasetSlug');
        $s = DatasetChecks::segment($scheduleId, 'scheduleId');
        return DatasetChecks::path($this->config, 'analytics', 'analytics/' . $d . '/schedules/' . $s . $suffix);
    }
}
