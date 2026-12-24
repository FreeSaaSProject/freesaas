<?php
declare(strict_types=1);

final class WebAnalyticsAdvisor
{
    /** @param mixed $payload @return mixed */
    public static function collect($payload)
    {
        if (!is_array($payload)) {
            return $payload;
        }
        $items = is_array($payload['items'] ?? null) ? $payload['items'] : [];
        try {
            if (!WebAnalyticsRepository::ready()) {
                $payload['items'] = $items;
                return $payload;
            }
            if (WebAnalyticsRepository::trackingEnabledCount() === 0) {
                $items[] = [
                    'id' => 'webanalytics.no_tracking',
                    'owner' => 'webanalytics',
                    'severity' => 'info',
                    'title' => t('webanalytics.advisor.no_tracking.title'),
                    'detail' => t('webanalytics.advisor.no_tracking.detail'),
                    'why' => t('webanalytics.advisor.no_tracking.why'),
                    'risk' => t('webanalytics.advisor.no_tracking.risk'),
                    'href' => '/sites/hosts',
                ];
            }
            if (!WebAnalyticsGeoip::available()) {
                $items[] = [
                    'id' => 'webanalytics.no_geoip',
                    'owner' => 'webanalytics',
                    'severity' => 'warn',
                    'title' => t('webanalytics.advisor.no_geoip.title'),
                    'detail' => t('webanalytics.advisor.no_geoip.detail'),
                    'why' => t('webanalytics.advisor.no_geoip.why'),
                    'risk' => t('webanalytics.advisor.no_geoip.risk'),
                    'href' => '/webanalytics/settings',
                ];
            }
            if (WebAnalyticsRepository::uniquesEnabledCount() > 0) {
                $items[] = [
                    'id' => 'webanalytics.uniques_on',
                    'owner' => 'webanalytics',
                    'severity' => 'info',
                    'title' => t('webanalytics.advisor.uniques.title'),
                    'detail' => t('webanalytics.advisor.uniques.detail'),
                    'why' => t('webanalytics.advisor.uniques.why'),
                    'risk' => t('webanalytics.advisor.uniques.risk'),
                    'href' => '/webanalytics/settings',
                ];
            }
        } catch (Throwable $e) {
            error_log('[webanalytics advisor] ' . $e->getMessage());
        }
        $payload['items'] = $items;
        return $payload;
    }
}
