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
 * client->studio->dashboards->*. CRUD + pin/unpin. Surfaces K9O_DASHBOARD_* codes via the KError wire mapping.
 * A dashboard takes `name`, `description`, `status`, `layoutGrid`, `widgets`, `filterConfig` and `rbacBinding`; a widget
 * `id`, `widgetType`, `title`, `config` and `dataSource` (`mode` plus its keys, sent as given). The SDK sends them under
 * the gateway's names; any other key, `widget_type` and `data_source` included, is refused.
 */
final class Dashboards
{
    public function __construct(private readonly HttpClientConfig $config) {}

    /**
     * GET /@<slug>/dashboards — filters: `status`, `pinnedOnly` (bool); pages with `limit` / `cursor`.
     *
     * @param array{status?: string, pinnedOnly?: bool, limit?: int, cursor?: string} $filters
     */
    public function list(array $filters = []): Envelope
    {
        $slug = Studio::requireProjectSlug($this->config, 'studio.dashboards');
        $q = [];
        foreach ($filters as $k => $v) {
            if (!in_array($k, ['status', 'pinnedOnly', 'limit', 'cursor'], true)) {
                throw new KError('K9O_INVALID_FIELD_VALUE', sprintf('unknown dashboards filter "%s"', (string) $k),
                    ['field' => (string) $k, 'reason' => 'unknown_option']);
            }
            if ($v === null) continue;
            if ($k === 'pinnedOnly') $q['pinned_only'] = $v ? 'true' : 'false';
            else $q[$k] = (string) $v;
        }
        return HttpTransport::request($this->config, 'GET',
            UrlGrammar::projectPath($slug, 'dashboards'), null, $q);
    }

    /**
     * @param array<string, mixed> $dashboard
     */
    public function create(array $dashboard): Envelope
    {
        $slug = Studio::requireProjectSlug($this->config, 'studio.dashboards');
        return HttpTransport::request($this->config, 'POST',
            UrlGrammar::projectPath($slug, 'dashboards'), self::wireBody($dashboard));
    }

    public function read(string $dashboardId): Envelope
    {
        $slug = Studio::requireProjectSlug($this->config, 'studio.dashboards');
        return HttpTransport::request($this->config, 'GET',
            UrlGrammar::projectPath($slug, 'dashboards/' . rawurlencode($dashboardId)));
    }

    /**
     * @param array<string, mixed> $updates
     */
    public function update(string $dashboardId, array $updates): Envelope
    {
        $slug = Studio::requireProjectSlug($this->config, 'studio.dashboards');
        return HttpTransport::request($this->config, 'PATCH',
            UrlGrammar::projectPath($slug, 'dashboards/' . rawurlencode($dashboardId)), self::wireBody($updates));
    }

    public function delete(string $dashboardId): Envelope
    {
        $slug = Studio::requireProjectSlug($this->config, 'studio.dashboards');
        return HttpTransport::request($this->config, 'DELETE',
            UrlGrammar::projectPath($slug, 'dashboards/' . rawurlencode($dashboardId)));
    }

    public function pin(string $dashboardId): Envelope
    {
        $slug = Studio::requireProjectSlug($this->config, 'studio.dashboards');
        return HttpTransport::request($this->config, 'POST',
            UrlGrammar::projectPath($slug, 'dashboards/' . rawurlencode($dashboardId) . '/pin'));
    }

    public function unpin(string $dashboardId): Envelope
    {
        $slug = Studio::requireProjectSlug($this->config, 'studio.dashboards');
        return HttpTransport::request($this->config, 'POST',
            UrlGrammar::projectPath($slug, 'dashboards/' . rawurlencode($dashboardId) . '/unpin'));
    }

    private const FIELDS = [
        'name' => 'name', 'description' => 'description', 'status' => 'status', 'layoutGrid' => 'layout_grid',
        'widgets' => 'widgets', 'filterConfig' => 'filter_config', 'rbacBinding' => 'rbac_binding',
    ];

    private const WIDGET_FIELDS = [
        'id' => 'id', 'widgetType' => 'widget_type', 'title' => 'title', 'dataSource' => 'data_source', 'config' => 'config',
    ];

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>|\stdClass
     */
    private static function wireBody(array $body): array|\stdClass
    {
        $wire = Options::wire($body, self::FIELDS, 'dashboard');
        if (isset($wire['widgets']) && is_array($wire['widgets'])) {
            foreach ($wire['widgets'] as $i => $widget) {
                if (!is_array($widget)) {
                    continue;
                }
                foreach (['widget_type', 'data_source'] as $old) {
                    if (array_key_exists($old, $widget)) {
                        throw new KError('K9O_INVALID_FIELD_VALUE', sprintf('widgets[%s].%s is not accepted: use widgetType or dataSource', $i, $old),
                            ['field' => $old, 'reason' => 'unknown_option']);
                    }
                }
                $wire['widgets'][$i] = Options::wire($widget, self::WIDGET_FIELDS, "widgets[$i]");
            }
        }
        return $wire === [] ? new \stdClass() : $wire;
    }
}
