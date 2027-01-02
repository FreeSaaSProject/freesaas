<?php
declare(strict_types=1);

/** Security audit, assessment report and deployment profiles. */
final class SecurityCli
{
    public static function register(): void
    {
        Cli::register('security', [
            'module' => 'security',
            'help' => [
                'security audit [--profile=standard|personal_data|healthcare|isolated] [--all] [--strict] [--format=json]',
                'security report [--profile=…] [--out=file.md] [--format=json]',
                'security profile list|show|apply [--profile=…] [--apply] [--format=json]',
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
        $usage = "Usage:\n  security audit [--profile=<id>] [--strict] [--format=json]\n  security report [--profile=<id>] [--out=file.md] [--format=json]\n"
            . '  security profile list|show|apply [--profile=<id>] [--apply] [--format=json]';
        if (!in_array($sub, ['audit', 'report', 'profile'], true)) {
            Cli::usage($usage);
        }
        $profile = isset($opts['profile']) && is_string($opts['profile']) ? strtolower(trim($opts['profile'])) : '';
        if ($profile !== '' && SecurityProfiles::get($profile) === null) {
            Cli::fail('unknown profile "' . $profile . '"; known: ' . implode(', ', array_keys(SecurityProfiles::all())), Cli::EXIT_USAGE);
        }

        if ($sub === 'profile') {
            $action = $args[2] ?? 'list';
            if ($action === 'list') {
                $rows = [];
                foreach (SecurityProfiles::all() as $p) {
                    $rows[] = ['id' => $p['id'], 'extends' => $p['extends'], 'settings' => count($p['settings']), 'applied' => $p['id'] === SecurityProfiles::current()];
                }
                Cli::emitOps(['ok' => true, 'profiles' => $rows]);
            }
            if (!in_array($action, ['show', 'apply'], true) || $profile === '') {
                Cli::usage($usage);
            }
            if ($action === 'show') {
                Cli::emitOps(['ok' => true, 'profile' => $profile, 'settings' => SecurityProfiles::diff($profile)]);
            }
            $r = SecurityProfiles::apply($profile, empty($opts['apply']));
            if (!Cli::isJson() && $r['ok']) {
                echo ($r['dry_run'] ? "DRY RUN (add --apply to write)\n" : "APPLIED\n");
                foreach (array_merge($r['changes'], $r['manual']) as $c) {
                    echo sprintf("  %s.%s: %s -> %s%s\n", $c['section'], $c['key'], $c['effective'] === '' ? '(unset)' : $c['effective'], ($c['manual'] ? '!= ' : '') . $c['expected'], $c['manual'] ? '  [manual]' : '');
                }
            }
            Cli::emitOps($r);
        }

        $audit = SecurityAudit::run($profile === '' ? null : $profile);
        if ($sub === 'report') {
            $md = SecurityReport::markdown($audit);
            if (isset($opts['out']) && is_string($opts['out']) && $opts['out'] !== '') {
                if (@file_put_contents($opts['out'], $md) === false) {
                    Cli::fail('cannot write ' . $opts['out'], Cli::EXIT_FAIL);
                }
                Cli::emitOps(['ok' => true, 'written' => $opts['out'], 'verdict' => $audit['verdict'], 'summary' => $audit['summary']]);
            }
            if (Cli::isJson()) {
                Cli::emitOps(['ok' => true] + $audit);
            }
            Cli::emit($md);
        }
        $ok = $audit['summary']['fail'] === 0 && (empty($opts['strict']) || $audit['summary']['warn'] === 0);
        if (!Cli::isJson()) {
            echo sprintf("Security audit — profile %s (applied: %s) — %s\n", $audit['profile'], $audit['applied_profile'], $audit['verdict']);
            foreach ($audit['checks'] as $c) {
                if ($c['status'] === 'ok' && empty($opts['all'])) {
                    continue;
                }
                echo sprintf("  [%-4s] %s — %s%s\n", $c['status'], $c['id'], $c['message'], $c['fix'] !== '' ? "\n         fix: " . $c['fix'] : '');
            }
            $s = $audit['summary'];
            echo sprintf("%d ok, %d warn, %d fail, %d info%s\n", $s['ok'], $s['warn'], $s['fail'], $s['info'], empty($opts['all']) ? ' (use --all to list ok checks)' : '');
            exit($ok ? Cli::EXIT_OK : Cli::EXIT_FAIL);
        }
        Cli::emit(['ok' => $ok] + $audit, $ok ? Cli::EXIT_OK : Cli::EXIT_FAIL);
    }
}
