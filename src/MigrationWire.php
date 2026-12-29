<?php

declare(strict_types=1);

namespace K9o;

/**
 * @internal Converts migration descriptors to the gateway's wire names, one level at a time and key by key, keeping the
 * order the caller wrote (the gateway checksums the migration). A key that is not listed here is refused before anything
 * is sent. Names the caller chose (tables, columns, collections, buckets), rule predicates and values are not touched.
 *
 * Each shape maps an accepted key to `[wire name, converter for its value or null to send the value as it is]`.
 */
final class MigrationWire
{
    private function __construct() {}

    /**
     * @param array<mixed> $migrations
     * @return array<mixed>
     */
    public static function convert(array $migrations): array
    {
        $out = [];
        foreach ($migrations as $i => $m) {
            $out[$i] = self::object($m, "migrations[$i]", [
                'version' => ['version', null],
                'slug' => ['slug', null],
                'up' => ['up', self::operations(...)],
                'down' => ['down', self::operations(...)],
                'policy' => ['policy', self::policy(...)],
            ]);
        }
        return $out;
    }

    /** @param array<string, array{string, ?\Closure}> $shape */
    private static function object(mixed $value, string $at, array $shape): mixed
    {
        $isObject = $value instanceof \stdClass;
        $in = $isObject ? (array) $value : $value;
        // A scalar or null where an object belongs is the gateway's to refuse; there is no key in it to lose.
        if (!is_array($in)) {
            return $value;
        }
        Options::check($in, array_keys($shape), $at);
        $out = [];
        foreach ($in as $k => $v) {
            [$wire, $convert] = $shape[$k];
            $out[$wire] = $convert === null ? $v : $convert($v, "$at.$k");
        }
        return $isObject ? (object) $out : $out;
    }

    /** A list: an associative array here would carry its keys to the gateway unchecked. */
    private static function listOf(mixed $value, string $at, \Closure $convert): mixed
    {
        if (is_array($value) && !array_is_list($value)) {
            throw new KError('K9O_INVALID_FIELD_VALUE', "$at must be a list", ['field' => $at, 'reason' => 'not_a_list']);
        }
        return self::each($value, $at, $convert);
    }

    private static function each(mixed $value, string $at, \Closure $convert): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $out = [];
        foreach ($value as $k => $v) {
            $out[$k] = $convert($v, "$at.$k");
        }
        return $out;
    }

    /** `up` / `down`: one operation or a list of them. */
    private static function operations(mixed $value, string $at): mixed
    {
        if (is_array($value) && array_is_list($value)) {
            return self::each($value, $at, self::operation(...));
        }
        return self::operation($value, $at);
    }

    private static function operation(mixed $value, string $at): mixed
    {
        // The gateway runs one operation per entry and would ignore the others.
        if ((is_array($value) || $value instanceof \stdClass) && count((array) $value) !== 1) {
            throw new KError('K9O_INVALID_FIELD_VALUE', "$at must carry exactly one operation", ['field' => $at, 'reason' => 'one_operation_per_entry']);
        }
        $tableColumn = ['table' => ['table', null], 'column' => ['column', null]];
        return self::object($value, $at, [
            'createTable' => ['create_table', static fn (mixed $v, string $a): mixed => self::object($v, $a, [
                'name' => ['name', null],
                'columns' => ['columns', self::columns(...)],
                'indexes' => ['indexes', static fn (mixed $l, string $b): mixed => self::listOf($l, $b, self::index(...))],
            ])],
            'dropTable' => ['drop_table', null],
            'addColumn' => ['add_column', static fn (mixed $v, string $a): mixed => self::object($v, $a, [
                'table' => ['table', null],
                'column' => ['column', self::column(...)],
            ])],
            'dropColumn' => ['drop_column', static fn (mixed $v, string $a): mixed => self::object($v, $a, $tableColumn)],
            'alterTable' => ['alter_table', static fn (mixed $v, string $a): mixed => self::object($v, $a, [
                'name' => ['name', null],
                'addColumns' => ['add_columns', self::columns(...)],
                'dropColumns' => ['drop_columns', null],
            ])],
            'createIndex' => ['create_index', static fn (mixed $v, string $a): mixed => self::object($v, $a, [
                'table' => ['table', null],
                'index' => ['index', self::index(...)],
            ])],
            'dropIndex' => ['drop_index', static fn (mixed $v, string $a): mixed => self::object($v, $a, ['name' => ['name', null]])],
            'renameColumn' => ['rename_column', static fn (mixed $v, string $a): mixed => self::object($v, $a, [
                'table' => ['table', null],
                'from' => ['from', null],
                'to' => ['to', null],
            ])],
            'addReference' => ['add_reference', static fn (mixed $v, string $a): mixed => self::object($v, $a, $tableColumn + [
                'references' => ['references', self::references(...)],
                'notValid' => ['not_valid', null],
            ])],
            'validateReference' => ['validate_reference', static fn (mixed $v, string $a): mixed => self::object($v, $a, $tableColumn)],
            'dropReference' => ['drop_reference', static fn (mixed $v, string $a): mixed => self::object($v, $a, $tableColumn)],
            'dropPolicy' => ['drop_policy', static fn (mixed $v, string $a): mixed => self::object($v, $a, [
                'table' => ['table', null],
                'actions' => ['actions', null],
            ])],
        ]);
    }

    private static function columns(mixed $value, string $at): mixed
    {
        return self::listOf($value, $at, self::column(...));
    }

    private static function column(mixed $value, string $at): mixed
    {
        return self::object($value, $at, [
            'name' => ['name', null],
            'type' => ['type', null],
            'primaryKey' => ['primary_key', null],
            'notNull' => ['not_null', null],
            'unique' => ['unique', null],
            'default' => ['default', null],
            'references' => ['references', self::references(...)],
            'encrypted' => ['encrypted', static fn (mixed $v, string $a): mixed => self::object($v, $a, [
                'store' => ['store', null],
                'searchable' => ['searchable', null],
            ])],
            'blindIndexed' => ['blind_indexed', null],
            'audit' => ['audit', static fn (mixed $v, string $a): mixed => self::object($v, $a, [
                'mode' => ['mode', null],
                'subject' => ['subject', null],
            ])],
        ]);
    }

    private static function references(mixed $value, string $at): mixed
    {
        return self::object($value, $at, [
            'collection' => ['collection', null],
            'on' => ['on', null],
            'onDelete' => ['on_delete', null],
            'onUpdate' => ['on_update', null],
            'dependsOn' => ['depends_on', static fn (mixed $v, string $a): mixed => self::object($v, $a, [
                'field' => ['field', null],
                'targetColumn' => ['target_column', null],
            ])],
        ]);
    }

    private static function index(mixed $value, string $at): mixed
    {
        return self::object($value, $at, [
            'name' => ['name', null],
            'columns' => ['columns', null],
            'unique' => ['unique', null],
        ]);
    }

    private static function policy(mixed $value, string $at): mixed
    {
        return self::object($value, $at, [
            // The keys of `collections` and `buckets` are the caller's names.
            'collections' => ['collections', static fn (mixed $v, string $a): mixed => self::named($v, $a, self::collectionPolicy(...))],
            'buckets' => ['buckets', static fn (mixed $v, string $a): mixed => self::named($v, $a, self::bucketPolicy(...))],
        ]);
    }

    private static function named(mixed $value, string $at, \Closure $convert): mixed
    {
        if ($value instanceof \stdClass) {
            return (object) self::each((array) $value, $at, $convert);
        }
        return self::each($value, $at, $convert);
    }

    /** @param list<string> $names */
    private static function rules(array $names): \Closure
    {
        $rule = static fn (mixed $v, string $a): mixed => self::object($v, $a, ['rule' => ['rule', null]]);
        $shape = [];
        foreach ($names as $n) {
            $shape[$n] = [$n, $rule];
        }
        return static fn (mixed $v, string $a): mixed => self::object($v, $a, $shape);
    }

    private static function collectionPolicy(mixed $value, string $at): mixed
    {
        return self::object($value, $at, [
            'references' => ['references', static fn (mixed $l, string $b): mixed => self::listOf($l, $b, static fn (mixed $v, string $a): mixed => self::object($v, $a, [
                'collection' => ['collection', null],
                'on' => ['on', null],
                'as' => ['as', null],
                'type' => ['type', null],
            ]))],
            'actions' => ['actions', self::rules(['select', 'insert', 'update', 'delete'])],
            'residency' => ['residency', static fn (mixed $v, string $a): mixed => self::object($v, $a, [
                'class' => ['class', null],
                'ownerColumn' => ['owner_column', null],
                'distribution' => ['distribution', null],
                'crossBorderBasis' => ['cross_border_basis', null],
            ])],
            'display' => ['display', static fn (mixed $v, string $a): mixed => self::object($v, $a, [
                'label' => ['label', null],
                'sublabel' => ['sublabel', null],
            ])],
            'gateScope' => ['gate_scope', null],
            'endUserAccess' => ['end_user_access', null],
            'endUsers' => ['end_users', self::endUsers(...)],
            'audit' => ['audit', static fn (mixed $v, string $a): mixed => self::object($v, $a, ['values' => ['values', null]])],
        ]);
    }

    /** End-user write grants. An empty PHP array would become a JSON list, and `actions` with no grants is a valid request. */
    private static function endUsers(mixed $value, string $at): mixed
    {
        $grant = static fn (mixed $v, string $a): mixed => self::object($v, $a, ['rule' => ['rule', null], 'allow' => ['allow', null]]);
        return self::object($value, $at, [
            'actions' => ['actions', static fn (mixed $v, string $a): mixed => $v === [] ? new \stdClass() : self::object($v, $a, [
                'insert' => ['insert', $grant],
                'update' => ['update', $grant],
                'delete' => ['delete', $grant],
                'restore' => ['restore', $grant],
            ])],
        ]);
    }

    private static function bucketPolicy(mixed $value, string $at): mixed
    {
        return self::object($value, $at, [
            'public' => ['public', null],
            'actions' => ['actions', self::rules(['read', 'upload', 'delete', 'list'])],
        ]);
    }
}
