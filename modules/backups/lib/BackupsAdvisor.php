<?php
declare(strict_types=1);

/**
 * Advisor provider: backups reports its own protection state (EventBus advisor.collect / advisor.deep_steps).
 * Cheap checks run live; the host doctor (trigger probe, grants, disk) is a deep recalc step.
 */
final class BackupsAdvisor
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
            error_log('[backups advisor] ' . $e->getMessage());
        }
        $payload['items'] = $items;
        return $payload;
    }

    /**
     * @param mixed $payload
     * @return mixed
     */
    public static function deepSteps($payload)
    {
        if (!is_array($payload)) {
            return $payload;
        }
        $payload['steps'] = is_array($payload['steps'] ?? null) ? $payload['steps'] : [];
        $payload['steps'][] = [
            'id' => 'backups.doctor',
            'label' => t('backups.advisor.step_doctor'),
            'run' => [self::class, 'doctorStep'],
        ];
        return $payload;
    }

    /** Host readiness (BackupDoctor) → items; only while automatic backups are on. @return list<array<string,mixed>> */
    public static function doctorStep(): array
    {
        if (!BackupConfig::enabled()) {
            return [];
        }
        $out = [];
        $res = BackupDoctor::run();
        foreach ((array)($res['checks'] ?? []) as $c) {
            $st = (string)($c['status'] ?? '');
            if ($st !== 'fail' && $st !== 'warn') {
                continue;
            }
            $id = (string)($c['id'] ?? '');
            // Already reported by live items (stale/never, encryption) or by core (base_url).
            if ($id === '' || in_array($id, ['pipeline.last_success', 'pipeline.encrypt', 'app.base_url'], true)) {
                continue;
            }
            $label = t((string)($c['label_key'] ?? ''));
            $detail = trim((string)($c['detail'] ?? ''));
            $hint = trim((string)($c['hint'] ?? ''));
            $out[] = [
                'id' => 'backups.doctor:' . $id,
                'owner' => 'backups',
                'severity' => $st === 'fail' ? 'warn' : 'info',
                'title' => t('backups.advisor.doctor.title', ['check' => $label]),
                'detail' => trim($detail . ($hint !== '' ? ' — ' . $hint : '')),
                'why' => t('backups.advisor.doctor.why'),
                'risk' => t('backups.advisor.doctor.risk'),
                'href' => '/backups/check',
            ];
        }
        return $out;
    }

    /** @return list<array<string,mixed>> */
    private static function items(): array
    {
        $out = [];
        if (!BackupConfig::enabled()) {
            $out[] = [
                'id' => 'backups.disabled',
                'owner' => 'backups',
                'severity' => 'warn',
                'title' => t('backups.advisor.disabled.title'),
                'detail' => t('backups.advisor.disabled.detail'),
                'why' => t('backups.advisor.disabled.why'),
                'risk' => t('backups.advisor.disabled.risk'),
                'href' => '/backups/settings',
            ];
            return $out;
        }

        $ftp = BackupConfig::ftpConfig();
        $hasRemote = trim((string)$ftp['host']) !== '';
        if (!$hasRemote) {
            $out[] = [
                'id' => 'backups.no_remote',
                'owner' => 'backups',
                'severity' => 'warn',
                'title' => t('backups.advisor.no_remote.title'),
                'detail' => t('backups.advisor.no_remote.detail'),
                'why' => t('backups.advisor.no_remote.why'),
                'risk' => t('backups.advisor.no_remote.risk'),
                'href' => '/backups/settings',
            ];
        }

        if (BackupConfig::cdcEnabled() && BackupConfig::isIncrPaused()) {
            $out[] = [
                'id' => 'backups.incr_paused',
                'owner' => 'backups',
                'severity' => 'danger',
                'title' => t('backups.advisor.incr_paused.title'),
                'detail' => t('backups.advisor.incr_paused.detail', [
                    'reason' => t('backups.incr_pause.' . (BackupConfig::incrPausedReason() ?: 'repeated')),
                    'error' => mb_substr(BackupConfig::incrFailError(), 0, 160),
                    'count' => (string)BackupConfig::incrFailCount(),
                ]),
                'why' => t('backups.advisor.incr_paused.why'),
                'risk' => t('backups.advisor.incr_paused.risk'),
                'href' => '/backups',
            ];
        } elseif (BackupConfig::cdcEnabled() && BackupConfig::incrFailCount() >= 2) {
            $until = BackupConfig::incrCooldownUntil();
            $out[] = [
                'id' => 'backups.incr_cooldown',
                'owner' => 'backups',
                'severity' => 'warn',
                'title' => t('backups.advisor.incr_cooldown.title'),
                'detail' => t('backups.advisor.incr_cooldown.detail', [
                    'count' => (string)BackupConfig::incrFailCount(),
                    'until' => $until > 0 ? date('Y-m-d H:i', $until) : '—',
                    'error' => mb_substr(BackupConfig::incrFailError(), 0, 120),
                ]),
                'why' => t('backups.advisor.incr_cooldown.why'),
                'risk' => t('backups.advisor.incr_cooldown.risk'),
                'href' => '/backups',
            ];
        }

        if (BackupRepository::tableReady()) {
            $last = BackupRepository::findLast();
            $okRun = BackupRepository::findLastSuccess();
            if ($last !== null && (string)($last['status'] ?? '') === 'error') {
                $out[] = [
                    'id' => 'backups.last_failed',
                    'owner' => 'backups',
                    'severity' => 'danger',
                    'title' => t('backups.advisor.failed.title'),
                    'detail' => mb_substr((string)($last['error'] ?? ''), 0, 200),
                    'why' => t('backups.advisor.failed.why'),
                    'risk' => t('backups.advisor.failed.risk'),
                    'href' => '/backups',
                ];
            } elseif ($okRun === null) {
                $out[] = [
                    'id' => 'backups.never',
                    'owner' => 'backups',
                    'severity' => 'warn',
                    'title' => t('backups.advisor.never.title'),
                    'detail' => t('backups.advisor.never.detail'),
                    'why' => t('backups.advisor.never.why'),
                    'risk' => t('backups.advisor.never.risk'),
                    'href' => '/backups',
                ];
            } elseif (BackupNotify::isStale()) {
                $out[] = [
                    'id' => 'backups.stale',
                    'owner' => 'backups',
                    'severity' => 'warn',
                    'title' => t('backups.advisor.stale.title', ['hours' => (string)BackupConfig::notifyStaleHours()]),
                    'detail' => t('backups.advisor.stale.detail'),
                    'why' => t('backups.advisor.stale.why'),
                    'risk' => t('backups.advisor.stale.risk'),
                    'href' => '/backups',
                ];
            } else {
                $ts = (int)($okRun['finished_at'] ?: $okRun['started_at']);
                $out[] = [
                    'id' => 'backups.ok',
                    'owner' => 'backups',
                    'severity' => 'ok',
                    'title' => t('backups.advisor.ok.title', ['when' => date('Y-m-d H:i', $ts)]),
                    'href' => '/backups',
                ];
            }
        }

        if (BackupConfig::encryptEnabled() && BackupConfig::passphrase() === '') {
            $out[] = [
                'id' => 'backups.passphrase_missing',
                'owner' => 'backups',
                'severity' => 'danger',
                'title' => t('backups.advisor.passphrase_missing.title'),
                'detail' => t('backups.advisor.passphrase_missing.detail'),
                'why' => t('backups.advisor.passphrase_missing.why'),
                'risk' => t('backups.advisor.passphrase_missing.risk'),
                'href' => '/backups/settings',
            ];
        } elseif ($hasRemote && !BackupConfig::encryptEnabled()) {
            $out[] = [
                'id' => 'backups.no_encrypt',
                'owner' => 'backups',
                'severity' => 'info',
                'title' => t('backups.advisor.no_encrypt.title'),
                'detail' => t('backups.advisor.no_encrypt.detail'),
                'why' => t('backups.advisor.no_encrypt.why'),
                'risk' => t('backups.advisor.no_encrypt.risk'),
                'href' => '/backups/settings',
            ];
        }

        if ($hasRemote && StandbyMode::mode() === '' && !BackupConfig::replicaEnabled()) {
            $out[] = [
                'id' => 'backups.no_standby',
                'owner' => 'backups',
                'severity' => 'info',
                'title' => t('backups.advisor.no_standby.title'),
                'detail' => t('backups.advisor.no_standby.detail'),
                'why' => t('backups.advisor.no_standby.why'),
                'risk' => t('backups.advisor.no_standby.risk'),
                'href' => '/backups/replica',
            ];
        }

        if ($hasRemote && !BackupConfig::cdcEnabled()) {
            $out[] = [
                'id' => 'backups.no_cdc',
                'owner' => 'backups',
                'severity' => 'info',
                'title' => t('backups.advisor.no_cdc.title'),
                'detail' => t('backups.advisor.no_cdc.detail'),
                'why' => t('backups.advisor.no_cdc.why'),
                'risk' => t('backups.advisor.no_cdc.risk'),
                'href' => '/backups/settings',
            ];
        }

        if (!BackupConfig::notifyOnFail() || (!BackupConfig::notifyUi() && !BackupConfig::notifyBots())) {
            $out[] = [
                'id' => 'backups.no_notify',
                'owner' => 'backups',
                'severity' => 'info',
                'title' => t('backups.advisor.no_notify.title'),
                'detail' => t('backups.advisor.no_notify.detail'),
                'why' => t('backups.advisor.no_notify.why'),
                'risk' => t('backups.advisor.no_notify.risk'),
                'href' => '/backups/settings',
            ];
        }
        return $out;
    }
}
