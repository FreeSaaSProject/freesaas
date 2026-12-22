<?php
declare(strict_types=1);

/**
 * Configuration audit: reads settings, file modes, counts and platform health, never the content of any data.
 * Result is a flat list of checks (id, area, status ok|warn|fail|info, message, fix) plus a summary, optionally
 * judged against a deployment profile (see SecurityProfiles). Same result feeds the UI, the CLI and the report.
 *
 * Messages are translated when the audit runs (the audit is produced for a reader, not stored).
 * "ok" is not a certificate: the audit only sees what this installation can see about itself.
 */
final class SecurityAudit
{
    /** Platform health checks that matter for security (Health ids). */
    private const HEALTH_IDS = [
        'platform.secret_files', 'platform.secrets', 'platform.update_trust',
        'platform.agent_token', 'platform.salts', 'platform.setup_key',
    ];

    /**
     * @return array{generated_at:string,instance:string,profile:string,applied_profile:string,summary:array{ok:int,warn:int,fail:int,info:int},verdict:string,checks:list<array<string,mixed>>}
     */
    public static function run(?string $profileId = null): array
    {
        $applied = SecurityProfiles::current();
        $profileId = $profileId === null || $profileId === '' ? $applied : $profileId;
        $profile = SecurityProfiles::get($profileId) ?? SecurityProfiles::get(SecurityProfiles::DEFAULT);
        $profileId = (string)($profile['id'] ?? SecurityProfiles::DEFAULT);

        $checks = [];
        $add = static function (string $id, string $area, string $status, string $message, string $fix = '', array $meta = []) use (&$checks): void {
            $row = ['id' => $id, 'area' => $area, 'status' => $status, 'message' => $message, 'fix' => $fix, 'required' => false];
            if ($meta !== []) {
                $row['meta'] = $meta;
            }
            $checks[] = $row;
        };

        self::platform($add);
        self::environment($add);
        self::access($add);
        self::data($add);
        self::ai($add);
        self::backups($add);
        self::journal($add);

        $covered = [];
        if ($profileId !== SecurityProfiles::DEFAULT) {
            self::profileRows($profileId, $add, $covered);
        }
        self::posture($add, $covered);

        foreach ($checks as &$c) {
            if (in_array($c['id'], (array)($profile['required_checks'] ?? []), true)) {
                $c['required'] = true;
                if ($c['status'] === 'warn') {
                    $c['status'] = 'fail';
                }
            }
        }
        unset($c);

        $summary = ['ok' => 0, 'warn' => 0, 'fail' => 0, 'info' => 0];
        foreach ($checks as $c) {
            $summary[$c['status']]++;
        }

        return [
            'generated_at' => date('c'),
            'instance' => (string)Config::get('app', 'instance', '') !== '' ? (string)Config::get('app', 'instance', '') : (string)Config::get('app', 'name', 'FreeSaaS'),
            'profile' => $profileId,
            'applied_profile' => $applied,
            'summary' => $summary,
            'verdict' => $summary['fail'] > 0 ? 'fail' : ($summary['warn'] > 0 ? 'attention' : 'ok'),
            'checks' => $checks,
        ];
    }

    private static function platform(callable $add): void
    {
        $map = ['ok' => 'ok', 'degraded' => 'warn', 'fail' => 'fail', 'skipped' => 'info'];
        $health = Health::run('core');
        foreach ($health['checks'] as $h) {
            if (!in_array($h['id'], self::HEALTH_IDS, true)) {
                continue;
            }
            $meta = is_array($h['meta'] ?? null) ? $h['meta'] : [];
            $fix = (string)($meta['fixbook'] ?? $meta['runbook'] ?? '');
            $add($h['id'], 'platform', $map[$h['status']] ?? 'info', (string)$h['message'], $fix);
        }
    }

    private static function environment(callable $add): void
    {
        $base = trim((string)Config::get('app', 'base_url', ''));
        if ($base === '') {
            $add('tls.base_url', 'environment', 'info', t('security.audit.tls.unset'), t('security.audit.tls.fix'));
        } elseif (stripos($base, 'https://') === 0) {
            $add('tls.base_url', 'environment', 'ok', t('security.audit.tls.ok', ['url' => $base]));
        } else {
            $host = (string)parse_url($base, PHP_URL_HOST);
            $local = $host === 'localhost' || preg_match('/^(127\.|10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.)/', $host) === 1 || substr($host, -6) === '.local';
            $add('tls.base_url', 'environment', $local ? 'info' : 'warn', t('security.audit.tls.http', ['url' => $base]), t('security.audit.tls.fix'));
        }

        $de = strtolower((string)ini_get('display_errors'));
        if (in_array($de, ['1', 'on', 'true', 'yes', 'stdout'], true)) {
            $add('php.display_errors', 'environment', 'warn', t('security.audit.php_display.on'), t('security.audit.php_display.fix'));
        } else {
            $add('php.display_errors', 'environment', 'ok', t('security.audit.php_display.ok'));
        }
    }

    private static function access(callable $add): void
    {
        $n = self::superadmins();
        if ($n === null) {
            return;
        }
        if ($n <= 2) {
            $add('access.superadmins', 'access', 'ok', t('security.audit.superadmins.ok', ['n' => (string)$n]));
        } else {
            $add('access.superadmins', 'access', 'warn', t('security.audit.superadmins.many', ['n' => (string)$n]), t('security.audit.superadmins.fix'));
        }
    }

    /** Enabled accounts with the director bypass (null when the schema has no such flag). */
    public static function superadmins(): ?int
    {
        try {
            if (!Database::tableExists('base_users') || !Database::tableExists('base_admin_statuses')
                || !Database::columnExists('base_admin_statuses', 'SUPERADMIN_ACCESS')
            ) {
                return null;
            }
            $second = Database::columnExists('base_users', 'ID_STATUS2') ? ' OR u.ID_STATUS2 IN (SELECT ID FROM base_admin_statuses WHERE SUPERADMIN_ACCESS > 0)' : '';
            $st = Database::pdo()->query(
                "SELECT COUNT(*) FROM base_users u WHERE u.enabled = '1' AND (u.ID_STATUS IN (SELECT ID FROM base_admin_statuses WHERE SUPERADMIN_ACCESS > 0){$second})"
            );

            return $st ? (int)$st->fetchColumn() : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    private static function data(callable $add): void
    {
        $n = count(DataMap::undeclared());
        if ($n === 0) {
            $add('data.undeclared', 'data', 'ok', t('security.audit.undeclared.ok'));
        } else {
            $add('data.undeclared', 'data', 'warn', t('security.audit.undeclared.some', ['n' => (string)$n]), t('security.audit.undeclared.fix'));
        }
        if (class_exists('ImportDataMode', false) && ImportDataMode::isPseudonymized()) {
            $add('import.data_mode', 'data', 'info', t('security.audit.import_pseudo'));
        }
    }

    private static function ai(callable $add): void
    {
        if (!Config::moduleEnabled('llm')) {
            $add('ai.egress', 'ai', 'info', t('security.audit.ai.no_llm'));

            return;
        }
        $mode = AiEgress::mode();
        $ext = AiEgress::externalDenied() ? t('security.audit.ai.external_deny') : t('security.audit.ai.external_allow');
        if ($mode === 'enforce') {
            $add('ai.egress', 'ai', 'ok', t('security.audit.ai.enforce', ['external' => $ext]));
        } elseif ($mode === 'observe') {
            $add('ai.egress', 'ai', 'warn', t('security.audit.ai.observe', ['external' => $ext]), t('security.audit.ai.fix'));
        } else {
            $add('ai.egress', 'ai', 'warn', t('security.audit.ai.off', ['external' => $ext]), t('security.audit.ai.fix'));
        }
    }

    private static function backups(callable $add): void
    {
        if (!Config::moduleEnabled('backups') || !class_exists('BackupRepository', false) || !BackupRepository::tableReady()) {
            $add('backups.recent', 'continuity', 'info', t('security.audit.backups.off'));

            return;
        }
        try {
            $last = (int)Database::pdo()->query("SELECT MAX(FINISHED_AT) FROM base_backup_runs WHERE STATUS = 'done'")->fetchColumn();
        } catch (Throwable $e) {
            $last = 0;
        }
        if ($last <= 0) {
            $add('backups.recent', 'continuity', 'warn', t('security.audit.backups.never'), t('security.audit.backups.fix'));

            return;
        }
        $hours = (int)floor((time() - $last) / 3600);
        if ($hours > 48) {
            $add('backups.recent', 'continuity', 'warn', t('security.audit.backups.stale', ['h' => (string)$hours]), t('security.audit.backups.fix'));
        } else {
            $add('backups.recent', 'continuity', 'ok', t('security.audit.backups.ok', ['h' => (string)$hours]));
        }
    }

    private static function journal(callable $add): void
    {
        if (!SecurityEventsRepository::tableReady()) {
            $add('journal.alerts', 'journal', 'warn', t('security.audit.journal.not_ready'), t('security.audit.journal.fix'));

            return;
        }
        $alerts = 0;
        foreach (SecurityEventsRepository::summary(7) as $r) {
            if ($r['severity'] === 'alert') {
                $alerts += $r['n'];
            }
        }
        if ($alerts > 0) {
            $add('journal.alerts', 'journal', 'warn', t('security.audit.journal.alerts', ['n' => (string)$alerts]), t('security.audit.journal.review'));
        } else {
            $add('journal.alerts', 'journal', 'ok', t('security.audit.journal.ok'));
        }
    }

    /**
     * @param array<string,bool> $covered section.key the profile already judges (not repeated as plain posture)
     */
    private static function profileRows(string $profileId, callable $add, array &$covered): void
    {
        $bad = 0;
        foreach (SecurityProfiles::diff($profileId) as $row) {
            $covered[$row['section'] . '.' . $row['key']] = true;
            if ($row['status'] !== 'differs') {
                continue;
            }
            $bad++;
            $id = 'profile.' . $row['section'] . '.' . $row['key'];
            $params = ['key' => $row['section'] . '.' . $row['key'], 'expected' => $row['expected'], 'effective' => $row['effective'] === '' ? '—' : $row['effective']];
            $add(
                $id,
                'profile',
                'fail',
                t($row['op'] === 'ne' ? 'security.audit.profile.ne' : 'security.audit.profile.differs', $params),
                t($row['manual'] ? 'security.audit.profile.fix_manual' : 'security.audit.profile.fix_apply', ['profile' => $profileId])
            );
        }
        if ($bad === 0) {
            $add('profile.conformance', 'profile', 'ok', t('security.audit.profile.ok', ['profile' => $profileId]));
        }
    }

    /** @param array<string,bool> $covered */
    private static function posture(callable $add, array $covered): void
    {
        foreach (SecurityPosture::items() as $p) {
            if (isset($covered[$p['section'] . '.' . $p['key']])) {
                continue;
            }
            $add(
                'config.' . $p['section'] . '.' . $p['key'],
                'config',
                $p['status'] === 'ok' ? 'ok' : 'warn',
                t('security.audit.config.line', ['key' => $p['section'] . '.' . $p['key'], 'current' => $p['current'], 'recommended' => $p['recommended']]),
                $p['status'] === 'ok' ? '' : t($p['hint'])
            );
        }
    }
}
