<?php

declare(strict_types=1);

namespace K9o;

/** Nearest-neighbour search over a declared vector column: `$client->metadata->vectors`. */
final class MetadataVectors
{
    public function __construct(private readonly HttpClientConfig $config) {}

    /**
     * The rows whose declared vector column is nearest to `$embedding`, closest first. `data` is a list of rows as in
     * `metadata->filter`; rows carry no score. At most 50 rows come back whatever `$k` is, until the gateway forwards
     * a larger page size.
     *
     * @param string $surface a `collection:<name>` surface
     * @param string $column the declared vector column: `embedding` or `metadata.embedding`
     * @param list<int|float> $embedding a non-empty list of finite numbers
     * @param mixed $k how many rows to return, 1 to 1000 (the gateway defaults to 10)
     * @param string|null $metric `cosine` (default), `euclidean` or `dot`
     * @param list<array{field: string, op: string, value?: mixed}>|null $where conditions that rows must also meet; the same grammar as `metadata->filter`
     */
    public function nearest(mixed $surface, mixed $column, mixed $embedding, mixed $k = null, mixed $metric = null, mixed $where = null): Envelope
    {
        $path = MetadataChecks::path($this->config, 'vectors/nearest');
        $target = MetadataChecks::collection_surface($surface, 'surface');
        $name = MetadataChecks::prefixed($column, 'column');
        if (!is_array($embedding) || !array_is_list($embedding) || count($embedding) < 1) {
            throw MetadataChecks::invalid('embedding must be a non-empty list of numbers');
        }
        foreach ($embedding as $n) {
            if ((!is_int($n) && !is_float($n)) || (is_float($n) && !is_finite($n))) {
                throw MetadataChecks::invalid('embedding must contain only finite numbers');
            }
        }
        MetadataChecks::limit($k, 'k');
        if ($metric !== null && !in_array($metric, MetadataChecks::METRICS, true)) {
            throw MetadataChecks::invalid('metric must be one of: ' . implode(', ', MetadataChecks::METRICS), ['metric' => $metric]);
        }
        $wire = MetadataChecks::where($where, false);
        $body = ['surface' => $target, 'column' => $name, 'embedding' => $embedding];
        if ($k !== null) {
            $body['k'] = $k;
        }
        if ($metric !== null) {
            $body['metric'] = $metric;
        }
        if ($wire !== null) {
            $body['where'] = $wire;
        }
        return HttpTransport::request($this->config, 'POST', $path, $body);
    }
}
