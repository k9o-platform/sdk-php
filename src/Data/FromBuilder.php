<?php

declare(strict_types=1);

namespace K9o\Data;

use K9o\DatasetChecks;
use K9o\Envelope;
use K9o\HttpClientConfig;
use K9o\HttpTransport;
use K9o\KError;
use K9o\UrlGrammar;

/**
 * Data-plane DSL entry point.
 *
 * <code>
 * $response = $k9o->from('posts')->select()->eq('status', 'published')->limit(10)->execute();
 * foreach ($response->data as $row) { echo json_encode($row), PHP_EOL; }
 * </code>
 */
final class FromBuilder
{
    public function __construct(
        private readonly HttpClientConfig $config,
        private readonly string $collection
    ) {}

    public function select(): SelectBuilder
    {
        return new SelectBuilder($this->config, $this->collection);
    }

    public function insert(array $record): Envelope
    {
        return HttpTransport::request(
            $this->config, 'POST', self::collectionPath($this->config, $this->collection), $record
        );
    }

    /**
     * Ask for the next single-record write to wait for approval (`?require_approval=true`). Only `insert`, `update` and
     * `delete` are offered; the answer is the queued change (HTTP 202) or, when an `auto_approve` policy covers the
     * write, the normal envelope of the write. Tell them apart with `QueuedChange::isQueuedWrite($result)`.
     */
    public function requireApproval(): ApprovalFromBuilder
    {
        return new ApprovalFromBuilder($this->config, $this->collection);
    }

    public function update(array $patch): UpdateBuilder
    {
        return new UpdateBuilder($this->config, $this->collection, $patch);
    }

    public function delete(): DeleteBuilder
    {
        return new DeleteBuilder($this->config, $this->collection);
    }

    public static function collectionPath(HttpClientConfig $config, string $collection): string
    {
        if ($config->projectSlug === null || $config->projectSlug === '') {
            throw new KError(
                'K9O_MISSING_PROJECT_CONTEXT',
                'data-plane operations require projectSlug to be bound on the client',
                ['collection' => $collection],
                'Pass "projectSlug" in K9oClient::create opts.'
            );
        }
        if (!preg_match('/^[a-z][a-z0-9_-]{0,62}$/D', $collection)) {
            throw new KError(
                'K9O_INVALID_FIELD_VALUE',
                sprintf('collection name "%s" does not match required format', $collection),
                ['collection' => $collection]
            );
        }
        return UrlGrammar::projectPath($config->projectSlug, 'data/' . $collection);
    }
}

/** `from($collection)->requireApproval()`: insert, update and delete sent with `?require_approval=true`. */
final class ApprovalFromBuilder
{
    public function __construct(
        private readonly HttpClientConfig $config,
        private readonly string $collection
    ) {}

    /** Insert one record; the answer is a queued change or the inserted row (see `QueuedChange::isQueuedWrite`). */
    public function insert(array $record): Envelope
    {
        return HttpTransport::request(
            $this->config, 'POST', FromBuilder::collectionPath($this->config, $this->collection), $record,
            BaseBuilder::APPROVAL_QUERY
        );
    }

    public function update(array $patch): UpdateBuilder
    {
        return (new UpdateBuilder($this->config, $this->collection, $patch))->requireApproval();
    }

    public function delete(): DeleteBuilder
    {
        return (new DeleteBuilder($this->config, $this->collection))->requireApproval();
    }
}

/**
 * Shared filter/pagination state.
 */
abstract class BaseBuilder
{
    /** @var list<array{0: string, 1: string, 2: string}> */
    protected array $filters = [];
    protected ?int $limitVal = null;
    protected ?string $cursorVal = null;
    protected ?string $countMode = null;

    /** The query that asks for a single-record write to wait for approval. */
    public const APPROVAL_QUERY = ['require_approval' => 'true'];

    /** Request parameter names: a column of one of these names cannot be filtered on. */
    private const RESERVED_COLUMNS = [
        'limit', 'cursor', 'count', 'select', 'order', 'single', 'range', 'or', 'aggregate', 'embed', 'text_search',
        'text_search_language', 'text_search_type', 'vector_search', 'vector_metric', 'vector_limit', 'reveal',
        'reveal_purpose', 'deleted',
    ];

    /** A filter value as the gateway reads it: booleans are `true` / `false` (PHP would cast them to `1` and an empty string). */
    private static function wire(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        return (string) $value;
    }

    public function eq(string $column, mixed $value): static { $this->filters[] = [$column, 'eq', self::wire($value)]; return $this; }
    public function neq(string $column, mixed $value): static { $this->filters[] = [$column, 'neq', self::wire($value)]; return $this; }
    public function gt(string $column, mixed $value): static { $this->filters[] = [$column, 'gt', self::wire($value)]; return $this; }
    public function gte(string $column, mixed $value): static { $this->filters[] = [$column, 'gte', self::wire($value)]; return $this; }
    public function lt(string $column, mixed $value): static { $this->filters[] = [$column, 'lt', self::wire($value)]; return $this; }
    public function lte(string $column, mixed $value): static { $this->filters[] = [$column, 'lte', self::wire($value)]; return $this; }
    public function like(string $column, string $pattern): static { $this->filters[] = [$column, 'like', $pattern]; return $this; }
    public function ilike(string $column, string $pattern): static { $this->filters[] = [$column, 'ilike', $pattern]; return $this; }
    public function is(string $column, string $value): static { $this->filters[] = [$column, 'is', $value]; return $this; }

    public function in(string $column, array $values): static
    {
        $this->filters[] = [$column, 'in', '(' . implode(',', array_map(fn($v) => self::wire($v), $values)) . ')'];
        return $this;
    }
    public function notIn(string $column, array $values): static
    {
        $this->filters[] = [$column, 'not_in', '(' . implode(',', array_map(fn($v) => self::wire($v), $values)) . ')'];
        return $this;
    }
    public function filter(string $column, string $op, mixed $value): static
    {
        $this->filters[] = [$column, $op === 'notIn' ? 'not_in' : $op, self::wire($value)];
        return $this;
    }

    public function limit(int $n): static { $this->limitVal = $n; return $this; }
    public function cursor(string $opaque): static { $this->cursorVal = $opaque; return $this; }
    public function count(string $mode): static { $this->countMode = $mode; return $this; }

    /**
     * The value of the single `->eq('id', ...)` filter of a write, as one escaped path segment. Any other filter, a
     * second one on `id`, or `limit` / `cursor` / `count` is refused.
     */
    protected function recordSegment(string $verb, string $collection, string $missing): string
    {
        $idVal = null;
        $offending = null;
        foreach ($this->filters as [$col, $op, $val]) {
            if ($col === 'id' && $op === 'eq') {
                if ($idVal === null) {
                    $idVal = $val;
                    continue;
                }
                $offending = 'the second filter "eq" on column "id"';
            } else {
                $offending = sprintf('the filter "%s" on column "%s"', $op, $col);
            }
            break;
        }
        foreach (['limit' => $this->limitVal, 'cursor' => $this->cursorVal, 'count' => $this->countMode] as $name => $set) {
            if ($offending === null && $set !== null) {
                $offending = $name . '()';
            }
        }
        if ($offending !== null) {
            throw new KError(
                'K9O_INVALID_FIELD_VALUE',
                sprintf('%s() accepts only one ->eq("id", ...) filter; remove %s', $verb, $offending),
                ['collection' => $collection]
            );
        }
        if ($idVal === null) {
            throw new KError('K9O_INVALID_FIELD_VALUE', $missing, ['collection' => $collection]);
        }
        return DatasetChecks::segment($idVal, 'record id');
    }

    /** @return array<string, string> */
    protected function toQuery(): array
    {
        $q = [];
        foreach ($this->filters as [$col, $op, $val]) {
            if (in_array($col, self::RESERVED_COLUMNS, true)) {
                throw new KError('K9O_INVALID_FIELD_VALUE', sprintf('a column named "%s" cannot be filtered on', $col), ['column' => $col]);
            }
            if (array_key_exists($col, $q)) {
                throw new KError('K9O_INVALID_FIELD_VALUE', 'Only one filter per column is supported yet.', ['column' => $col]);
            }
            $q[$col] = $op . '.' . $val;
        }
        if ($this->limitVal !== null) $q['limit'] = (string) $this->limitVal;
        if ($this->cursorVal !== null) $q['cursor'] = $this->cursorVal;
        if ($this->countMode !== null) $q['count'] = $this->countMode;
        return $q;
    }
}

final class SelectBuilder extends BaseBuilder
{
    /** @var array<string, string> */
    private array $search = [];

    /** @var array{column: string, vector: list<int|float>, metric?: string, limit?: int}|null */
    private ?array $vector = null;

    public function __construct(
        private readonly HttpClientConfig $config,
        private readonly string $collection
    ) {}

    private static function invalid(string $message): KError
    {
        return new KError('K9O_INVALID_FIELD_VALUE', $message);
    }

    private static function checkColumn(string $column): void
    {
        if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]{0,62}$/D', $column) !== 1) {
            throw self::invalid('search column must be a column name: letters, digits and underscores, starting with a letter or underscore');
        }
    }

    /** Full-text search over one text column. `$type` is "plain", "phrase" or "websearch". */
    public function textSearch(string $column, string $query, string $language = 'english', string $type = 'plain'): static
    {
        self::checkColumn($column);
        if ($query === '') {
            throw self::invalid('text search query must be a non-empty string');
        }
        if (preg_match('/^[a-zA-Z_]+$/D', $language) !== 1) {
            throw self::invalid('text search language must be letters and underscores only');
        }
        if (!in_array($type, ['plain', 'phrase', 'websearch'], true)) {
            throw self::invalid('text search type must be one of plain, phrase, websearch');
        }
        unset($this->search['text_search_language'], $this->search['text_search_type']);
        $this->search['text_search'] = $column . ':' . $query;
        if ($language !== 'english') $this->search['text_search_language'] = $language;
        if ($type !== 'plain') $this->search['text_search_type'] = $type;
        return $this;
    }

    /**
     * Nearest-neighbour search over one vector column; results come back closest first.
     * `$metric` is "cosine", "euclidean" or "dot"; `$limit` is 1 to 1000 (server default 10).
     * The embedding travels in a request body (`POST data/<collection>/search`), so real embeddings work. The rows
     * returned are at most the smaller of `limit()` (default 50) and this `$limit` (default 10): set both to get N rows.
     * It cannot be combined with `textSearch`.
     *
     * @param list<int|float> $embedding
     */
    public function vectorSearch(string $column, array $embedding, string $metric = 'cosine', ?int $limit = null): static
    {
        self::checkColumn($column);
        if ($embedding === [] || !array_is_list($embedding)) {
            throw self::invalid('embedding must be a non-empty list of finite numbers');
        }
        foreach ($embedding as $v) {
            if (!(is_int($v) || (is_float($v) && is_finite($v)))) {
                throw self::invalid('embedding must be a non-empty list of finite numbers');
            }
        }
        if (!in_array($metric, ['cosine', 'euclidean', 'dot'], true)) {
            throw self::invalid('vector metric must be one of cosine, euclidean, dot');
        }
        if ($limit !== null && ($limit < 1 || $limit > 1000)) {
            throw self::invalid('vector limit must be an integer from 1 to 1000');
        }
        $this->vector = ['column' => $column, 'vector' => array_values($embedding)];
        if ($metric !== 'cosine') $this->vector['metric'] = $metric;
        if ($limit !== null) $this->vector['limit'] = $limit;
        return $this;
    }

    public function execute(): Envelope
    {
        if ($this->vector !== null) {
            if (isset($this->search['text_search'])) {
                throw self::invalid('textSearch and vectorSearch cannot be combined on one query');
            }
            $body = ['vector_search' => $this->vector];
            $filter = [];
            foreach ($this->toQuery() as $key => $value) {
                if ($key === 'limit') {
                    $body['limit'] = $this->limitVal;
                } elseif ($key === 'cursor' || $key === 'count') {
                    $body[$key] = $value;
                } else {
                    $filter[$key] = $value;
                }
            }
            if ($filter !== []) {
                $body['filter'] = $filter;
            }
            return HttpTransport::request(
                $this->config, 'POST', FromBuilder::collectionPath($this->config, $this->collection) . '/search', $body
            );
        }
        return HttpTransport::request(
            $this->config, 'GET', FromBuilder::collectionPath($this->config, $this->collection), null, $this->toQuery() + $this->search
        );
    }
}

final class UpdateBuilder extends BaseBuilder
{
    private bool $requireApproval = false;

    /**
     * Ask for this update to wait for approval (`?require_approval=true`). The answer is then the queued change
     * (HTTP 202) or, when an `auto_approve` policy covers the write, the updated row: see `QueuedChange::isQueuedWrite`.
     */
    public function requireApproval(): static
    {
        $this->requireApproval = true;
        return $this;
    }

    public function __construct(
        private readonly HttpClientConfig $config,
        private readonly string $collection,
        private readonly array $patch
    ) {}

    public function execute(): Envelope
    {
        $segment = $this->recordSegment(
            'update', $this->collection,
            'update() requires ->eq("id", ...) filter; changing many rows in one call is not supported'
        );
        $path = FromBuilder::collectionPath($this->config, $this->collection) . '/' . $segment;
        return HttpTransport::request($this->config, 'PATCH', $path, $this->patch, $this->requireApproval ? self::APPROVAL_QUERY : []);
    }
}

final class DeleteBuilder extends BaseBuilder
{
    private bool $requireApproval = false;

    /**
     * Ask for this delete to wait for approval (`?require_approval=true`). The answer is then the queued change
     * (HTTP 202) or, when an `auto_approve` policy covers the write, the deleted record: see `QueuedChange::isQueuedWrite`.
     */
    public function requireApproval(): static
    {
        $this->requireApproval = true;
        return $this;
    }

    public function __construct(
        private readonly HttpClientConfig $config,
        private readonly string $collection
    ) {}

    public function execute(): Envelope
    {
        $segment = $this->recordSegment(
            'delete', $this->collection,
            'delete() requires ->eq("id", ...) filter; deleting many rows in one call is not supported'
        );
        $path = FromBuilder::collectionPath($this->config, $this->collection) . '/' . $segment;
        return HttpTransport::request($this->config, 'DELETE', $path, null, $this->requireApproval ? self::APPROVAL_QUERY : []);
    }
}
