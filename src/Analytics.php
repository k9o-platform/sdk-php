<?php

declare(strict_types=1);

namespace K9o;

/**
 * Datasets — $client->analytics. A dataset is a table of rows you define once and then write to, upload into, fill from
 * a collection, and query with SQL.
 *
 *   list()                                              GET    /@<slug>/analytics
 *   query($sql, $datasets)                              POST   /@<slug>/analytics/query
 *   create($slug, $displayName, $columns, ...)         POST   /@<slug>/analytics/<dataset>
 *   get($slug) / delete($slug)                          GET / DELETE /@<slug>/analytics/<dataset>
 *   materialize($slug, $fromCollection | $fromQuery)  POST   .../<dataset>/materialize
 *   read($slug, $partitionFilter, $cursor, $limit)     POST   .../<dataset>/read
 *   write($slug, $rows, $onError)                      POST   .../<dataset>/write
 *   upload($slug, $data, $format, $options)             POST   .../<dataset>/upload
 *   downloadOriginal($slug)                            GET    .../<dataset>/upload/original
 *   rollups->create / list / delete / reattest          .../<dataset>/rollups
 *   schedules->create / list / delete / reattest        .../<dataset>/schedules
 *
 * Callers must be members of the project. Project service tokens and extension tokens cannot call these routes.
 * Gateway answers arrive as KError with the gateway's code, for example 404 `K9O_DATASET_NOT_FOUND`,
 * 429 `K9O_DATASET_LIMIT_EXCEEDED` (200 datasets per project), 400 `K9O_INGEST_SCHEMA_MISMATCH`,
 * `K9O_INGEST_PARSE_FAILED`, `K9O_QUERY_INVALID`, `K9O_ANALYTICS_READ_INVALID` and 503 `K9O_ANALYTICS_UNAVAILABLE`.
 */
final class Analytics
{
    public readonly Analytics\Rollups $rollups;
    public readonly Analytics\Schedules $schedules;

    public function __construct(private readonly HttpClientConfig $config)
    {
        $this->rollups = new Analytics\Rollups($config);
        $this->schedules = new Analytics\Schedules($config);
    }

    /** GET /@<slug>/analytics: the project's active datasets, newest first. Needs `datasets:list`. */
    public function list(): Envelope
    {
        return HttpTransport::request($this->config, 'GET', DatasetChecks::path($this->config, 'analytics', 'analytics'));
    }

    /**
     * POST /@<slug>/analytics/query: one read-only SQL SELECT over datasets. Reference each as `dataset.<slug>` and name
     * every one in `$datasets`. `data` is the list of rows.
     *
     * @param list<string> $datasets the dataset slugs the query reads, 1 to 64
     */
    public function query(string $sql, array $datasets): Envelope
    {
        $path = DatasetChecks::path($this->config, 'analytics', 'analytics/query');
        if ($sql === '' || strlen($sql) > 100000) {
            throw DatasetChecks::invalid('sql must be 1 to 100000 characters', ['field' => 'sql']);
        }
        if (!array_is_list($datasets) || count($datasets) < 1 || count($datasets) > 64) {
            throw DatasetChecks::invalid('datasets must be a list of 1 to 64 dataset slugs', ['field' => 'datasets']);
        }
        foreach ($datasets as $d) {
            if (!is_string($d) || $d === '') {
                throw DatasetChecks::invalid('datasets must hold dataset slugs', ['field' => 'datasets']);
            }
        }
        return HttpTransport::request($this->config, 'POST', $path, ['sql' => $sql, 'datasets' => $datasets]);
    }

    /**
     * POST /@<slug>/analytics/<dataset>: create a dataset (HTTP 201). A slug is never reissued, even after a delete.
     *
     * @param list<array{name: string, type: string}> $columns 1 to 512; type is string, int32, int64, float64, bool, date,
     *        timestamp, json, bytes or decimal(p,s)
     * @param string $residencyClass `per-subject` or `shared`
     * @param list<string>|null $partitionBy up to 16 columns; a timestamp key needs a transform such as `ts:day`
     * @param array{kind: string, bindingId?: string}|null $storageTarget `['kind' => 'managed']` or `['kind' => 'byos', 'bindingId' => ...]`
     */
    public function create(string $datasetSlug, string $displayName, array $columns, string $residencyClass, ?array $partitionBy = null, ?array $storageTarget = null): Envelope
    {
        $seg = DatasetChecks::segment($datasetSlug, 'datasetSlug');
        if ($displayName === '' || mb_strlen($displayName) > 200) {
            throw DatasetChecks::invalid('displayName must be 1 to 200 characters', ['field' => 'displayName']);
        }
        if (!array_is_list($columns) || count($columns) < 1 || count($columns) > 512) {
            throw DatasetChecks::invalid('columns must be a list of 1 to 512 columns', ['field' => 'columns']);
        }
        foreach ($columns as $i => $c) {
            if (!is_array($c) || !is_string($c['name'] ?? null) || $c['name'] === '' || !is_string($c['type'] ?? null) || $c['type'] === '') {
                throw DatasetChecks::invalid("columns[$i] must be ['name' => ..., 'type' => ...]", ['field' => "columns[$i]"]);
            }
        }
        if (!in_array($residencyClass, ['per-subject', 'shared'], true)) {
            throw DatasetChecks::invalid('residencyClass must be per-subject or shared', ['field' => 'residencyClass']);
        }
        if ($partitionBy !== null && (!array_is_list($partitionBy) || count($partitionBy) > 16)) {
            throw DatasetChecks::invalid('partitionBy must be a list of at most 16 keys', ['field' => 'partitionBy']);
        }
        foreach ($columns as $i => $c) {
            Options::check($c, ['name', 'type'], "columns[$i]");
        }
        $body = [
            'display_name' => $displayName,
            'columns' => array_map(static fn (array $c): array => ['name' => $c['name'], 'type' => $c['type']], $columns),
            'residency_class' => $residencyClass,
        ];
        if ($partitionBy !== null) {
            $body['partition_by'] = $partitionBy;
        }
        if ($storageTarget !== null) {
            $body['storage_target'] = Options::wire($storageTarget, ['kind' => 'kind', 'bindingId' => 'binding_id'], 'storageTarget');
        }
        return HttpTransport::request($this->config, 'POST', DatasetChecks::path($this->config, 'analytics', 'analytics/' . $seg), $body);
    }

    /** GET /@<slug>/analytics/<dataset>: one active dataset. */
    public function get(string $datasetSlug): Envelope
    {
        return HttpTransport::request($this->config, 'GET', $this->datasetPath($datasetSlug, ''));
    }

    /** DELETE /@<slug>/analytics/<dataset>: retire the dataset. `data` is `['slug' => ..., 'status' => 'retired']`. */
    public function delete(string $datasetSlug): Envelope
    {
        return HttpTransport::request($this->config, 'DELETE', $this->datasetPath($datasetSlug, ''));
    }

    /**
     * POST .../<dataset>/materialize: copy rows from exactly one source, a collection or a saved Studio query that reads
     * one collection. The source is read with the caller's own row access. `data` holds `rows_read`, `ingested`,
     * `rejected` and the partitions touched.
     */
    public function materialize(string $datasetSlug, ?string $fromCollection = null, ?string $fromQuery = null): Envelope
    {
        $path = $this->datasetPath($datasetSlug, '/materialize');
        if (($fromCollection === null) === ($fromQuery === null)) {
            throw DatasetChecks::invalid('send exactly one of fromCollection or fromQuery', ['field' => 'fromCollection']);
        }
        $body = $fromCollection !== null ? ['from_collection' => $fromCollection] : ['from_query' => $fromQuery];
        return HttpTransport::request($this->config, 'POST', $path, $body);
    }

    /**
     * POST .../<dataset>/read: one page of rows, each with a stable `_k9o_row_id`. Continue with
     * `$response->meta->cursor->next`; the first page carries `meta.schema`.
     *
     * @param array<string, mixed>|null $partitionFilter constraints on declared partition keys
     */
    public function read(string $datasetSlug, ?array $partitionFilter = null, ?string $cursor = null, ?int $limit = null): Envelope
    {
        $path = $this->datasetPath($datasetSlug, '/read');
        $body = [];
        if ($partitionFilter !== null) {
            $body['partition_filter'] = $partitionFilter === [] ? new \stdClass() : $partitionFilter;
        }
        if ($cursor !== null) {
            $body['cursor'] = $cursor;
        }
        if ($limit !== null) {
            if ($limit < 1) {
                throw DatasetChecks::invalid('limit must be 1 or more', ['field' => 'limit']);
            }
            $body['limit'] = $limit;
        }
        return HttpTransport::request($this->config, 'POST', $path, $body === [] ? new \stdClass() : $body);
    }

    /**
     * POST .../<dataset>/write: append rows. Pass a list of row arrays (sent as a JSON array) or a string you already
     * encoded as newline-delimited JSON. Each row is checked against the dataset's schema. `$onError` is `skip`
     * (default: bad rows are skipped and reported) or `reject` (one bad row refuses the whole write with
     * 400 `K9O_INGEST_SCHEMA_MISMATCH`). `data` holds `ingested`, `skipped`, up to 100 `skipped_details`, the partitions
     * touched and the bytes written.
     *
     * @param list<array<string, mixed>>|string $rows
     */
    public function write(string $datasetSlug, array|string $rows, ?string $onError = null): Envelope
    {
        $path = $this->datasetPath($datasetSlug, '/write');
        if ($onError !== null && !in_array($onError, ['skip', 'reject'], true)) {
            throw DatasetChecks::invalid('onError must be skip or reject', ['field' => 'onError']);
        }
        if (is_array($rows) && !array_is_list($rows)) {
            throw DatasetChecks::invalid('rows must be a list of rows', ['field' => 'rows']);
        }
        $body = is_string($rows) ? new RawBody($rows, 'application/x-ndjson') : $rows;
        return HttpTransport::request($this->config, 'POST', $path, $body, $onError !== null ? ['on_error' => $onError] : []);
    }

    /**
     * POST .../<dataset>/upload: load a CSV or JSON file (up to 25 MiB). Bytes are sent as given (a stream resource is
     * read to its end).
     *
     * Options: `dryRun` (bool: return the detected columns and a 50-row preview, write nothing), `onError`
     * (`skip` or `reject`), for CSV `delimiter`, `encoding` and `hasHeader`, and `manifest` (an array like the
     * `create` arguments: on a slug that does not exist yet it creates the dataset and loads the file in one call;
     * the file is then sent as a multipart upload with a `fileName`, default `upload.csv` or `upload.json`).
     * The original file is kept; `downloadOriginal` returns it.
     *
     * @param string|resource $data
     * @param string $format `csv` or `json`
     * @param array{dryRun?: bool, onError?: string, delimiter?: string, encoding?: string, hasHeader?: bool, manifest?: array<string, mixed>, fileName?: string} $options
     */
    public function upload(string $datasetSlug, mixed $data, string $format, array $options = []): Envelope
    {
        $path = $this->datasetPath($datasetSlug, '/upload');
        if (!in_array($format, ['csv', 'json'], true)) {
            throw DatasetChecks::invalid('format must be csv or json', ['field' => 'format']);
        }
        if (is_resource($data)) {
            $data = (string) stream_get_contents($data);
        } elseif (!is_string($data)) {
            throw DatasetChecks::invalid('data must be a string or a stream resource', ['field' => 'data', 'reason' => 'type']);
        }
        $known = ['dryRun', 'onError', 'delimiter', 'encoding', 'hasHeader', 'manifest', 'fileName'];
        foreach (array_keys($options) as $k) {
            if (!in_array($k, $known, true)) {
                throw DatasetChecks::invalid(sprintf('unknown upload option "%s"', (string) $k), ['field' => (string) $k, 'reason' => 'unknown_option']);
            }
        }
        $query = ['format' => $format];
        if (isset($options['dryRun'])) {
            $query['dry_run'] = DatasetChecks::flag((bool) $options['dryRun']);
        }
        if (isset($options['onError'])) {
            if (!in_array($options['onError'], ['skip', 'reject'], true)) {
                throw DatasetChecks::invalid('onError must be skip or reject', ['field' => 'onError']);
            }
            $query['on_error'] = $options['onError'];
        }
        foreach (['delimiter' => 'delimiter', 'encoding' => 'encoding'] as $k => $wire) {
            if (isset($options[$k])) {
                $query[$wire] = (string) $options[$k];
            }
        }
        if (isset($options['hasHeader'])) {
            $query['has_header'] = DatasetChecks::flag((bool) $options['hasHeader']);
        }
        $mime = $format === 'csv' ? 'text/csv' : 'application/json';
        if (isset($options['manifest'])) {
            $boundary = '----k9o' . bin2hex(random_bytes(16));
            $name = str_replace(['"', "\r", "\n", '\\'], '_', (string) ($options['fileName'] ?? 'upload.' . $format));
            $body = "--$boundary\r\nContent-Disposition: form-data; name=\"file\"; filename=\"$name\"\r\nContent-Type: $mime\r\n\r\n$data\r\n"
                . "--$boundary\r\nContent-Disposition: form-data; name=\"manifest\"\r\n\r\n" . json_encode(self::manifest($options['manifest'])) . "\r\n"
                . "--$boundary--\r\n";
            $payload = new RawBody($body, 'multipart/form-data; boundary=' . $boundary);
        } else {
            $payload = new RawBody($data, $mime);
        }
        return HttpTransport::request($this->config, 'POST', $path, $payload, $query);
    }

    /**
     * GET .../<dataset>/upload/original: the original file of the dataset's stored upload, as a `RawBody`
     * (`->content` the bytes, `->contentType` `text/csv`, `application/json` or `application/octet-stream`).
     * 404 `K9O_NOT_FOUND` when none is stored.
     */
    public function downloadOriginal(string $datasetSlug): RawBody
    {
        return HttpTransport::download($this->config, $this->datasetPath($datasetSlug, '/upload/original'));
    }

    /**
     * The upload's `manifest` part, spelled as the create body is.
     *
     * @return array<string, mixed>
     */
    private static function manifest(mixed $manifest): array
    {
        if (!is_array($manifest)) {
            throw DatasetChecks::invalid('manifest must be an array', ['field' => 'manifest']);
        }
        $body = Options::wire($manifest, ['displayName' => 'display_name', 'columns' => 'columns', 'residencyClass' => 'residency_class', 'partitionBy' => 'partition_by', 'storageTarget' => 'storage_target'], 'manifest');
        if (isset($body['storage_target']) && is_array($body['storage_target'])) {
            $body['storage_target'] = Options::wire($body['storage_target'], ['kind' => 'kind', 'bindingId' => 'binding_id'], 'manifest.storageTarget');
        }
        return $body;
    }

    private function datasetPath(string $datasetSlug, string $suffix): string
    {
        $seg = DatasetChecks::segment($datasetSlug, 'datasetSlug');
        return DatasetChecks::path($this->config, 'analytics', 'analytics/' . $seg . $suffix);
    }
}
