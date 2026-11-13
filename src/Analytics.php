<?php

declare(strict_types=1);

namespace K9o;

/**
 * Datasets — $client->analytics. A dataset is a table of rows you define once and then write to, upload into, fill from
 * a collection, and query with SQL.
 *
 *   list()                                              GET    /@<slug>/analytics
 *   query($sql, $datasets)                              POST   /@<slug>/analytics/query
 *   create($slug, $display_name, $columns, ...)         POST   /@<slug>/analytics/<dataset>
 *   get($slug) / delete($slug)                          GET / DELETE /@<slug>/analytics/<dataset>
 *   materialize($slug, $from_collection | $from_query)  POST   .../<dataset>/materialize
 *   read($slug, $partition_filter, $cursor, $limit)     POST   .../<dataset>/read
 *   write($slug, $rows, $on_error)                      POST   .../<dataset>/write
 *   upload($slug, $data, $format, $options)             POST   .../<dataset>/upload
 *   download_original($slug)                            GET    .../<dataset>/upload/original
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
     * @param string $residency_class `per-subject` or `shared`
     * @param list<string>|null $partition_by up to 16 columns; a timestamp key needs a transform such as `ts:day`
     * @param array{kind: string, bindingId?: string}|null $storage_target `['kind' => 'managed']` or `['kind' => 'byos', 'bindingId' => ...]`
     */
    public function create(string $dataset_slug, string $display_name, array $columns, string $residency_class, ?array $partition_by = null, ?array $storage_target = null): Envelope
    {
        $seg = DatasetChecks::segment($dataset_slug, 'dataset_slug');
        if ($display_name === '' || mb_strlen($display_name) > 200) {
            throw DatasetChecks::invalid('display_name must be 1 to 200 characters', ['field' => 'display_name']);
        }
        if (!array_is_list($columns) || count($columns) < 1 || count($columns) > 512) {
            throw DatasetChecks::invalid('columns must be a list of 1 to 512 columns', ['field' => 'columns']);
        }
        foreach ($columns as $i => $c) {
            if (!is_array($c) || !is_string($c['name'] ?? null) || $c['name'] === '' || !is_string($c['type'] ?? null) || $c['type'] === '') {
                throw DatasetChecks::invalid("columns[$i] must be ['name' => ..., 'type' => ...]", ['field' => "columns[$i]"]);
            }
        }
        if (!in_array($residency_class, ['per-subject', 'shared'], true)) {
            throw DatasetChecks::invalid('residency_class must be per-subject or shared', ['field' => 'residency_class']);
        }
        if ($partition_by !== null && (!array_is_list($partition_by) || count($partition_by) > 16)) {
            throw DatasetChecks::invalid('partition_by must be a list of at most 16 keys', ['field' => 'partition_by']);
        }
        $body = [
            'displayName' => $display_name,
            'columns' => array_map(static fn (array $c): array => ['name' => $c['name'], 'type' => $c['type']], $columns),
            'residencyClass' => $residency_class,
        ];
        if ($partition_by !== null) {
            $body['partitionBy'] = $partition_by;
        }
        if ($storage_target !== null) {
            $body['storageTarget'] = $storage_target;
        }
        return HttpTransport::request($this->config, 'POST', DatasetChecks::path($this->config, 'analytics', 'analytics/' . $seg), $body);
    }

    /** GET /@<slug>/analytics/<dataset>: one active dataset. */
    public function get(string $dataset_slug): Envelope
    {
        return HttpTransport::request($this->config, 'GET', $this->dataset_path($dataset_slug, ''));
    }

    /** DELETE /@<slug>/analytics/<dataset>: retire the dataset. `data` is `['slug' => ..., 'status' => 'retired']`. */
    public function delete(string $dataset_slug): Envelope
    {
        return HttpTransport::request($this->config, 'DELETE', $this->dataset_path($dataset_slug, ''));
    }

    /**
     * POST .../<dataset>/materialize: copy rows from exactly one source, a collection or a saved Studio query that reads
     * one collection. The source is read with the caller's own row access. `data` holds `rowsRead`, `ingested`,
     * `rejected` and the partitions touched.
     */
    public function materialize(string $dataset_slug, ?string $from_collection = null, ?string $from_query = null): Envelope
    {
        $path = $this->dataset_path($dataset_slug, '/materialize');
        if (($from_collection === null) === ($from_query === null)) {
            throw DatasetChecks::invalid('send exactly one of from_collection or from_query', ['field' => 'from_collection']);
        }
        $body = $from_collection !== null ? ['fromCollection' => $from_collection] : ['fromQuery' => $from_query];
        return HttpTransport::request($this->config, 'POST', $path, $body);
    }

    /**
     * POST .../<dataset>/read: one page of rows, each with a stable `_k9o_row_id`. Continue with
     * `$response->meta->cursor->next`; the first page carries `meta.schema`.
     *
     * @param array<string, mixed>|null $partition_filter constraints on declared partition keys
     */
    public function read(string $dataset_slug, ?array $partition_filter = null, ?string $cursor = null, ?int $limit = null): Envelope
    {
        $path = $this->dataset_path($dataset_slug, '/read');
        $body = [];
        if ($partition_filter !== null) {
            $body['partitionFilter'] = $partition_filter === [] ? new \stdClass() : $partition_filter;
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
     * encoded as newline-delimited JSON. Each row is checked against the dataset's schema. `$on_error` is `skip`
     * (default: bad rows are skipped and reported) or `reject` (one bad row refuses the whole write with
     * 400 `K9O_INGEST_SCHEMA_MISMATCH`). `data` holds `ingested`, `skipped`, up to 100 `skippedDetails`, the partitions
     * touched and the bytes written.
     *
     * @param list<array<string, mixed>>|string $rows
     */
    public function write(string $dataset_slug, array|string $rows, ?string $on_error = null): Envelope
    {
        $path = $this->dataset_path($dataset_slug, '/write');
        if ($on_error !== null && !in_array($on_error, ['skip', 'reject'], true)) {
            throw DatasetChecks::invalid('on_error must be skip or reject', ['field' => 'on_error']);
        }
        if (is_array($rows) && !array_is_list($rows)) {
            throw DatasetChecks::invalid('rows must be a list of rows', ['field' => 'rows']);
        }
        $body = is_string($rows) ? new RawBody($rows, 'application/x-ndjson') : $rows;
        return HttpTransport::request($this->config, 'POST', $path, $body, $on_error !== null ? ['onError' => $on_error] : []);
    }

    /**
     * POST .../<dataset>/upload: load a CSV or JSON file (up to 25 MiB). Bytes are sent as given (a stream resource is
     * read to its end).
     *
     * Options: `dry_run` (bool: return the detected columns and a 50-row preview, write nothing), `on_error`
     * (`skip` or `reject`), for CSV `delimiter`, `encoding` and `has_header`, and `manifest` (an array like the
     * `create` arguments: on a slug that does not exist yet it creates the dataset and loads the file in one call;
     * the file is then sent as a multipart upload with a `file_name`, default `upload.csv` or `upload.json`).
     * The original file is kept; `download_original` returns it.
     *
     * @param string|resource $data
     * @param string $format `csv` or `json`
     * @param array{dry_run?: bool, on_error?: string, delimiter?: string, encoding?: string, has_header?: bool, manifest?: array<string, mixed>, file_name?: string} $options
     */
    public function upload(string $dataset_slug, mixed $data, string $format, array $options = []): Envelope
    {
        $path = $this->dataset_path($dataset_slug, '/upload');
        if (!in_array($format, ['csv', 'json'], true)) {
            throw DatasetChecks::invalid('format must be csv or json', ['field' => 'format']);
        }
        if (is_resource($data)) {
            $data = (string) stream_get_contents($data);
        } elseif (!is_string($data)) {
            throw DatasetChecks::invalid('data must be a string or a stream resource', ['field' => 'data', 'reason' => 'type']);
        }
        $known = ['dry_run', 'on_error', 'delimiter', 'encoding', 'has_header', 'manifest', 'file_name'];
        foreach (array_keys($options) as $k) {
            if (!in_array($k, $known, true)) {
                throw DatasetChecks::invalid(sprintf('unknown upload option "%s"', (string) $k), ['field' => (string) $k, 'reason' => 'unknown_option']);
            }
        }
        $query = ['format' => $format];
        if (isset($options['dry_run'])) {
            $query['dryRun'] = DatasetChecks::flag((bool) $options['dry_run']);
        }
        if (isset($options['on_error'])) {
            if (!in_array($options['on_error'], ['skip', 'reject'], true)) {
                throw DatasetChecks::invalid('on_error must be skip or reject', ['field' => 'on_error']);
            }
            $query['onError'] = $options['on_error'];
        }
        foreach (['delimiter' => 'delimiter', 'encoding' => 'encoding'] as $k => $wire) {
            if (isset($options[$k])) {
                $query[$wire] = (string) $options[$k];
            }
        }
        if (isset($options['has_header'])) {
            $query['hasHeader'] = DatasetChecks::flag((bool) $options['has_header']);
        }
        $mime = $format === 'csv' ? 'text/csv' : 'application/json';
        if (isset($options['manifest'])) {
            $boundary = '----k9o' . bin2hex(random_bytes(16));
            $name = str_replace(['"', "\r", "\n", '\\'], '_', (string) ($options['file_name'] ?? 'upload.' . $format));
            $body = "--$boundary\r\nContent-Disposition: form-data; name=\"file\"; filename=\"$name\"\r\nContent-Type: $mime\r\n\r\n$data\r\n"
                . "--$boundary\r\nContent-Disposition: form-data; name=\"manifest\"\r\n\r\n" . json_encode($options['manifest']) . "\r\n"
                . "--$boundary--\r\n";
            $payload = new RawBody($body, 'multipart/form-data; boundary=' . $boundary);
        } else {
            $payload = new RawBody($data, $mime);
        }
        return HttpTransport::request($this->config, 'POST', $path, $payload, $query);
    }

    /**
     * GET .../<dataset>/upload/original: the original file of the dataset's stored upload, as a `RawBody`
     * (`->content` the bytes, `->content_type` `text/csv`, `application/json` or `application/octet-stream`).
     * 404 `K9O_NOT_FOUND` when none is stored.
     */
    public function download_original(string $dataset_slug): RawBody
    {
        return HttpTransport::download($this->config, $this->dataset_path($dataset_slug, '/upload/original'));
    }

    private function dataset_path(string $dataset_slug, string $suffix): string
    {
        $seg = DatasetChecks::segment($dataset_slug, 'dataset_slug');
        return DatasetChecks::path($this->config, 'analytics', 'analytics/' . $seg . $suffix);
    }
}
