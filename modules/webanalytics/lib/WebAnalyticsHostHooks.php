<?php
declare(strict_types=1);

final class WebAnalyticsHostHooks
{
    /** @param mixed $payload @return mixed */
    public static function onSections($payload)
    {
        if (!is_array($payload)) {
            return $payload;
        }
        $row = is_array($payload['row'] ?? null) ? $payload['row'] : [];
        $id = (int)($row['id'] ?? 0);
        if ($id < 1 || !WebAnalyticsRepository::ready()) {
            return $payload;
        }
        $bind = WebAnalyticsRepository::ensureBinding($id);
        $can = !empty($payload['can_edit']) && (Auth::can('webanalytics.admin') || Auth::capability('SUPERADMIN_ACCESS'));
        $html = '<fieldset><legend>' . e(t('webanalytics.host.legend')) . '</legend>';
        $html .= '<p class="muted">' . e(t('webanalytics.host.hint')) . '</p>';
        $html .= '<label class="check"><input type="checkbox" name="wa_tracking" value="1"'
            . (!empty($bind['tracking_enabled']) ? ' checked' : '')
            . ($can ? '' : ' disabled') . '> ' . e(t('webanalytics.host.tracking')) . '</label>';
        $html .= '<label>' . e(t('webanalytics.host.timezone'))
            . '<input name="wa_timezone" maxlength="64" value="' . e((string)$bind['timezone']) . '"'
            . ($can ? '' : ' disabled') . '></label>';
        $html .= '<p>' . e(t('webanalytics.host.site_key')) . ': <code>' . e((string)$bind['site_key']) . '</code></p>';
        $snippet = self::snippet((string)$bind['site_key']);
        $html .= '<label>' . e(t('webanalytics.host.snippet'))
            . '<textarea rows="3" readonly>' . e($snippet) . '</textarea></label>';
        $html .= '<label class="check"><input type="checkbox" name="wa_uniques" value="1"'
            . (!empty($bind['uniques_enabled']) ? ' checked' : '')
            . ($can ? '' : ' disabled') . '> ' . e(t('webanalytics.host.uniques')) . '</label>';
        $html .= '<p class="flash flash-warn">' . e(t('webanalytics.uniques.warning')) . '</p>';
        $html .= '<label class="check"><input type="checkbox" name="wa_uniques_confirm" value="1"'
            . ($can ? '' : ' disabled') . '> ' . e(t('webanalytics.uniques.confirm')) . '</label>';
        $html .= '<label class="check"><input type="checkbox" name="wa_purge_uniques" value="1"'
            . ($can ? '' : ' disabled') . '> ' . e(t('webanalytics.uniques.purge')) . '</label>';
        $html .= '<p><a href="/webanalytics/goals?host_id=' . $id . '">' . e(t('webanalytics.menu.goals')) . '</a></p>';
        $html .= '</fieldset>';
        $payload['html'] = (string)($payload['html'] ?? '') . $html;
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onSave($payload)
    {
        if (!is_array($payload)) {
            return $payload;
        }
        $id = (int)($payload['id'] ?? 0);
        if (!empty($payload['is_new'])) {
            return $payload;
        }
        if ($id < 1 || !WebAnalyticsRepository::ready()) {
            return $payload;
        }
        if (!Auth::can('webanalytics.admin') && !Auth::capability('SUPERADMIN_ACCESS')) {
            return $payload;
        }
        $post = is_array($payload['post'] ?? null) ? $payload['post'] : [];
        WebAnalyticsRepository::saveBinding($id, [
            'timezone' => (string)($post['wa_timezone'] ?? ''),
            'tracking_enabled' => !empty($post['wa_tracking']),
            'uniques_enabled' => !empty($post['wa_uniques']),
            'uniques_confirm' => !empty($post['wa_uniques_confirm']) || (!empty($post['wa_uniques']) && self::alreadyOn($id)),
            'purge_uniques' => !empty($post['wa_purge_uniques']),
        ]);
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onPageInject($payload)
    {
        if (!is_array($payload) || !WebAnalyticsRepository::ready()) {
            return is_array($payload) ? $payload : [];
        }
        if (!class_exists('SitesHostContext', false)) {
            return $payload;
        }
        $cur = SitesHostContext::current();
        if (!SiteHostsRepository::isStorefrontRow($cur)) {
            return $payload;
        }
        $id = (int)($cur['id'] ?? 0);
        $bind = WebAnalyticsRepository::hostBinding($id);
        if ($bind === null || (int)$bind['tracking_enabled'] !== 1) {
            return $payload;
        }
        $src = '/webanalytics/t.js';
        $payload['body_end'] = (string)($payload['body_end'] ?? '')
            . '<script src="' . e($src) . '" data-key="' . e((string)$bind['site_key'])
            . '" data-endpoint="/webanalytics/collect" defer></script>';
        return $payload;
    }

    public static function snippet(string $key): string
    {
        return '<script src="' . WebAnalyticsConfig::trackerUrl() . '" data-key="' . $key
            . '" data-endpoint="' . WebAnalyticsConfig::collectUrl() . '" defer></script>';
    }

    private static function alreadyOn(int $hostId): bool
    {
        $b = WebAnalyticsRepository::hostBinding($hostId);
        return $b !== null && (int)$b['uniques_enabled'] === 1;
    }
}
