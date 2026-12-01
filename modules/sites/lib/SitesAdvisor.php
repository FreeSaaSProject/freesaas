<?php
declare(strict_types=1);

/** Advisor provider: sites turns its own storefront diagnosis (SitesDiagnose) into recommendations. */
final class SitesAdvisor
{
    /**
     * @param mixed $payload
     * @return mixed
     */
    public static function collect($payload)
    {
        if (!is_array($payload)) {
            return $payload;
        }
        $items = is_array($payload['items'] ?? null) ? $payload['items'] : [];
        try {
            foreach (self::items() as $it) {
                $items[] = $it;
            }
        } catch (Throwable $e) {
            error_log('[sites advisor] ' . $e->getMessage());
        }
        $payload['items'] = $items;
        return $payload;
    }

    /** @return list<array<string,mixed>> */
    private static function items(): array
    {
        $out = [];
        $rep = SitesDiagnose::report();
        foreach ((array)($rep['issues'] ?? []) as $iss) {
            $code = preg_replace('/[^a-z0-9_]/i', '_', (string)($iss['code'] ?? ''));
            if ($code === '') {
                continue;
            }
            $mod = (string)($iss['module'] ?? '');
            $suffix = '';
            if ($mod !== '') {
                $suffix = ':' . preg_replace('/[^a-z0-9_]/i', '_', $mod);
            } elseif (isset($iss['host_id'])) {
                $suffix = ':' . (int)$iss['host_id'];
            }
            $texts = self::texts($code, $mod);
            $msg = (string)($iss['message'] ?? $code);
            $out[] = [
                'id' => 'sites.' . $code . $suffix,
                'owner' => 'sites',
                'severity' => (string)($iss['level'] ?? '') === 'fail' ? 'danger' : ($code === 'no_hosts' ? 'info' : 'warn'),
                'title' => $texts['title'] ?? $msg,
                'detail' => isset($texts['title']) ? $msg : '',
                'why' => $texts['why'] ?? t('sites.advisor.generic.why'),
                'risk' => $texts['risk'] ?? t('sites.advisor.generic.risk'),
                'href' => '/sites/hosts',
            ];
        }
        if ($out === [] && (int)($rep['hosts_total'] ?? 0) > 0) {
            $out[] = [
                'id' => 'sites.ok',
                'owner' => 'sites',
                'severity' => 'ok',
                'title' => t('sites.advisor.ok.title', ['n' => (string)(int)$rep['hosts_total']]),
                'href' => '/sites/hosts',
            ];
        }
        foreach ((array)($rep['hosts'] ?? []) as $h) {
            if (!empty($h['enabled']) && trim((string)($h['name'] ?? '')) === '') {
                $out[] = [
                    'id' => 'sites.host_profile:' . (int)$h['id'],
                    'owner' => 'sites',
                    'severity' => 'info',
                    'title' => t('sites.advisor.host_profile.title', ['host' => (string)$h['host']]),
                    'detail' => t('sites.advisor.host_profile.detail'),
                    'why' => t('sites.advisor.host_profile.why'),
                    'risk' => t('sites.advisor.host_profile.risk'),
                    'href' => '/sites/hosts',
                ];
            }
        }
        return $out;
    }

    /** @return array{title?:string,why?:string,risk?:string} */
    private static function texts(string $code, string $module): array
    {
        switch ($code) {
            case 'hosts_table_missing':
                return ['title' => t('sites.advisor.hosts_table_missing.title'), 'why' => t('sites.advisor.hosts_table_missing.why'), 'risk' => t('sites.advisor.hosts_table_missing.risk')];
            case 'no_hosts':
                return ['title' => t('sites.advisor.no_hosts.title'), 'why' => t('sites.advisor.no_hosts.why'), 'risk' => t('sites.advisor.no_hosts.risk')];
            case 'theme_missing':
                return ['title' => t('sites.advisor.theme_missing.title'), 'why' => t('sites.advisor.theme_missing.why'), 'risk' => t('sites.advisor.theme_missing.risk')];
            case 'booking_not_active':
                return ['title' => t('sites.advisor.booking_not_active.title'), 'why' => t('sites.advisor.booking_not_active.why'), 'risk' => t('sites.advisor.booking_not_active.risk')];
            case 'no_bookable_services':
                return ['title' => t('sites.advisor.no_bookable_services.title'), 'why' => t('sites.advisor.no_bookable_services.why'), 'risk' => t('sites.advisor.no_bookable_services.risk')];
            case 'soft_dep_off':
                return ['title' => t('sites.advisor.soft_dep_off.title', ['module' => $module]), 'why' => t('sites.advisor.soft_dep_off.why', ['module' => $module]), 'risk' => t('sites.advisor.soft_dep_off.risk')];
        }
        return [];
    }
}
