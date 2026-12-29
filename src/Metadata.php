<?php

declare(strict_types=1);

namespace K9o;

/**
 * Metadata — $client->metadata. Metadata is a set of columns you declare on a collection (or on another data surface)
 * so that they can be filtered, searched and followed live through one API, with the same access rules as the data itself.
 *
 *   filter($surfaces, $where, $limit, $cursor)           POST  /@<slug>/metadata/query
 *   set($collection, $id, $metadata)                     PATCH /@<slug>/metadata/collection/<collection>/<id>
 *   search($surface, $field, $q, $limit)                 POST  /@<slug>/metadata/search
 *   vectors->nearest($surface, $column, $embedding, ...) POST  /@<slug>/metadata/vectors/nearest
 *   subscribe($surface, $options)                        GET   /@<slug>/metadata/subscribe?surface=  (SSE)
 *   index->get($collection)                              GET   /@<slug>/metadata/index/<collection>
 *   index->declare($collection, $columns)                PUT   /@<slug>/metadata/index/<collection>
 *
 * Declare columns first (`index->declare`); `set` writes declared columns only, and `filter`, `search` and
 * `vectors->nearest` read declared columns only. Column names given to `filter` (`where[].field`), `search` (`$field`)
 * and `vectors->nearest` (`$column`) are sent as `metadata.<name>`; the prefix is added when you leave it out. Rows come
 * back with bare column names under `metadata`.
 *
 * A bad argument throws KError K9O_INVALID_FIELD_VALUE (or K9O_UNKNOWN_SURFACE for a malformed surface) before any
 * request is sent. The gateway's own errors arrive as KError with its code. The ones to expect:
 *   - 400 `K9O_UNKNOWN_SURFACE`: the surface is not `collection:<name>`, `telemetry:<event>` or `storage:<bucket>`.
 *   - 400 `K9O_METADATA_FIELD_NOT_INDEXED`: the column is not declared (`context['field']`).
 *   - 400 `K9O_ENCRYPTED_COLUMN_OPERATION_UNSUPPORTED`: an encrypted column supports only `eq` (not null) and `in`; no search or nearest.
 *   - 400 `K9O_INVALID_FIELD_VALUE`, `K9O_INVALID_CURSOR`: a bad body field or cursor.
 *   - 403 `K9O_ACCESS_DENIED`, `K9O_EXTENSION_PERMISSION_DENIED`: no access to the surface.
 *   - 404 `K9O_COLLECTION_NOT_FOUND` (declare on a missing collection), `K9O_NOT_FOUND` (set on a missing record).
 *   - 413 `K9O_QUERY_RESULT_TOO_LARGE`: more than 10000 rows across the surfaces (`context['cap']`, `context['surfaces']`).
 *   - 501 `K9O_NOT_IMPLEMENTED`: `storage:` surfaces pass the SDK's check, and the gateway answers 501 for them.
 */
final class Metadata
{
    public readonly MetadataVectors $vectors;
    public readonly MetadataIndex $index;

    public function __construct(private readonly HttpClientConfig $config)
    {
        $this->vectors = new MetadataVectors($config);
        $this->index = new MetadataIndex($config);
    }

    /**
     * Rows of one or more surfaces whose declared columns meet `$where`, in request order. `data` is a list of rows
     * `['surface', 'scope', 'record_id' or 'event_id', 'metadata']`. Page with `$cursor` when exactly one surface is named:
     * the next cursor is `$response->meta->cursor->next`, null on the last page. More than 10000 rows in all answers
     * 413 `K9O_QUERY_RESULT_TOO_LARGE`; a `storage:` surface answers 501 `K9O_NOT_IMPLEMENTED`.
     *
     * @param list<string> $surfaces `collection:<name>`, `telemetry:<event-prefix>` or `storage:<bucket>`
     * @param list<array{field: string, op: string, value?: mixed}>|null $where conditions applied to every surface.
     *        `op` is eq, neq, gt, gte, lt, lte, contains, startsWith, endsWith, in or notIn (and, or and not are in the
     *        grammar but the gateway refuses them today). On a collection each field may appear once; on a telemetry
     *        surface the fields are `createdAt` (gt, gte, lt, lte) and `actorId` (eq)
     * @param mixed $limit rows per surface, 1 to 1000 (the gateway defaults to 100)
     * @param string|null $cursor the cursor of the previous page; allowed with exactly one surface
     */
    public function filter(mixed $surfaces, mixed $where = null, mixed $limit = null, ?string $cursor = null): Envelope
    {
        $path = MetadataChecks::path($this->config, 'query');
        if (!is_array($surfaces) || !array_is_list($surfaces) || count($surfaces) < 1) {
            throw MetadataChecks::invalid('surfaces must be a non-empty list');
        }
        $checked = [];
        foreach ($surfaces as $i => $s) {
            $checked[] = MetadataChecks::surface($s, "surfaces[$i]");
        }
        MetadataChecks::limit($limit, 'limit');
        if ($cursor !== null) {
            if ($cursor === '') {
                throw MetadataChecks::invalid('cursor must be the cursor of a previous page');
            }
            if (count($checked) !== 1) {
                throw MetadataChecks::invalid('cursor is allowed only with exactly one surface', ['field' => 'cursor']);
            }
        }
        $telemetry = in_array('telemetry', array_map([MetadataChecks::class, 'sliceOf'], $checked), true);
        $wire = MetadataChecks::where($where, $telemetry);
        $body = ['surfaces' => $checked];
        if ($wire !== null) {
            $body['where'] = $wire;
        }
        if ($limit !== null) {
            $body['limit'] = $limit;
        }
        if ($cursor !== null) {
            $body['cursor'] = $cursor;
        }
        return HttpTransport::request($this->config, 'POST', $path, $body);
    }

    /**
     * Write declared columns of one record: `set('posts', 'p2', ['title' => 'New', 'priority' => 9])`. Keys are bare
     * column names (a leading `metadata.` is dropped); a column that is not declared answers 400
     * `K9O_METADATA_FIELD_NOT_INDEXED`. `data` is the whole updated record, including columns that are not declared.
     * The write runs through the record API's rules, so a write that needs approval is queued as it is there.
     *
     * @param array<string, mixed> $metadata at least one column
     */
    public function set(mixed $collection, mixed $id, mixed $metadata): Envelope
    {
        $name = MetadataChecks::collectionName($collection);
        if (!is_string($id) || $id === '') {
            throw MetadataChecks::invalid('id must be a record id', ['id' => $id]);
        }
        if (!is_array($metadata) || $metadata === [] || array_is_list($metadata)) {
            throw MetadataChecks::invalid('metadata must be an array with at least one column');
        }
        $bare = [];
        foreach ($metadata as $key => $value) {
            $key = (string) $key;
            $bare[str_starts_with($key, MetadataChecks::PREFIX) ? substr($key, strlen(MetadataChecks::PREFIX)) : $key] = $value;
        }
        return HttpTransport::request(
            $this->config,
            'PATCH',
            MetadataChecks::path($this->config, 'collection/' . rawurlencode($name) . '/' . DatasetChecks::segment($id, 'record id')),
            ['metadata' => $bare]
        );
    }

    /**
     * Full-text search over one declared text column of a collection. Returns the first page only (there is no cursor
     * input) and no rank. Matching is by word stem, so "finance" does not match "financial". `data` is a list of rows
     * as in `filter`.
     *
     * @param string $surface a `collection:<name>` surface
     * @param string $field the declared text column: `body` or `metadata.body`
     * @param string $q the words to look for
     * @param mixed $limit 1 to 1000 (the gateway defaults to 50)
     */
    public function search(mixed $surface, mixed $field, mixed $q, mixed $limit = null): Envelope
    {
        $path = MetadataChecks::path($this->config, 'search');
        $target = MetadataChecks::collectionSurface($surface, 'surface');
        $column = MetadataChecks::prefixed($field, 'field');
        if (!is_string($q) || $q === '') {
            throw MetadataChecks::invalid('q must be a non-empty string');
        }
        MetadataChecks::limit($limit, 'limit');
        $body = ['surface' => $target, 'field' => $column, 'q' => $q];
        if ($limit !== null) {
            $body['limit'] = $limit;
        }
        return HttpTransport::request($this->config, 'POST', $path, $body);
    }

    /**
     * Follow changes of a `collection:<name>` surface live. Yields `['topic', 'eventType', 'payload', 'occurredAt',
     * 'eventId']` where `eventType` is `row_inserted`, `row_updated` or `row_deleted` and `payload` is
     * `['collection' => ..., 'id' => ...]` only: read the record by id for its values. Changes to undeclared columns
     * are reported too.
     *
     * It is the reader behind `realtime->subscribe`: it reconnects with `Last-Event-ID`, drops events it already
     * delivered, calls `onResync` when the position is lost and gives up on a connection that is silent for the idle
     * limit. A 4xx answer is thrown once as a KError; a 5xx answer or a network failure is retried. Delivery is
     * at-least-once. Stop by leaving the `foreach`.
     *
     * @param array{fromSequence?: int, onResync?: callable(array<string, mixed>): mixed, idleTimeoutMs?: int} $options
     *        `fromSequence` (0 or more) starts from a known feed position on the first connection only
     * @return \Generator<int, array<string, mixed>>
     */
    public function subscribe(mixed $surface, array $options = []): \Generator
    {
        $slug = ApprovalChecks::projectSlug($this->config, 'metadata');
        $target = MetadataChecks::collectionSurface($surface, 'surface');
        foreach (array_keys($options) as $k) {
            if (!in_array($k, ['fromSequence', 'onResync', 'idleTimeoutMs'], true)) {
                throw MetadataChecks::invalid(sprintf('unknown option "%s"; allowed: fromSequence, onResync, idleTimeoutMs', (string) $k), ['option' => (string) $k]);
            }
        }
        $first = [];
        if (array_key_exists('fromSequence', $options)) {
            $from = $options['fromSequence'];
            if (!is_int($from) || $from < 0) {
                throw MetadataChecks::invalid('fromSequence must be a whole number, 0 or more', ['fromSequence' => $from]);
            }
            $first['from_sequence'] = (string) $from;
            unset($options['fromSequence']);
        }
        return Realtime::feed($this->config, UrlGrammar::projectPath($slug, 'metadata/subscribe'), ['surface' => $target], $options, $first);
    }
}
