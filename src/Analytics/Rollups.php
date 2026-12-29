<?php

declare(strict_types=1);

namespace K9o\Analytics;

use K9o\Options;

use K9o\DatasetChecks;
use K9o\Envelope;
use K9o\HttpClientConfig;
use K9o\HttpTransport;

/**
 * Rollups of one dataset — $client->analytics->rollups. A rollup folds a stream into the dataset over fixed windows.
 * Reading and following a rollup is `$client->rollups`.
 *
 * A rollup keeps running only while its configuration is re-attested within `reattestIntervalDays` (default 90).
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
     * Exactly one of `$subjectField` (per-subject data; cells below the cohort threshold are suppressed) or
     * `$nonPersonal = true` is required.
     *
     * @param string $slug 1 to 63 characters
     * @param string $source the stream to fold
     * @param list<array{name: string, agg: string, column?: string}> $measures 1 to 64; agg is count, last, sum, avg, min,
     *        max, count_distinct, p50, p95 or p99 (every agg except count takes a column)
     * @param int $windowSeconds at least 60
     * @param list<string>|null $dimensions up to 16 columns to group by
     * @param int|null $reattestIntervalDays 7, 30, 90 or 365 (the gateway defaults to 90)
     */
    public function create(
        string $datasetSlug,
        string $slug,
        string $source,
        array $measures,
        int $windowSeconds,
        ?array $dimensions = null,
        ?string $subjectField = null,
        bool $nonPersonal = false,
        ?int $reattestIntervalDays = null
    ): Envelope {
        $seg = DatasetChecks::segment($datasetSlug, 'datasetSlug');
        if ($slug === '' || strlen($slug) > 63) {
            throw DatasetChecks::invalid('slug must be 1 to 63 characters', ['field' => 'slug']);
        }
        if ($source === '' || strlen($source) > 128) {
            throw DatasetChecks::invalid('source must be 1 to 128 characters', ['field' => 'source']);
        }
        if (!array_is_list($measures) || count($measures) < 1 || count($measures) > 64) {
            throw DatasetChecks::invalid('measures must be a list of 1 to 64 measures', ['field' => 'measures']);
        }
        $wireMeasures = [];
        foreach ($measures as $i => $m) {
            if (!is_array($m) || !is_string($m['name'] ?? null) || $m['name'] === '' || !in_array($m['agg'] ?? null, self::AGGS, true)) {
                throw DatasetChecks::invalid("measures[$i] must be ['name' => ..., 'agg' => one of " . implode(', ', self::AGGS) . ']', ['field' => "measures[$i]"]);
            }
            Options::check($m, ['name', 'agg', 'column'], "measures[$i]");
            $w = ['name' => $m['name'], 'agg' => $m['agg']];
            if (isset($m['column'])) {
                $w['column'] = (string) $m['column'];
            }
            $wireMeasures[] = $w;
        }
        if ($windowSeconds < 60) {
            throw DatasetChecks::invalid('windowSeconds must be 60 or more', ['field' => 'windowSeconds']);
        }
        if ($dimensions !== null && (!array_is_list($dimensions) || count($dimensions) > 16)) {
            throw DatasetChecks::invalid('dimensions must be a list of at most 16 columns', ['field' => 'dimensions']);
        }
        if (($subjectField !== null) === $nonPersonal) {
            throw DatasetChecks::invalid('send exactly one of subjectField or nonPersonal = true', ['field' => 'subjectField']);
        }
        DatasetChecks::reattestDays($reattestIntervalDays);
        $body = ['slug' => $slug, 'source' => $source, 'measures' => $wireMeasures, 'window_seconds' => $windowSeconds];
        if ($dimensions !== null) {
            $body['dimensions'] = $dimensions;
        }
        if ($subjectField !== null) {
            $body['subject_field'] = $subjectField;
        } else {
            $body['non_personal'] = true;
        }
        if ($reattestIntervalDays !== null) {
            $body['reattest_interval_days'] = $reattestIntervalDays;
        }
        return HttpTransport::request($this->config, 'POST', DatasetChecks::path($this->config, 'analytics', 'analytics/' . $seg . '/rollups'), $body);
    }

    /** GET .../analytics/<dataset>/rollups: the dataset's rollups with `attested_at`, `expires_at` and `attestation_status` (`active`, `expiring_soon` or `expired`). */
    public function list(string $datasetSlug): Envelope
    {
        $seg = DatasetChecks::segment($datasetSlug, 'datasetSlug');
        return HttpTransport::request($this->config, 'GET', DatasetChecks::path($this->config, 'analytics', 'analytics/' . $seg . '/rollups'));
    }

    /** DELETE .../analytics/<dataset>/rollups/<rollup id>. `data` is `['id' => ..., 'deleted' => true]`. */
    public function delete(string $datasetSlug, string $rollupId): Envelope
    {
        return HttpTransport::request($this->config, 'DELETE', $this->itemPath($datasetSlug, $rollupId, ''));
    }

    /**
     * POST .../analytics/<dataset>/rollups/<rollup id>/reattest: confirm the rollup is still wanted and optionally set a
     * new interval (7, 30, 90 or 365 days). A rollup whose attestation expired resumes.
     *
     * Only a person can re-attest. A service, workload or extension token gets 403 `K9O_RBAC_DENY` with
     * `context['reason'] === 'human_only'`; the SDK does not special-case it.
     */
    public function reattest(string $datasetSlug, string $rollupId, ?int $reattestIntervalDays = null): Envelope
    {
        DatasetChecks::reattestDays($reattestIntervalDays);
        $path = $this->itemPath($datasetSlug, $rollupId, '/reattest');
        return HttpTransport::request($this->config, 'POST', $path, $reattestIntervalDays === null ? new \stdClass() : ['reattest_interval_days' => $reattestIntervalDays]);
    }

    private function itemPath(string $datasetSlug, string $rollupId, string $suffix): string
    {
        $d = DatasetChecks::segment($datasetSlug, 'datasetSlug');
        $r = DatasetChecks::segment($rollupId, 'rollupId');
        return DatasetChecks::path($this->config, 'analytics', 'analytics/' . $d . '/rollups/' . $r . $suffix);
    }
}
