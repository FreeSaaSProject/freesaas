<?php
declare(strict_types=1);

final class WebAnalyticsBiContrib
{
    /** @param mixed $payload @return mixed */
    public static function onDatasets($payload)
    {
        if (!is_array($payload) || !class_exists('BiDatasetCatalog', false)) {
            return is_array($payload) ? $payload : ['datasets' => []];
        }
        if (!WebAnalyticsRepository::ready()) {
            return $payload;
        }
        $list = is_array($payload['datasets'] ?? null) ? $payload['datasets'] : [];
        $day = ['period_field' => 'day', 'period_kind' => 'date_ymd', 'filters' => ['host' => 'host_id']];
        $list[] = BiDatasetCatalog::define('wa_daily', t('webanalytics.bi.daily'), 'base_webanalytics_daily', 'webanalytics', $day + [
            'fields' => [
                ['id' => 'host_id', 'col' => 'host_id', 'type' => 'int'],
                ['id' => 'day', 'col' => 'day', 'type' => 'string'],
                ['id' => 'pageviews', 'col' => 'pageviews', 'type' => 'int', 'agg' => true],
                ['id' => 'events', 'col' => 'events', 'type' => 'int', 'agg' => true],
                ['id' => 'uniques', 'col' => 'uniques', 'type' => 'int', 'agg' => true],
            ],
        ]);
        $list[] = BiDatasetCatalog::define('wa_pages', t('webanalytics.bi.pages'), 'base_webanalytics_pages', 'webanalytics', $day + [
            'fields' => [
                ['id' => 'host_id', 'col' => 'host_id', 'type' => 'int'],
                ['id' => 'day', 'col' => 'day', 'type' => 'string'],
                ['id' => 'path', 'col' => 'path', 'type' => 'string'],
                ['id' => 'hits', 'col' => 'hits', 'type' => 'int', 'agg' => true],
            ],
        ]);
        $list[] = BiDatasetCatalog::define('wa_countries', t('webanalytics.bi.countries'), 'base_webanalytics_countries', 'webanalytics', $day + [
            'fields' => [
                ['id' => 'host_id', 'col' => 'host_id', 'type' => 'int'],
                ['id' => 'day', 'col' => 'day', 'type' => 'string'],
                ['id' => 'country', 'col' => 'country', 'type' => 'string'],
                ['id' => 'hits', 'col' => 'hits', 'type' => 'int', 'agg' => true],
            ],
        ]);
        $list[] = BiDatasetCatalog::define('wa_sources', t('webanalytics.bi.sources'), 'base_webanalytics_sources', 'webanalytics', $day + [
            'fields' => [
                ['id' => 'host_id', 'col' => 'host_id', 'type' => 'int'],
                ['id' => 'day', 'col' => 'day', 'type' => 'string'],
                ['id' => 'channel', 'col' => 'channel', 'type' => 'string'],
                ['id' => 'referrer_host', 'col' => 'referrer_host', 'type' => 'string'],
                ['id' => 'hits', 'col' => 'hits', 'type' => 'int', 'agg' => true],
            ],
        ]);
        $list[] = BiDatasetCatalog::define('wa_utm', t('webanalytics.bi.utm'), 'base_webanalytics_utm', 'webanalytics', $day + [
            'fields' => [
                ['id' => 'host_id', 'col' => 'host_id', 'type' => 'int'],
                ['id' => 'day', 'col' => 'day', 'type' => 'string'],
                ['id' => 'source', 'col' => 'source', 'type' => 'string'],
                ['id' => 'medium', 'col' => 'medium', 'type' => 'string'],
                ['id' => 'campaign', 'col' => 'campaign', 'type' => 'string'],
                ['id' => 'content', 'col' => 'content', 'type' => 'string'],
                ['id' => 'term', 'col' => 'term', 'type' => 'string'],
                ['id' => 'hits', 'col' => 'hits', 'type' => 'int', 'agg' => true],
            ],
        ]);
        $list[] = BiDatasetCatalog::define('wa_tech', t('webanalytics.bi.tech'), 'base_webanalytics_tech', 'webanalytics', $day + [
            'fields' => [
                ['id' => 'host_id', 'col' => 'host_id', 'type' => 'int'],
                ['id' => 'day', 'col' => 'day', 'type' => 'string'],
                ['id' => 'device', 'col' => 'device', 'type' => 'string'],
                ['id' => 'browser', 'col' => 'browser', 'type' => 'string'],
                ['id' => 'os', 'col' => 'os', 'type' => 'string'],
                ['id' => 'hits', 'col' => 'hits', 'type' => 'int', 'agg' => true],
            ],
        ]);
        $list[] = BiDatasetCatalog::define('wa_events', t('webanalytics.bi.goals'), 'base_webanalytics_events', 'webanalytics', $day + [
            'fields' => [
                ['id' => 'host_id', 'col' => 'host_id', 'type' => 'int'],
                ['id' => 'day', 'col' => 'day', 'type' => 'string'],
                ['id' => 'goal', 'col' => 'goal', 'type' => 'string'],
                ['id' => 'hits', 'col' => 'hits', 'type' => 'int', 'agg' => true],
            ],
        ]);
        $payload['datasets'] = $list;
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onRecipes($payload)
    {
        if (!is_array($payload)) {
            return ['recipes' => []];
        }
        $list = is_array($payload['recipes'] ?? null) ? $payload['recipes'] : [];
        foreach (['webanalytics_overview', 'webanalytics_overview_uniques'] as $rid) {
            $path = base_path('modules/webanalytics/recipes/bi/' . $rid . '.json');
            if (!is_file($path)) {
                continue;
            }
            $raw = file_get_contents($path);
            $recipe = is_string($raw) ? json_decode($raw, true) : null;
            if (!is_array($recipe)) {
                continue;
            }
            $list[] = ['id' => $rid, 'module' => 'webanalytics', 'recipe' => self::localize($recipe)];
        }
        $payload['recipes'] = $list;
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onFilterOptions($payload)
    {
        if (!is_array($payload)) {
            return $payload;
        }
        $source = (string)($payload['source'] ?? '');
        if ($source !== 'webanalytics.hosts') {
            return $payload;
        }
        $opts = [];
        foreach (WebAnalyticsRepository::visibleHostOptions() as $id => $label) {
            $opts[] = ['id' => (int)$id, 'label' => $label];
        }
        $payload['options'] = $opts;
        return $payload;
    }

    /** @param mixed $node @return mixed */
    private static function localize($node)
    {
        if (!is_array($node)) {
            if (is_string($node) && str_starts_with($node, 'webanalytics.')) {
                return t($node);
            }
            return $node;
        }
        $out = [];
        foreach ($node as $k => $v) {
            $out[$k] = self::localize($v);
        }
        return $out;
    }
}
