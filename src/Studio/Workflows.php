<?php

declare(strict_types=1);

namespace K9o\Studio;

use K9o\Envelope;
use K9o\HttpClientConfig;
use K9o\HttpTransport;
use K9o\KError;
use K9o\Options;
use K9o\Studio;
use K9o\UrlGrammar;

/**
 * client->studio->workflows->*. CRUD + manual trigger + runs sub-namespace. Surfaces K9O_WORKFLOW_* error codes via
 * the KError wire mapping (open code-space; narrow on $e->code).
 */
final class Workflows
{
    public readonly WorkflowRuns $runs;

    public function __construct(private readonly HttpClientConfig $config)
    {
        $this->runs = new WorkflowRuns($config);
    }

    /**
     * GET /@<slug>/workflows — the route filters by `status` and pages with `limit` / `cursor`.
     *
     * @param array{status?: string, limit?: int, cursor?: string} $filters
     */
    public function list(array $filters = []): Envelope
    {
        $slug = Studio::requireProjectSlug($this->config, 'studio.workflows');
        $q = [];
        foreach ($filters as $k => $v) {
            if (!in_array($k, ['status', 'limit', 'cursor'], true)) {
                throw new KError('K9O_INVALID_FIELD_VALUE', sprintf('unknown workflows filter "%s"', (string) $k),
                    ['field' => (string) $k, 'reason' => 'unknown_option']);
            }
            if ($v !== null) $q[$k] = (string) $v;
        }
        return HttpTransport::request($this->config, 'GET',
            UrlGrammar::projectPath($slug, 'workflows'), null, $q);
    }

    /**
     * POST /@<slug>/workflows. `$workflow` takes 'name', 'triggerType', 'triggerConfig',
     * 'actions' (each `['index', 'actionType', 'config', 'retry'?, 'condition'?, 'parallel'?]`; a `branch` step's
     * config takes `trueBranch` and `falseBranch`), optional 'description', 'status', 'rbacBinding'.
     *
     * @param array<string, mixed> $workflow
     */
    public function create(array $workflow): Envelope
    {
        $slug = Studio::requireProjectSlug($this->config, 'studio.workflows');
        return HttpTransport::request($this->config, 'POST',
            UrlGrammar::projectPath($slug, 'workflows'), self::wireBody($workflow));
    }

    public function read(string $workflowId): Envelope
    {
        $slug = Studio::requireProjectSlug($this->config, 'studio.workflows');
        return HttpTransport::request($this->config, 'GET',
            UrlGrammar::projectPath($slug, 'workflows/' . rawurlencode($workflowId)));
    }

    /**
     * @param array<string, mixed> $updates
     */
    public function update(string $workflowId, array $updates): Envelope
    {
        $slug = Studio::requireProjectSlug($this->config, 'studio.workflows');
        return HttpTransport::request($this->config, 'PATCH',
            UrlGrammar::projectPath($slug, 'workflows/' . rawurlencode($workflowId)), self::wireBody($updates));
    }

    public function delete(string $workflowId): Envelope
    {
        $slug = Studio::requireProjectSlug($this->config, 'studio.workflows');
        return HttpTransport::request($this->config, 'DELETE',
            UrlGrammar::projectPath($slug, 'workflows/' . rawurlencode($workflowId)));
    }

    /**
     * Manual-trigger a run (manual workflows only): POST /@<slug>/workflows/<id>/runs { trigger_context }.
     *
     * @param array<string, mixed> $triggerContext
     */
    public function trigger(string $workflowId, array $triggerContext = []): Envelope
    {
        $slug = Studio::requireProjectSlug($this->config, 'studio.workflows');
        return HttpTransport::request($this->config, 'POST',
            UrlGrammar::projectPath($slug, 'workflows/' . rawurlencode($workflowId) . '/runs'),
            ['trigger_context' => $triggerContext === [] ? new \stdClass() : $triggerContext]);
    }

    private const FIELDS = [
        'name' => 'name', 'description' => 'description', 'status' => 'status', 'triggerType' => 'trigger_type',
        'triggerConfig' => 'trigger_config', 'actions' => 'actions', 'rbacBinding' => 'rbac_binding',
    ];

    /**
     * The body under the gateway's names. `triggerConfig`, a step's `config` and `condition` are the gateway's own
     * spelling and are sent as given (a `branch` step's nested steps are converted).
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>|\stdClass
     */
    private static function wireBody(array $body): array|\stdClass
    {
        $wire = Options::wire($body, self::FIELDS, 'workflow');
        if (isset($wire['actions']) && is_array($wire['actions'])) {
            $wire['actions'] = self::wireSteps($wire['actions']);
        }
        return $wire === [] ? new \stdClass() : $wire;
    }

    /**
     * @param array<mixed> $steps
     * @return array<mixed>
     */
    private static function wireSteps(array $steps): array
    {
        foreach ($steps as $i => $step) {
            if (!is_array($step)) {
                continue;
            }
            Options::check($step, ['index', 'actionType', 'config', 'retry', 'condition', 'parallel'], "actions[$i]");
            $wire = [];
            foreach ($step as $k => $v) {
                $wire[$k === 'actionType' ? 'action_type' : $k] = $v;
            }
            if (isset($step['retry']) && is_array($step['retry'])) {
                $wire['retry'] = Options::wire($step['retry'], ['maxAttempts' => 'max_attempts', 'backoffStrategy' => 'backoff_strategy'], "actions[$i].retry");
            }
            if (($step['actionType'] ?? null) === 'branch' && is_array($step['config'] ?? null)) {
                $config = [];
                foreach ($step['config'] as $k => $v) {
                    if ($k === 'true_branch' || $k === 'false_branch') {
                        throw new KError('K9O_INVALID_FIELD_VALUE', sprintf('actions[%s].config.%s is not accepted: use trueBranch or falseBranch', $i, $k),
                            ['field' => $k, 'reason' => 'unknown_option']);
                    }
                    $name = ['trueBranch' => 'true_branch', 'falseBranch' => 'false_branch'][$k] ?? $k;
                    $config[$name] = $name !== $k && is_array($v) ? self::wireSteps($v) : $v;
                }
                $wire['config'] = $config;
            }
            $steps[$i] = $wire;
        }
        return $steps;
    }
}
