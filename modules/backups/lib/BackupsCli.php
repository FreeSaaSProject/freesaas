<?php
declare(strict_types=1);

/** CLI twin of /agent/backups/* plus replica ops. */
final class BackupsCli
{
    public static function register(): void
    {
        Cli::register('backups', [
            'module' => 'backups',
            'help' => [
                'backups check|cdc-status|cdc-install|cdc-uninstall [--format=json]',
                'backups standby-status|standby-sync [--format=json]',
                'backups replica-check|replica-pull [--format=json]',
            ],
            'handler' => [self::class, 'run'],
        ]);
    }

    /**
     * @param list<string> $args
     * @param array<string, string|bool> $opts
     */
    public static function run(string $sub, array $args, array $opts): void
    {
        $allowed = [
            'check', 'cdc-status', 'cdc-install', 'cdc-uninstall',
            'standby-status', 'standby-sync',
            'replica-check', 'replica-pull',
        ];
        if (!in_array($sub, $allowed, true)) {
            Cli::usage(
                "Usage:\n  backups check [--format=json]\n"
                . "  backups cdc-status|cdc-install|cdc-uninstall [--format=json]\n"
                . "  backups standby-status|standby-sync [--format=json]\n"
                . '  backups replica-check|replica-pull [--format=json]'
            );
        }
        if ($sub === 'check') {
            $report = BackupAgentOps::check();
            if (!Cli::isJson()) {
                $sum = $report['summary'] ?? ['ok' => 0, 'warn' => 0, 'fail' => 0];
                $head = !empty($report['ok']) ? 'OK' : 'ISSUES';
                echo $head . ' — ok=' . (int)$sum['ok'] . ' warn=' . (int)$sum['warn'] . ' fail=' . (int)$sum['fail'] . "\n";
                foreach (($report['checks'] ?? []) as $c) {
                    if (!is_array($c)) {
                        continue;
                    }
                    $st = strtoupper((string)($c['status'] ?? '?'));
                    $line = '[' . $st . '] ' . (string)($c['id'] ?? '') . ' — ' . (string)($c['detail'] ?? '');
                    if ((string)($c['hint'] ?? '') !== '') {
                        $line .= ' (' . (string)$c['hint'] . ')';
                    }
                    echo $line . "\n";
                }
            }
            Cli::emitOps($report);
        }
        $map = [
            'cdc-status' => [BackupAgentOps::class, 'cdcStatus'],
            'cdc-install' => [BackupAgentOps::class, 'cdcInstall'],
            'cdc-uninstall' => [BackupAgentOps::class, 'cdcUninstall'],
            'standby-status' => [BackupAgentOps::class, 'standbyStatus'],
            'standby-sync' => [BackupAgentOps::class, 'standbySync'],
        ];
        if (isset($map[$sub])) {
            Cli::emitOps(($map[$sub])());
        }
        if ($sub === 'replica-check') {
            Cli::emitOps(BackupReplica::check(true));
        }
        Cli::emitOps(BackupReplica::pull());
    }
}
