<?php

declare(strict_types=1);

namespace K9o\Analytics;

use K9o\DatasetChecks;
use K9o\Envelope;
use K9o\HttpClientConfig;
use K9o\HttpTransport;

/**
 * Rollups of one dataset — $client->analytics->rollups. A rollup folds a stream into the dataset over fixed windows.
 * Reading and following a rollup is `$client->rollups`.
 *
 * A rollup keeps running only while its configuration is re-attested within `reattest_interval_days` (default 90).
 * `reattest` is for people: a service, workload or extension token gets 403 `K9O_RBAC_DENY` with reason `human_only`
 * (a personal access token acts as its person). A rollup created from the SDK with such a token therefore pauses when
 * its interval ends, until a person re-attests it; it is paused, not deleted.
 */
final class Rollups
{
    private const AGGS = ['count', 'last', 'sum', 'avg', 'min', 'max', 'count_distinct', 'p50', 'p95', 'p99'];

    public function __construct(private readonly HttpClientConfig $config) {}

    /**
     * POST .../analytics/<dataset>/rollups: create a continuous rollup. Returns the rollup and its read and subscribe endpoints.
     * Exactly one of `$subject_field` (per-subject data; cells below the cohort threshold are suppressed) or
     * `$non_personal = true` is required.
     *
     * @param string $slug 1 to 63 characters
     * @param string $source the stream to fold
     * @param list<array{name: string, agg: string, column?: string}> $measures 1 to 64; agg is count, last, sum, avg, min,
     *        max, count_distinct, p50, p95 or p99 (every agg except count takes a column)
     * @param int $window_seconds at least 60
     * @param list<string>|null $dimensions up to 16 columns to group by
     * @param int|null $reattest_interval_days 7, 30, 90 or 365 (the gateway defaults to 90)
     */
    public function create(
        string $dataset_slug,
        string $slug,
        string $source,
        array $measures,
        int $window_seconds,
        ?array $dimensions = null,
        ?string $subject_field = null,
        bool $non_personal = false,
        ?int $reattest_interval_days = null
    ): Envelope {
        $seg = DatasetChecks::segment($dataset_slug, 'dataset_slug');
        if ($slug === '' || strlen($slug) > 63) {
            throw DatasetChecks::invalid('slug must be 1 to 63 characters', ['field' => 'slug']);
        }
        if ($source === '' || strlen($source) > 128) {
            throw DatasetChecks::invalid('source must be 1 to 128 characters', ['field' => 'source']);
        }
        if (!array_is_list($measures) || count($measures) < 1 || count($measures) > 64) {
            throw DatasetChecks::invalid('measures must be a list of 1 to 64 measures', ['field' => 'measures']);
        }
        $wire_measures = [];
        foreach ($measures as $i => $m) {
            if (!is_array($m) || !is_string($m['name'] ?? null) || $m['name'] === '' || !in_array($m['agg'] ?? null, self::AGGS, true)) {
                throw DatasetChecks::invalid("measures[$i] must be ['name' => ..., 'agg' => one of " . implode(', ', self::AGGS) . ']', ['field' => "measures[$i]"]);
            }
            $w = ['name' => $m['name'], 'agg' => $m['agg']];
            if (isset($m['column'])) {
                $w['column'] = (string) $m['column'];
            }
            $wire_measures[] = $w;
        }
        if ($window_seconds < 60) {
            throw DatasetChecks::invalid('window_seconds must be 60 or more', ['field' => 'window_seconds']);
        }
        if ($dimensions !== null && (!array_is_list($dimensions) || count($dimensions) > 16)) {
            throw DatasetChecks::invalid('dimensions must be a list of at most 16 columns', ['field' => 'dimensions']);
        }
        if (($subject_field !== null) === $non_personal) {
            throw DatasetChecks::invalid('send exactly one of subject_field or non_personal = true', ['field' => 'subject_field']);
        }
        DatasetChecks::reattest_days($reattest_interval_days);
        $body = ['slug' => $slug, 'source' => $source, 'measures' => $wire_measures, 'windowSeconds' => $window_seconds];
        if ($dimensions !== null) {
            $body['dimensions'] = $dimensions;
        }
        if ($subject_field !== null) {
            $body['subjectField'] = $subject_field;
        } else {
            $body['nonPersonal'] = true;
        }
        if ($reattest_interval_days !== null) {
            $body['reattestIntervalDays'] = $reattest_interval_days;
        }
        return HttpTransport::request($this->config, 'POST', DatasetChecks::path($this->config, 'analytics', 'analytics/' . $seg . '/rollups'), $body);
    }

    /** GET .../analytics/<dataset>/rollups: the dataset's rollups with `attestedAt`, `expiresAt` and `attestationStatus` (`active`, `expiring_soon` or `expired`). */
    public function list(string $dataset_slug): Envelope
    {
        $seg = DatasetChecks::segment($dataset_slug, 'dataset_slug');
        return HttpTransport::request($this->config, 'GET', DatasetChecks::path($this->config, 'analytics', 'analytics/' . $seg . '/rollups'));
    }

    /** DELETE .../analytics/<dataset>/rollups/<rollup id>. `data` is `['id' => ..., 'deleted' => true]`. */
    public function delete(string $dataset_slug, string $rollup_id): Envelope
    {
        return HttpTransport::request($this->config, 'DELETE', $this->item_path($dataset_slug, $rollup_id, ''));
    }

    /**
     * POST .../analytics/<dataset>/rollups/<rollup id>/reattest: confirm the rollup is still wanted and optionally set a
     * new interval (7, 30, 90 or 365 days). A rollup whose attestation expired resumes.
     *
     * Only a person can re-attest. A service, workload or extension token gets 403 `K9O_RBAC_DENY` with
     * `context['reason'] === 'human_only'`; the SDK does not special-case it.
     */
    public function reattest(string $dataset_slug, string $rollup_id, ?int $reattest_interval_days = null): Envelope
    {
        DatasetChecks::reattest_days($reattest_interval_days);
        $path = $this->item_path($dataset_slug, $rollup_id, '/reattest');
        return HttpTransport::request($this->config, 'POST', $path, $reattest_interval_days === null ? new \stdClass() : ['reattestIntervalDays' => $reattest_interval_days]);
    }

    private function item_path(string $dataset_slug, string $rollup_id, string $suffix): string
    {
        $d = DatasetChecks::segment($dataset_slug, 'dataset_slug');
        $r = DatasetChecks::segment($rollup_id, 'rollup_id');
        return DatasetChecks::path($this->config, 'analytics', 'analytics/' . $d . '/rollups/' . $r . $suffix);
    }
}
