<?php

declare(strict_types=1);

namespace K9o;

/**
 * Vector collections — $client->vectors. A vector collection stores embeddings you computed yourself, next to the text
 * and metadata they came from, and answers nearest-neighbour searches over them.
 *
 *   nearest($collection, $queryVector, $options)  POST /@<slug>/vectors/<collection>/search
 *   upsert($collection, $rows)                     POST /@<slug>/vectors/<collection>/upsert
 *
 * Both send the vector in the request body, so they take real embeddings of any common size (up to 16000 numbers).
 * The collection name must start with `_`. The first upsert creates the collection and fixes its dimension; every later
 * vector must have the same length. Searching a collection that was never upserted answers 404 `K9O_COLLECTION_NOT_FOUND`.
 *
 * A bad argument throws KError K9O_INVALID_FIELD_VALUE before any request is sent.
 */
final class Vectors
{
    private const METRICS = ['cosine', 'euclidean', 'dot'];
    private const MAX_VECTOR = 16000;
    private const MAX_ROWS = 1000;
    private const OPTION_KEYS = ['topK', 'minScore', 'metric', 'filters'];
    private const ROW_KEYS = ['id', 'vector', '_source', 'text', 'metadata', 'subjectIds'];

    public function __construct(private readonly HttpClientConfig $config) {}

    private function path(mixed $collection, string $tail): string
    {
        if (!is_string($collection) || !str_starts_with($collection, '_')) {
            throw ApprovalChecks::invalid('a vector collection name must start with _', ['collection' => $collection]);
        }
        return UrlGrammar::projectPath(
            ApprovalChecks::projectSlug($this->config, 'vectors'),
            'vectors/' . rawurlencode($collection) . '/' . $tail,
        );
    }

    private static function checkVector(mixed $vector, string $name): void
    {
        if (!is_array($vector) || !array_is_list($vector) || count($vector) < 1 || count($vector) > self::MAX_VECTOR) {
            throw ApprovalChecks::invalid(sprintf('%s must be a list of 1 to %d numbers', $name, self::MAX_VECTOR));
        }
        foreach ($vector as $n) {
            if ((!is_int($n) && !is_float($n)) || (is_float($n) && !is_finite($n))) {
                throw ApprovalChecks::invalid("$name must contain only finite numbers");
            }
        }
    }

    /**
     * The rows nearest to `$queryVector`, closest first. Answers 404 `K9O_COLLECTION_NOT_FOUND` when the collection has
     * never been upserted and 400 `K9O_INVALID_VECTOR_DIMENSION` when the query's length differs from the stored one.
     * `data` is `['results' => [...], 'collection' => '...']`; each result has `id`, `score`, `_source`, `content_hash`,
     * `text`, `metadata`, `model` and `chunk` (`content_hash`, `text`, `model` and `chunk` are null when not set).
     *
     * @param list<int|float> $queryVector 1 to 16000 numbers, the same length as the stored vectors
     * @param array{topK?: int, minScore?: int|float, metric?: string, filters?: array<string, string|int|float|bool>} $options
     *        `topK` is 1 to 1000 (the gateway defaults to 10). `minScore` keeps only results whose score is at least
     *        that. `metric` is `cosine` (default), `euclidean` or `dot`. `filters` are equality checks on `id`,
     *        `content_hash`, `source.<key>` and `metadata.<key>`; every one must match.
     */
    public function nearest(mixed $collection, mixed $queryVector, array $options = []): Envelope
    {
        $path = $this->path($collection, 'search');
        self::checkVector($queryVector, 'queryVector');
        foreach (array_keys($options) as $k) {
            if (!in_array($k, self::OPTION_KEYS, true)) {
                throw ApprovalChecks::invalid(sprintf('unknown option "%s"; allowed: %s', (string) $k, implode(', ', self::OPTION_KEYS)), ['option' => (string) $k]);
            }
        }
        $body = ['query_vector' => $queryVector];
        if (array_key_exists('topK', $options)) {
            $k = $options['topK'];
            if (!is_int($k) || $k < 1 || $k > 1000) {
                throw ApprovalChecks::invalid('topK must be a whole number from 1 to 1000', ['topK' => $k]);
            }
            $body['top_k'] = $k;
        }
        if (array_key_exists('minScore', $options)) {
            $s = $options['minScore'];
            if ((!is_int($s) && !is_float($s)) || (is_float($s) && !is_finite($s))) {
                throw ApprovalChecks::invalid('minScore must be a number', ['minScore' => $s]);
            }
            $body['min_score'] = $s;
        }
        if (array_key_exists('metric', $options)) {
            if (!in_array($options['metric'], self::METRICS, true)) {
                throw ApprovalChecks::invalid('metric must be one of: ' . implode(', ', self::METRICS), ['metric' => $options['metric']]);
            }
            $body['metric'] = $options['metric'];
        }
        if (array_key_exists('filters', $options)) {
            $f = $options['filters'];
            if (!is_array($f) || ($f !== [] && array_is_list($f))) {
                throw ApprovalChecks::invalid('filters must be an array of path to value');
            }
            foreach ($f as $v) {
                if (!is_string($v) && !is_int($v) && !is_float($v) && !is_bool($v)) {
                    throw ApprovalChecks::invalid('filter values must be strings, numbers or booleans');
                }
            }
            $body['filters'] = $f === [] ? new \stdClass() : $f;
        }
        return HttpTransport::request($this->config, 'POST', $path, $body);
    }

    /**
     * Insert or overwrite 1 to 1000 rows in one request. The first upsert creates the collection. `data` is
     * `['upserted' => n, 'collection' => '...']`. Keep each request under the 2 MiB body limit.
     *
     * Row keys: `vector` (1 to 16000 numbers; every row in one request has the same length) and `_source`
     * (`['handle' => string, 'chunkIndex' => int]`) are required. Optional: `id` (1 to 256 characters; default
     * generated; an existing id is overwritten), `text` (at most 100000
     * characters; stored sealed when the row has a subject), `metadata` (default empty; stored in plain text, so keep only
     * values you filter on), and `subjectIds` (the one end user the row belongs to, `['eu_...']`: required on a
     * per-subject collection, the default for a new collection, and refused on a collection declared shared).
     *
     * @param list<array<string, mixed>> $rows
     */
    public function upsert(mixed $collection, mixed $rows): Envelope
    {
        $path = $this->path($collection, 'upsert');
        if (!is_array($rows) || !array_is_list($rows) || count($rows) < 1 || count($rows) > self::MAX_ROWS) {
            throw ApprovalChecks::invalid(sprintf('rows must be a list of 1 to %d rows', self::MAX_ROWS));
        }
        $wire = [];
        foreach ($rows as $i => $row) {
            $wire[] = self::wireRow($row, $i);
        }
        return HttpTransport::request($this->config, 'POST', $path, ['rows' => $wire]);
    }

    /** @return array<string, mixed> */
    private static function wireRow(mixed $row, int $i): array
    {
        if (!is_array($row) || ($row !== [] && array_is_list($row))) {
            throw ApprovalChecks::invalid("rows[$i] must be an array with string keys");
        }
        foreach (array_keys($row) as $k) {
            if (!in_array($k, self::ROW_KEYS, true)) {
                throw ApprovalChecks::invalid(sprintf('rows[%d]: unknown field "%s"; allowed: %s', $i, (string) $k, implode(', ', self::ROW_KEYS)), ['field' => (string) $k]);
            }
        }
        self::checkVector($row['vector'] ?? null, "rows[$i].vector");
        $out = [];
        if (array_key_exists('id', $row)) $out['id'] = $row['id'];
        $out['vector'] = $row['vector'];
        $src = $row['_source'] ?? null;
        if (!is_array($src) || array_is_list($src)) {
            throw ApprovalChecks::invalid("rows[$i]._source is required: ['handle' => ..., 'chunkIndex' => ...]");
        }
        if (array_key_exists('chunk_index', $src)) {
            throw ApprovalChecks::invalid("rows[$i]._source.chunk_index is not accepted: use chunkIndex", ['field' => 'chunk_index']);
        }
        if (array_key_exists('chunkIndex', $src)) {
            $src['chunk_index'] = $src['chunkIndex'];
            unset($src['chunkIndex']);
        }
        $out['_source'] = $src;
        if (array_key_exists('text', $row)) $out['text'] = $row['text'];
        if (array_key_exists('metadata', $row)) {
            $m = $row['metadata'];
            if (!is_array($m) || ($m !== [] && array_is_list($m))) {
                throw ApprovalChecks::invalid("rows[$i].metadata must be an array with string keys");
            }
            $out['metadata'] = $m === [] ? new \stdClass() : $m;
        }
        if (array_key_exists('subjectIds', $row)) {
            if (!is_array($row['subjectIds']) || !array_is_list($row['subjectIds'])) {
                throw ApprovalChecks::invalid("rows[$i].subjectIds must be a list");
            }
            $out['subject_ids'] = $row['subjectIds'];
        }
        return $out;
    }
}
