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
 * A schedule keeps running only while it is re-attested within `reattest_interval_days`. `reattest` is for people:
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
     * @param int $interval_seconds at least 60
     * @param int|null $reattest_interval_days 7, 30, 90 or 365
     */
    public function create(string $dataset_slug, string $from_collection, int $interval_seconds, ?int $reattest_interval_days = null): Envelope
    {
        $seg = DatasetChecks::segment($dataset_slug, 'dataset_slug');
        if ($from_collection === '' || strlen($from_collection) > 128) {
            throw DatasetChecks::invalid('from_collection must be 1 to 128 characters', ['field' => 'from_collection']);
        }
        if ($interval_seconds < 60) {
            throw DatasetChecks::invalid('interval_seconds must be 60 or more', ['field' => 'interval_seconds']);
        }
        DatasetChecks::reattest_days($reattest_interval_days);
        $body = ['fromCollection' => $from_collection, 'intervalSeconds' => $interval_seconds];
        if ($reattest_interval_days !== null) {
            $body['reattestIntervalDays'] = $reattest_interval_days;
        }
        return HttpTransport::request($this->config, 'POST', DatasetChecks::path($this->config, 'analytics', 'analytics/' . $seg . '/schedules'), $body);
    }

    /** GET .../analytics/<dataset>/schedules: with `lastRunAt`, `lastRunStatus`, `nextRunAt`, `attestedAt`, `expiresAt` and `attestationStatus`. */
    public function list(string $dataset_slug): Envelope
    {
        $seg = DatasetChecks::segment($dataset_slug, 'dataset_slug');
        return HttpTransport::request($this->config, 'GET', DatasetChecks::path($this->config, 'analytics', 'analytics/' . $seg . '/schedules'));
    }

    /** DELETE .../analytics/<dataset>/schedules/<schedule id>. `data` is `['id' => ..., 'deleted' => true]`. */
    public function delete(string $dataset_slug, string $schedule_id): Envelope
    {
        return HttpTransport::request($this->config, 'DELETE', $this->item_path($dataset_slug, $schedule_id, ''));
    }

    /**
     * POST .../analytics/<dataset>/schedules/<schedule id>/reattest: reset the attestation to now and optionally set a new
     * interval (7, 30, 90 or 365 days). A paused schedule resumes.
     *
     * Only a person can re-attest. A service, workload or extension token gets 403 `K9O_RBAC_DENY` with
     * `context['reason'] === 'human_only'`; the SDK does not special-case it.
     */
    public function reattest(string $dataset_slug, string $schedule_id, ?int $reattest_interval_days = null): Envelope
    {
        DatasetChecks::reattest_days($reattest_interval_days);
        $path = $this->item_path($dataset_slug, $schedule_id, '/reattest');
        return HttpTransport::request($this->config, 'POST', $path, $reattest_interval_days === null ? new \stdClass() : ['reattestIntervalDays' => $reattest_interval_days]);
    }

    private function item_path(string $dataset_slug, string $schedule_id, string $suffix): string
    {
        $d = DatasetChecks::segment($dataset_slug, 'dataset_slug');
        $s = DatasetChecks::segment($schedule_id, 'schedule_id');
        return DatasetChecks::path($this->config, 'analytics', 'analytics/' . $d . '/schedules/' . $s . $suffix);
    }
}
