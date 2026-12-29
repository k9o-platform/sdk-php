<?php

declare(strict_types=1);

namespace K9o;

/**
 * Migration lifecycle namespace — $client->migrations.
 * PHP idiom: camelCase + Envelope return + throw KError.
 *
 * Wire mapping (member-plane, /@<projectSlug>/migrations/...):
 *   - apply($migrations)            → POST   /@<slug>/migrations/apply
 *   - list()                        → GET    /@<slug>/migrations
 *   - get($version)                 → GET    /@<slug>/migrations/<version>
 *   - queue($migrations)            → POST   /@<slug>/migrations/queue
 *   - listPending()                → GET    /@<slug>/migrations/pending
 *   - applyPending($pendingId)     → POST   /@<slug>/migrations/pending/<pendingId>/apply
 *   - rejectPending($pendingId)    → POST   /@<slug>/migrations/pending/<pendingId>/reject
 *   - deletePending($pendingId)    → DELETE /@<slug>/migrations/pending/<pendingId>
 *
 * TYPE MODEL: descriptors are plain `array`s with camelCase keys, pinned by the PHPStan/Psalm shapes below.
 * `MigrationWire` converts them key by key to the gateway's names and refuses a key it does not know (including
 * the old snake_case spellings), so an attribute such as `notNull` or `gateScope` is never dropped in silence.
 *
 * Migrations are STRUCTURED DECLARATIVE DDL, never raw SQL: every schema change is a typed, key-tagged operation.
 * Raw SQL is the separate runtime client->query() surface, which cannot create or alter schema.
 *
 * Table, column, collection and bucket names, rule predicates and enum values are sent as you write them.
 *
 * @phpstan-type ColumnReferences array{collection: string, on: string,
 *     onDelete?: 'CASCADE'|'RESTRICT'|'SET NULL'|'NO ACTION', onUpdate?: 'CASCADE'|'RESTRICT'|'SET NULL'|'NO ACTION',
 *     dependsOn?: array{field: string, targetColumn: string}}
 * @phpstan-type ColumnEncryption bool|array{store?: 'inline'|'vault', searchable?: bool}
 * @phpstan-type ColumnSpec array{name: string, type: string, primaryKey?: bool, notNull?: bool, unique?: bool,
 *     default?: string, references?: ColumnReferences, encrypted?: ColumnEncryption, blindIndexed?: bool,
 *     audit?: array{mode?: string, subject?: string}}
 * @phpstan-type IndexSpec array{name?: string, columns: list<string>, unique?: bool}
 * @phpstan-type Operation array{createTable: array{name: string, columns: list<ColumnSpec>, indexes?: list<IndexSpec>}}
 *     |array{dropTable: string}
 *     |array{addColumn: array{table: string, column: ColumnSpec}}
 *     |array{dropColumn: array{table: string, column: string}}
 *     |array{alterTable: array{name: string, addColumns?: list<ColumnSpec>, dropColumns?: list<string>}}
 *     |array{createIndex: array{table: string, index: IndexSpec}}
 *     |array{dropIndex: array{name: string}}
 *     |array{renameColumn: array{table: string, from: string, to: string}}
 *     |array{addReference: array{table: string, column: string, references: ColumnReferences, notValid?: bool}}
 *     |array{validateReference: array{table: string, column: string}}
 *     |array{dropReference: array{table: string, column: string}}
 *     |array{dropPolicy: array{table: string, actions?: list<string>}}
 * @phpstan-type ActionRule array{rule?: mixed}
 *
 * `endUserAccess` is what end users may do with a collection's rows. `own`: read and change only the rows they own, as your
 * policies allow. `read`: read what your policies allow and write nothing. `null` removes the setting, so end users are
 * denied again. Left out, the stored setting stays as it is; a collection that never had one denies end users. `endUsers`
 * grants end-user writes, for `own` only: present, it replaces the collection's earlier grants; left out, they stay.
 *
 * @phpstan-type EndUserGrant array{rule: mixed}|array{allow: true}
 * @phpstan-type CollectionPolicy array{
 *     references?: list<array{collection: string, on: string, as: string, type?: 'inner'|'left'}>,
 *     actions?: array{select?: ActionRule, insert?: ActionRule, update?: ActionRule, delete?: ActionRule},
 *     residency?: array{class?: string, ownerColumn?: string, distribution?: string, crossBorderBasis?: string},
 *     display?: array{label: string, sublabel?: string}, gateScope?: 'none'|'owner', audit?: array{values?: bool},
 *     endUserAccess?: 'own'|'read'|null, endUsers?: array{actions: array{insert?: EndUserGrant,
 *     update?: EndUserGrant, delete?: EndUserGrant, restore?: EndUserGrant}|\stdClass}}
 * @phpstan-type BucketPolicy array{public?: bool,
 *     actions?: array{read?: ActionRule, upload?: ActionRule, delete?: ActionRule, list?: ActionRule}}
 * @phpstan-type MigrationPolicy array{collections?: array<string, CollectionPolicy>, buckets?: array<string, BucketPolicy>}
 * @phpstan-type Migration array{version: int, slug: string, up: Operation|list<Operation>,
 *     down?: Operation|list<Operation>, policy?: MigrationPolicy}
 *
 * --- Server-returned records. ---
 * @phpstan-type AppliedMigration array{version: int, slug: string, checksum: string, applied_at: string}
 * @phpstan-type PendingMigration array{
 *     id: string, version: int, slug: string, checksum: string, status: string,
 *     queued_at: string, queued_by: string
 * }
 *
 * @phpstan-import-type Migration from Migrations
 */
final class Migrations
{
    public function __construct(private readonly HttpClientConfig $config) {}

    private function requireProjectSlug(): string
    {
        if ($this->config->projectSlug === null || $this->config->projectSlug === '') {
            throw new KError('K9O_MISSING_PROJECT_CONTEXT', 'migrations operations require projectSlug bound on the client');
        }
        return $this->config->projectSlug;
    }

    /**
     * Apply migrations immediately (PROJECT_ADMIN minimum).
     *
     * @param list<Migration> $migrations structured declarative-DDL migrations
     */
    public function apply(array $migrations): Envelope
    {
        $slug = $this->requireProjectSlug();
        return HttpTransport::request($this->config, 'POST', UrlGrammar::projectPath($slug, 'migrations/apply'), ['migrations' => MigrationWire::convert($migrations)]);
    }

    /** List applied migrations on the project. */
    public function list(): Envelope
    {
        $slug = $this->requireProjectSlug();
        return HttpTransport::request($this->config, 'GET', UrlGrammar::projectPath($slug, 'migrations'));
    }

    /** Get a single applied migration by version. */
    public function get(string $version): Envelope
    {
        $slug = $this->requireProjectSlug();
        return HttpTransport::request($this->config, 'GET', UrlGrammar::projectPath($slug, 'migrations/' . rawurlencode($version)));
    }

    /**
     * Queue migrations for maker-checker approval.
     *
     * @param list<Migration> $migrations structured declarative-DDL migrations
     */
    public function queue(array $migrations): Envelope
    {
        $slug = $this->requireProjectSlug();
        return HttpTransport::request($this->config, 'POST', UrlGrammar::projectPath($slug, 'migrations/queue'), ['migrations' => MigrationWire::convert($migrations)]);
    }

    /** List pending (queued, not yet approved) migrations. */
    public function listPending(): Envelope
    {
        $slug = $this->requireProjectSlug();
        return HttpTransport::request($this->config, 'GET', UrlGrammar::projectPath($slug, 'migrations/pending'));
    }

    /** Approve + apply a pending migration. */
    public function applyPending(string $pendingId): Envelope
    {
        $slug = $this->requireProjectSlug();
        return HttpTransport::request($this->config, 'POST', UrlGrammar::projectPath($slug, 'migrations/pending/' . rawurlencode($pendingId) . '/apply'));
    }

    /** Reject a pending migration (transitions to rejected; does not apply). */
    public function rejectPending(string $pendingId, ?string $reason = null): Envelope
    {
        $slug = $this->requireProjectSlug();
        $body = $reason !== null ? ['reason' => $reason] : null;
        return HttpTransport::request($this->config, 'POST', UrlGrammar::projectPath($slug, 'migrations/pending/' . rawurlencode($pendingId) . '/reject'), $body);
    }

    /** Delete a pending migration from the queue. */
    public function deletePending(string $pendingId): Envelope
    {
        $slug = $this->requireProjectSlug();
        return HttpTransport::request($this->config, 'DELETE', UrlGrammar::projectPath($slug, 'migrations/pending/' . rawurlencode($pendingId)));
    }
}
