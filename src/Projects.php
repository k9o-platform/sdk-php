<?php

declare(strict_types=1);

namespace K9o;

/**
 * Project lifecycle namespace.
 *
 * All four operations are org-plane: the client needs an org context (an `orgSlug` or a bearer token that carries
 * one). Option keys are camelCase and are sent under the gateway's snake_case names; any other key is refused.
 */
final class Projects
{
    private const CREATE_FIELDS = [
        'slug' => 'slug', 'region' => 'region',
        'defaultProjectRegion' => 'default_project_region', 'custodyMode' => 'custody_mode',
        'processingContexts' => 'processing_contexts', 'execSeamConfined' => 'exec_seam_confined',
        'showroomVertical' => 'showroom_vertical', 'persona' => 'persona', 'showroomLocale' => 'showroom_locale',
        'idempotencyKey' => 'idempotency_key',
    ];

    private const LOCALE_FIELDS = ['code' => 'code', 'currency' => 'currency', 'moneyScale' => 'money_scale'];

    private const UPDATE_FIELDS = [
        'slug' => 'slug', 'displayName' => 'display_name', 'description' => 'description', 'region' => 'region',
        'processingContexts' => 'processing_contexts',
    ];

    /** `$client->projects->mode->get()`: whether the project is test or live. Read-only; see ProjectMode. */
    public readonly ProjectMode $mode;

    public function __construct(private readonly HttpClientConfig $config)
    {
        $this->mode = new ProjectMode($config);
    }

    /** GET /projects */
    public function list(): Envelope
    {
        return HttpTransport::request($this->config, 'GET', UrlGrammar::orgPath('projects'));
    }

    /**
     * POST /projects. `$displayName` is required (1 to 128 characters); the gateway derives a slug from it when
     * `slug` is omitted. `custodyMode` is one of PLATFORM_MANAGED, SKR, BYOK, HYOK. `idempotencyKey` makes a
     * retried create return the first result instead of a second project.
     *
     * @param array{slug?: string, region?: string, defaultProjectRegion?: string,
     *     custodyMode?: string, processingContexts?: list<string>, execSeamConfined?: bool,
     *     showroomVertical?: string, persona?: string, showroomLocale?: array{code: string, currency: string, moneyScale: int},
     *     idempotencyKey?: string} $opts
     * @throws KError K9O_INVALID_FIELD_VALUE on an unknown option or a malformed slug
     */
    public function create(string $displayName, array $opts = []): Envelope
    {
        $body = ['display_name' => $displayName] + self::wire($opts, self::CREATE_FIELDS, 'projects.create', false);
        if (isset($body['showroom_locale']) && is_array($body['showroom_locale'])) {
            $body['showroom_locale'] = Options::wire($body['showroom_locale'], self::LOCALE_FIELDS, 'showroomLocale');
        }
        if (isset($opts['slug'])) {
            UrlGrammar::validateSlug((string) $opts['slug'], 'project');
        }
        return HttpTransport::request($this->config, 'POST', UrlGrammar::orgPath('projects'), $body);
    }

    /** GET /projects/<slug> */
    public function get(string $slug): Envelope
    {
        UrlGrammar::validateSlug($slug, 'project');
        return HttpTransport::request($this->config, 'GET', UrlGrammar::orgPath('projects/' . $slug));
    }

    /**
     * PATCH /projects/<slug>. Pass only the fields to change; an explicit null is sent as null (for `description`
     * that clears it).
     *
     * @param array{slug?: string, displayName?: string, description?: ?string, region?: string,
     *     processingContexts?: list<string>} $fields
     */
    public function update(string $slug, array $fields): Envelope
    {
        UrlGrammar::validateSlug($slug, 'project');
        $patch = self::wire($fields, self::UPDATE_FIELDS, 'projects.update', true);
        return HttpTransport::request($this->config, 'PATCH', UrlGrammar::orgPath('projects/' . $slug), $patch === [] ? new \stdClass() : $patch);
    }

    /**
     * @param array<string, mixed> $opts
     * @param array<string, string> $map
     * @return array<string, mixed>
     */
    private static function wire(array $opts, array $map, string $surface, bool $keepNull): array
    {
        $out = [];
        foreach ($opts as $k => $v) {
            if (!is_string($k) || !isset($map[$k])) {
                throw new KError('K9O_INVALID_FIELD_VALUE', sprintf('unknown %s option "%s"', $surface, (string) $k),
                    ['field' => (string) $k, 'reason' => 'unknown_option']);
            }
            if ($v !== null || $keepNull) {
                $out[$map[$k]] = $v;
            }
        }
        return $out;
    }
}
