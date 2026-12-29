<?php

declare(strict_types=1);

namespace K9o;

/**
 * The payload of a collection row event (`row_inserted`, `row_updated`, `row_deleted`) on a `collections.*` topic.
 * There are no old values.
 */
final class CollectionRow
{
    private const EVENT_TYPES = ['row_inserted', 'row_updated', 'row_deleted'];

    /**
     * @param int|float|string $id the row id
     * @param array<string, mixed>|null $values the row's new image: only the columns you may read, with the column names
     *        exactly as the collection has them; null for `row_deleted` and when `$valuesOmitted` is set
     * @param list<string> $sealed the protected columns in `$values`: their value is the opaque stored form, never
     *        plaintext; read them with `reveal` through the data API
     * @param list<string> $changed on an update, the columns the write set that you can read
     * @param string|null $valuesOmitted `too_large` when the row is over the platform bound and carries no values: read
     *        it by id
     */
    public function __construct(
        public readonly string $collection,
        public readonly int|float|string $id,
        public readonly ?array $values,
        public readonly array $sealed,
        public readonly array $changed,
        public readonly ?string $valuesOmitted
    ) {}

    /**
     * The row change of an event yielded by `realtime->subscribe`, or null when it is not a collection row event.
     *
     * @param array<string, mixed> $event
     */
    public static function fromEvent(array $event): ?self
    {
        $topic = $event['topic'] ?? null;
        $payload = $event['payload'] ?? null;
        if (!is_string($topic) || !str_starts_with($topic, 'collections.')
            || !in_array($event['eventType'] ?? null, self::EVENT_TYPES, true) || !is_array($payload)) {
            return null;
        }
        $collection = $payload['collection'] ?? null;
        $id = $payload['id'] ?? null;
        if (!is_string($collection) || !(is_string($id) || is_int($id) || is_float($id))) {
            return null;
        }
        $values = $payload['values'] ?? null;
        $omitted = $payload['values_omitted'] ?? null;
        return new self(
            $collection,
            $id,
            is_array($values) ? $values : null,
            self::names($payload['sealed'] ?? null),
            self::names($payload['changed'] ?? null),
            is_string($omitted) ? $omitted : null
        );
    }

    /** @return list<string> */
    private static function names(mixed $list): array
    {
        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }
}
