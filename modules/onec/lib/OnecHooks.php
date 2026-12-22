<?php
declare(strict_types=1);

/** Answers to platform hooks of the 1C hub: security access overview and advisor. Metadata only, never a credential. */
final class OnecHooks
{
    /**
     * `security.access.collect`: which 1C bases the instance can read and how.
     *
     * @param mixed $payload
     * @return mixed
     */
    public static function onAccessCollect($payload)
    {
        if (!is_array($payload) || !OnecConnectionsRepository::tableReady()) {
            return $payload;
        }
        $rows = [];
        foreach (array_slice(OnecConnectionsRepository::all(), 0, 100) as $c) {
            $rows[] = [
                (string)$c['name'],
                (string)$c['config_id'] !== '' ? (string)$c['config_id'] : '—',
                (string)$c['transport'],
                !empty($c['has_password']) ? t('onec.security_access.password_set') : t('onec.security_access.password_none'),
                !empty($c['allow_private']) ? t('onec.security_access.lan_yes') : t('onec.security_access.lan_no'),
                !empty($c['enabled']) ? t('onec.security_access.on') : t('onec.off'),
                (int)$c['last_run_at'] > 0 ? date('Y-m-d H:i', (int)$c['last_run_at']) : '—',
            ];
        }
        $payload['sections'][] = [
            'id' => 'onec.connections',
            'owner' => 'onec',
            'title' => t('onec.security_access.title'),
            'columns' => [
                t('onec.col.connection'), t('onec.col.config'), t('onec.f.transport'), t('onec.f.password'),
                t('onec.security_access.col_lan'), t('onec.security_access.col_state'), t('onec.col.last_run'),
            ],
            'rows' => $rows,
            'note' => t('onec.security_access.note'),
        ];

        return $payload;
    }

    /**
     * `advisor.collect`: a connection whose last run failed.
     *
     * @param mixed $payload
     * @return mixed
     */
    public static function onAdvisor($payload)
    {
        if (!is_array($payload) || !OnecConnectionsRepository::tableReady()) {
            return $payload;
        }
        $items = is_array($payload['items'] ?? null) ? $payload['items'] : [];
        try {
            foreach (OnecConnectionsRepository::all() as $c) {
                if (empty($c['enabled']) || (string)$c['config_id'] === '') {
                    continue;
                }
                $last = OnecStateRepository::runs((int)$c['id'], 1)[0] ?? null;
                if ($last !== null && $last['status'] === 'error' && (int)$last['dry_run'] === 0) {
                    $items[] = [
                        'id' => 'onec.run_failed.' . (int)$c['id'],
                        'owner' => 'onec',
                        'severity' => 'warn',
                        'title' => t('onec.advisor.failed.title', ['name' => (string)$c['name']]),
                        'detail' => t('onec.advisor.failed.detail'),
                        'why' => t('onec.advisor.failed.why'),
                        'risk' => t('onec.advisor.failed.risk'),
                        'href' => '/onec/runs?connection_id=' . (int)$c['id'],
                    ];
                }
                if (!empty($c['allow_private']) && !OnecSync::lanAllowed($c)) {
                    $items[] = [
                        'id' => 'onec.lan_blocked.' . (int)$c['id'],
                        'owner' => 'onec',
                        'severity' => 'info',
                        'title' => t('onec.advisor.lan.title', ['name' => (string)$c['name']]),
                        'detail' => t('onec.lan_blocked'),
                        'why' => t('onec.advisor.lan.why'),
                        'risk' => t('onec.advisor.lan.risk'),
                        'href' => '/onec/connection?id=' . (int)$c['id'],
                    ];
                }
            }
        } catch (Throwable $e) {
            error_log('[onec advisor] ' . $e->getMessage());
        }
        $payload['items'] = $items;

        return $payload;
    }
}
