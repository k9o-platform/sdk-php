<?php

declare(strict_types=1);

namespace K9o;

/** Argument checks shared by the metadata namespaces. Every failure throws before a request is sent. */
final class MetadataChecks
{
    public const PREFIX = 'metadata.';
    public const MAX_COLUMNS = 64;
    public const MAX_LIMIT = 1000;
    public const METRICS = ['cosine', 'euclidean', 'dot'];
    public const OPS = [
        'eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'contains', 'startsWith', 'endsWith', 'in', 'notIn', 'and', 'or', 'not',
    ];
    /** Operators whose wire spelling differs. */
    private const WIRE_OPS = ['startsWith' => 'starts_with', 'endsWith' => 'ends_with', 'notIn' => 'not_in'];
    private const SLICES = ['collection', 'telemetry', 'storage'];
    private const SCOPE = '/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D';
    private const IDENT = '/^[a-zA-Z_][a-zA-Z0-9_]{0,62}$/D';
    /** On a telemetry surface these where fields are bare, never prefixed. */
    private const TELEMETRY_FIELDS = ['createdAt', 'actorId'];

    private function __construct() {}

    public static function invalid(string $message, array $context = []): KError
    {
        return ApprovalChecks::invalid($message, $context);
    }

    public static function path(HttpClientConfig $config, string $tail): string
    {
        return UrlGrammar::projectPath(ApprovalChecks::projectSlug($config, 'metadata'), 'metadata/' . $tail);
    }

    public static function sliceOf(string $surface): string
    {
        return substr($surface, 0, (int) strpos($surface, ':'));
    }

    public static function surface(mixed $surface, string $name): string
    {
        if (!is_string($surface)) {
            throw self::invalid("$name must be a string such as collection:posts", ['surface' => $surface]);
        }
        $at = strpos($surface, ':');
        $slice = $at === false ? '' : substr($surface, 0, $at);
        $scope = $at === false ? '' : substr($surface, $at + 1);
        if (!in_array($slice, self::SLICES, true) || preg_match(self::SCOPE, $scope) !== 1
            || ($slice === 'collection' && preg_match(self::IDENT, $scope) !== 1)) {
            throw new KError(
                'K9O_UNKNOWN_SURFACE',
                sprintf('%s "%s" is not a surface: use collection:<name>, telemetry:<event> or storage:<bucket>', $name, $surface),
                ['surface' => $surface]
            );
        }
        return $surface;
    }

    public static function collectionSurface(mixed $surface, string $name): string
    {
        $s = self::surface($surface, $name);
        if (self::sliceOf($s) !== 'collection') {
            throw self::invalid("$name must be a collection surface (collection:<name>)", ['surface' => $s]);
        }
        return $s;
    }

    public static function collectionName(mixed $collection): string
    {
        if (!is_string($collection) || preg_match(self::IDENT, $collection) !== 1) {
            throw self::invalid('collection must be a collection name', ['collection' => $collection]);
        }
        return $collection;
    }

    /** A whole number from 1 to 1000, or null. */
    public static function limit(mixed $value, string $name): void
    {
        if ($value !== null && (!is_int($value) || $value < 1 || $value > self::MAX_LIMIT)) {
            throw self::invalid(sprintf('%s must be a whole number from 1 to %d', $name, self::MAX_LIMIT), [$name => $value]);
        }
    }

    /** The name on the wire: `metadata.<name>`, adding the prefix when it is missing. */
    public static function prefixed(mixed $name, string $label): string
    {
        if (!is_string($name) || $name === '' || $name === self::PREFIX) {
            throw self::invalid("$label must be a column name", [$label => $name]);
        }
        return str_starts_with($name, self::PREFIX) ? $name : self::PREFIX . $name;
    }

    /**
     * @return list<array<string, mixed>>|null
     */
    public static function where(mixed $where, bool $telemetry): ?array
    {
        if ($where === null) {
            return null;
        }
        if (!is_array($where) || !array_is_list($where)) {
            throw self::invalid('where must be a list of [field, op, value] arrays');
        }
        $out = [];
        foreach ($where as $i => $clause) {
            if (!is_array($clause) || array_is_list($clause)) {
                throw self::invalid("where[$i] must be an array with field, op and value");
            }
            $op = $clause['op'] ?? null;
            if (!is_string($op) || !in_array($op, self::OPS, true)) {
                throw self::invalid(sprintf('where[%d].op must be one of: %s', $i, implode(', ', self::OPS)), ['op' => $op]);
            }
            $field = $clause['field'] ?? null;
            $bare = $telemetry && is_string($field) && in_array($field, self::TELEMETRY_FIELDS, true);
            $clause['op'] = self::WIRE_OPS[$op] ?? $op;
            $clause['field'] = $bare ? $field : self::prefixed($field, "where[$i].field");
            $out[] = $clause;
        }
        return $out;
    }
}
