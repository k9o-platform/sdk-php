<?php

declare(strict_types=1);

namespace K9o;

use K9o\Data\FromBuilder;

/**
 * k9o — Kilimanjaro platform SDK for PHP.
 *
 * Idiomatic PHP: camelCase methods + throw K9o\KError.
 *
 * Canonical usage:
 *
 * <code>
 * use K9o\K9oClient;
 * use K9o\KError;
 *
 * $k9o = K9oClient::create([
 *     'baseUrl'     => 'https://acme.api.k9o.dev',
 *     'apiKey'      => getenv('K9O_API_KEY'),
 *     'orgSlug'     => 'acme',
 *     'projectSlug' => 'member-portal',
 * ]);
 *
 * try {
 *     $response = $k9o->from('posts')->select()->limit(10)->execute();
 *     foreach ($response->data as $row) {
 *         echo json_encode($row), PHP_EOL;
 *     }
 *
 *     $session = $k9o->gate->signIn(email: 'u@x.com', password: '…');
 * } catch (KError $e) {
 *     fwrite(STDERR, "[{$e->code}] {$e->getMessage()}: {$e->recommendation}\n");
 * }
 * </code>
 */
final class K9oClient
{
    public readonly Projects $projects;
    public readonly Gate $gate;
    public readonly Studio $studio;
    public readonly Compute $compute;
    public readonly Ai $ai;
    public readonly Realtime $realtime;
    public readonly Streams $streams;
    public readonly Custody $custody;
    public readonly ExitSurface $exit;
    public readonly Approvals $approvals;
    public readonly ApprovalPolicies $approvalPolicies;
    public readonly Schema $schema;
    public readonly Org $org;
    public readonly Orgs $orgs;
    public readonly Migrations $migrations;
    public readonly Functions $functions;
    public readonly Policies $policies;
    public readonly Audit $audit;
    public readonly Me $me;
    public readonly Vault $vault;
    public readonly Storage $storage;
    public readonly Schedules $schedules;
    public readonly Vectors $vectors;
    public readonly Metadata $metadata;
    public readonly EndUsers $endUsers;
    public readonly Messaging $messaging;
    public readonly Rampart $rampart;
    public readonly Analytics $analytics;
    public readonly Rollups $rollups;
    public readonly Keys $keys;
    public readonly AuthMigrations $authMigrations;
    public readonly Extensions $extensions;
    public readonly Crypto $crypto;

    private function __construct(public readonly HttpClientConfig $config)
    {
        $this->projects = new Projects($config);
        $this->gate = new Gate($config);
        $this->studio = new Studio($config);
        $this->compute = new Compute($config);
        $this->ai = new Ai($config);
        $this->realtime = new Realtime($config);
        $this->streams = new Streams($config);
        $this->custody = new Custody($config);
        $this->exit = new ExitSurface($config);
        $this->approvals = new Approvals($config);
        $this->approvalPolicies = new ApprovalPolicies($config);
        $this->schema = new Schema($config);
        $this->org = new Org($config);
        $this->orgs = new Orgs($config);
        $this->migrations = new Migrations($config);
        $this->functions = new Functions($config);
        $this->policies = new Policies($config);
        $this->audit = new Audit($config);
        $this->me = new Me($config);
        $this->vault = new Vault($config);
        $this->storage = new Storage($config);
        $this->schedules = new Schedules($config);
        $this->vectors = new Vectors($config);
        $this->metadata = new Metadata($config);
        $this->endUsers = new EndUsers($config);
        $this->messaging = new Messaging($config);
        $this->rampart = new Rampart($config);
        $this->analytics = new Analytics($config);
        $this->rollups = new Rollups($config);
        $this->keys = new Keys($config);
        $this->authMigrations = new AuthMigrations($config);
        $this->extensions = new Extensions($config);
        $this->crypto = new Crypto($config);
    }

    /**
     * Factory — constructs a K9oClient bound to the supplied opts.
     *
     * `baseUrl` is OPTIONAL. When omitted it defaults to the public-cloud platform host (a convenience only, never
     * used to parse a host). When the host is a platform host (`api.<apex>` or `api-staging.<apex>`, any apex) and an
     * `orgSlug` is set, the org host `<orgSlug>.<host>` is derived. Any other host passes through unchanged.
     *
     * @param array{
     *     baseUrl?: ?string,
     *     apiKey?: ?string,
     *     orgSlug?: ?string,
     *     projectSlug?: ?string,
     *     defaultHeaders?: array<string, string>,
     *     expectedKeyRefs?: list<string>,
     *     allowInsecureHttp?: ?bool
     * } $opts
     * `allowInsecureHttp` opts in to plain http off loopback (default: the `K9O_ALLOW_INSECURE_HTTP` environment variable,
     * `1` or `true`); an explicit true or false wins. Left off, a plain-http base URL off loopback is refused. Credentials and
     * tokens then travel unencrypted; one warning per host is printed to standard error.
     * `expectedKeyRefs` is the list of cloud key identifiers your client crypto core may use (see `Crypto::keyRefMatches`).
     * @throws KError K9O_INVALID_BASE_URL on path/scheme/query/fragment violation, or plain http off loopback without the opt-in
     * @throws KError K9O_INVALID_FIELD_VALUE when `expectedKeyRefs` is empty or holds a blank, spaced or wildcard entry
     */
    public static function create(array $opts): self
    {
        Options::check($opts, ['baseUrl', 'apiKey', 'orgSlug', 'projectSlug', 'defaultHeaders', 'expectedKeyRefs', 'allowInsecureHttp'], 'K9oClient::create');
        if (isset($opts['baseUrl']) && !is_string($opts['baseUrl'])) {
            throw new KError(
                'K9O_INVALID_FIELD_VALUE',
                'K9oClient::create "baseUrl" must be a string when provided'
            );
        }
        $expected = array_key_exists('expectedKeyRefs', $opts) ? Crypto::checkExpectedKeyRefs($opts['expectedKeyRefs']) : null;
        $orgSlug = $opts['orgSlug'] ?? null;
        $resolved = UrlGrammar::resolveBaseUrl($opts['baseUrl'] ?? null, $orgSlug);
        InsecureHttp::assertSecureBaseUrl($resolved, $opts['allowInsecureHttp'] ?? null);
        $config = new HttpClientConfig(
            baseUrl: $resolved,
            apiKey: $opts['apiKey'] ?? null,
            orgSlug: $orgSlug,
            projectSlug: $opts['projectSlug'] ?? null,
            defaultHeaders: $opts['defaultHeaders'] ?? [],
            expectedKeyRefs: $expected,
            allowInsecureHttp: InsecureHttp::resolveOptIn($opts['allowInsecureHttp'] ?? null)
        );
        return new self($config);
    }

    public function from(string $collection): FromBuilder
    {
        return new FromBuilder($this->config, $collection);
    }

    /**
     * Run one read-only SQL statement; `data` is the list of rows. A list binds positionally to `$1, $2, ...`;
     * an array with string keys binds `:name` placeholders. `$limit` (1 to 10000, gateway default 1000) caps the rows;
     * `$timeoutSeconds` (gateway default 60) caps the run time. `meta->limit`, `meta->truncated` and, only when the
     * result was cut, `meta->truncatedBy` ("rows" or "bytes") say what the gateway applied.
     *
     * @param array<int|string, mixed>|null $params
     */
    public function query(string $sql, ?array $params = null, ?int $limit = null, ?int $timeoutSeconds = null): Envelope
    {
        return Query::run($this->config, $sql, $params, $limit, $timeoutSeconds);
    }

    /**
     * Full-text search over one text column of a collection, best matches first. Sugar over
     * `from($collection)->select()->textSearch($column, $q, ...)`; `$limit` and `$cursor` page the result.
     */
    public function search(
        string $collection,
        string $column,
        string $q,
        ?string $language = null,
        ?string $type = null,
        ?int $limit = null,
        ?string $cursor = null
    ): Envelope {
        return Query::search($this->config, $collection, $column, $q, $language, $type, $limit, $cursor);
    }

    public function baseUrl(): string
    {
        return $this->config->baseUrl;
    }
}
