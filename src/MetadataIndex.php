<?php

declare(strict_types=1);

namespace K9o;

/** The columns declared on a collection: `$client->metadata->index`. */
final class MetadataIndex
{
    public function __construct(private readonly HttpClientConfig $config) {}

    private function path(string $collection): string
    {
        return MetadataChecks::path($this->config, 'index/' . rawurlencode(MetadataChecks::collectionName($collection)));
    }

    /** The columns declared on a collection, ordered by name. `data` is `['collection' => ..., 'columns' => [['column' => ..., 'indexed' => bool], ...]]`. */
    public function get(mixed $collection): Envelope
    {
        return HttpTransport::request($this->config, 'GET', $this->path($collection));
    }

    /**
     * Declare the columns of a collection that metadata may use. The columns must already exist on the collection. The
     * list replaces the previous declaration (an empty list clears it); at most 64 columns, no `id`, no duplicates.
     * Needs the project-admin role and the migrations permission. `data` is the declaration, as in `get`.
     *
     * @param list<array{column: string, indexed?: bool}> $columns
     */
    public function declare(mixed $collection, mixed $columns): Envelope
    {
        $path = $this->path($collection);
        if (!is_array($columns) || !array_is_list($columns)) {
            throw MetadataChecks::invalid('columns must be a list of [column, indexed] arrays');
        }
        if (count($columns) > MetadataChecks::MAX_COLUMNS) {
            throw MetadataChecks::invalid(sprintf('at most %d columns can be declared', MetadataChecks::MAX_COLUMNS), ['count' => count($columns)]);
        }
        $seen = [];
        $wire = [];
        foreach ($columns as $i => $c) {
            if (!is_array($c) || array_is_list($c)) {
                throw MetadataChecks::invalid("columns[$i] must be an array with column and optional indexed");
            }
            Options::check($c, ['column', 'indexed'], "columns[$i]");
            $name = $c['column'] ?? null;
            if (!is_string($name) || $name === 'id' || preg_match('/^[a-zA-Z_][a-zA-Z0-9_]{0,62}$/D', $name) !== 1) {
                throw MetadataChecks::invalid("columns[$i].column must be a column name other than id", ['column' => $name]);
            }
            if (array_key_exists('indexed', $c) && !is_bool($c['indexed'])) {
                throw MetadataChecks::invalid("columns[$i].indexed must be true or false");
            }
            if (isset($seen[$name])) {
                throw MetadataChecks::invalid("column \"$name\" is listed twice", ['column' => $name]);
            }
            $seen[$name] = true;
            $wire[] = array_key_exists('indexed', $c) ? ['column' => $name, 'indexed' => $c['indexed']] : ['column' => $name];
        }
        return HttpTransport::request($this->config, 'PUT', $path, ['columns' => $wire]);
    }
}
