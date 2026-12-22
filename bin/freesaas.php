#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * FreeSaaS agent/ops CLI (canonical protocol).
 * HTTP twin for shared hosting: /agent/* + X-FreeSaaS-Agent-Token (same AgentOps).
 *
 * Exit: 0 ok, 1 fail, 2 usage
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';

[$args, $opts] = Cli::parseArgv($argv);
$cmd = $args[0] ?? '';
$sub = $args[1] ?? '';

if ($cmd === '' || $cmd === 'help' || $cmd === '-h' || $cmd === '--help') {
    Cli::usage(freesaas_cli_help());
}

try {
    switch ($cmd) {
        case 'system':
            if ($sub !== 'status') {
                Cli::usage('Usage: system status [--format=json]');
            }
            $r = AgentOps::systemStatus();
            freesaas_emit_ops($r);
            break;
        case 'bootstrap':
            freesaas_cmd_bootstrap($opts);
            break;
        case 'bootstrap-from-backup':
            freesaas_cmd_bootstrap_from_backup($opts);
            break;
        case 'setup-key':
            freesaas_cmd_setup_key($sub, $opts);
            break;
        case 'rescue':
            freesaas_cmd_rescue($opts);
            break;
        case 'module':
            freesaas_cmd_module($sub, $args, $opts);
            break;
        case 'migrate':
            freesaas_cmd_migrate($sub, $opts);
            break;
        case 'db':
            freesaas_cmd_db($sub, $opts);
            break;
        case 'locale':
            freesaas_cmd_locale($sub, $opts);
            break;
        case 'health':
            $module = isset($opts['module']) ? trim((string)$opts['module']) : null;
            freesaas_emit_ops(AgentOps::health($module));
            break;
        case 'doctor':
            $doc = AgentOps::doctor();
            if (!empty($opts['issue-body']) || !empty($opts['issue_body'])) {
                echo (string)($doc['issue_body'] ?? '');
                exit(!empty($doc['ok']) ? Cli::EXIT_OK : Cli::EXIT_FAIL);
            }
            freesaas_emit_ops($doc);
            break;
        case 'disk':
            freesaas_cmd_disk($opts);
            break;
        case 'i18n':
            if ($sub !== 'check') {
                Cli::usage('Usage: i18n check [--locale=xx] [--format=json]');
            }
            $loc = isset($opts['locale']) ? (string)$opts['locale'] : null;
            $report = AgentOps::localeValidate($loc);
            if (!Cli::isJson()) {
                freesaas_i18n_text($report);
            }
            freesaas_emit_ops($report);
            break;
        case 'update':
            freesaas_cmd_update($sub, $opts);
            break;
        case 'core':
            freesaas_cmd_core($sub, $opts);
            break;
        case 'cron':
            freesaas_cmd_cron($sub, $opts);
            break;
        case 'user':
            freesaas_cmd_user($sub, $args, $opts);
            break;
        case 'demo':
            freesaas_cmd_demo($sub, $args, $opts);
            break;
        case 'bot':
            freesaas_cmd_bot($sub, $args, $opts);
            break;
        case 'assistant':
            freesaas_cmd_assistant($sub, $opts);
            break;
        case 'backups':
            freesaas_cmd_backups($sub, $opts);
            break;
        case 'sites':
            freesaas_cmd_sites($sub, $opts);
            break;
        case 'ai-employees':
            freesaas_cmd_ai_employees($sub, $opts);
            break;
        case 'package':
            freesaas_cmd_package($sub, $opts);
            break;
        case 'secrets':
            freesaas_cmd_secrets($sub, $opts);
            break;
        case 'import':
            freesaas_cmd_import($sub, $args, $opts);
            break;
        case 'security':
            freesaas_cmd_security($sub, $args, $opts);
            break;
        default:
            Cli::usage("Unknown command: {$cmd}\n\n" . freesaas_cli_help());
    }
} catch (Throwable $e) {
    Cli::fail($e->getMessage(), Cli::EXIT_FAIL);
}

function freesaas_cli_help(): string
{
    return <<<TXT
FreeSaaS CLI (HTTP: GET/POST /agent/* + header X-FreeSaaS-Agent-Token)

  system status [--format=json]
  bootstrap --login=… --password=… [--name=…] [--agent-token=…] [--modules=a,b] [--format=json]
  setup-key [generate|clear|path] [--format=json]
  rescue --login=… --password=… [--name=…] [--clear-setup-key] [--no-migrate] [--format=json]
  module list [--q=] [--category=] [--tag=] [--status=enabled|disabled|blocked|available] [--maturity=alpha|beta|release]
  module inspect|install|uninstall --confirm|enable [--accept-risk]|disable|validate|bump|create|add-migration …
  module activate <id> [--action=enable|grant|setup_step|…] [--accept-risk] [--access=view|full] …
  module pin-effective        pin absent keys to =1 + set app.modules_absent_off=1
  module recover-from-example re-enable modules that are =1 in config.example.ini
  module create <id> [--title=…]
  module add-migration <id> <slug>
  module bump <id> [--patch|--minor|--major|--set=x.y.z]
  module dismiss|undismiss <id>   hide/restore a module in "available to install"
  migrate status|run [--module=id] [--format=json]
  db status|dumps|dump|restore|delete-dump|check|repair|optimize [--file=…] [--label=…] [--format=json]
  locale list|validate [--locale=xx] [--format=json]
  health [--module=id] [--format=json]
  doctor [--format=json] [--issue-body]
  disk [--deep[=path]] [--format=json]
  i18n check [--locale=xx] [--format=json]
  update status|check|apply [--target=core|moduleId|all] [--no-migrate] [--db-backup] [--format=json]
  update conflicts [--format=json]
  update sources [--format=json]   private [module.<id>] / [theme.<id>] sources (tokens masked)
  update source-save --kind=module|theme --id=… --repo=owner/name [--path-prefix=…] [--channel=main] [--token=…] [--clear-token]
  update source-delete --kind=module|theme --id=…
  update resolve --take=ours|mine (--path=rel/path | --all) [--format=json]
  update trust [--verify=off|warn|enforce] [--add-key=<base64 pub>] [--remove-key=<key id>]   signature policy + trusted keys
  core habits-reminders [--simulate] [--format=json]
  cron tick [--job=id] [--force] [--format=json]
  import mode get|enter|rotate-key [--format=json]   import data mode (identified | pseudonymized = analytics-only)
  import mode exit --confirm=purge [--format=json]     purge pseudonymized data, return to identified mode
  import mode settings [--keep-staff-names=0|1] [--purge-extra=table:column,…]
  user unlock <login> [--format=json]
  user login-link <login> [--ttl=15] [--format=json]
  user logout-all <login> [--format=json]
  user hash-audit [--format=json]
  demo provision [--login=demo] [--password=demodemo] [--name=…] [--format=json]
  demo seed [--locale=ru|en] [--profile=spa|clinic] [--reset] [--clients=N] [--only=…] [--force] [--format=json]
  demo claim [--existing] [--format=json]
  demo status [--format=json]
  bot unlink <login|client:<id>> [--platform=telegram|max] [--format=json]
  bot link-code <login|client:<id>> [--ttl=600] [--format=json]
  bot auth-log [--limit=50] [--format=json]
  bot subscribe --code=staff|client|<registry code> --platform=telegram|max [--url=https://…] [--format=json]
  bot list [--format=json]
  bot add --code=<code> --platform=telegram|max [--audience=staff|client] [--title=…] [--purposes=a,b] [--token=…] [--format=json]
  bot delete --code=<code> --platform=telegram|max [--format=json]
  assistant eval [--live=0|1] [--format=json]
  backups check|cdc-status|cdc-install|cdc-uninstall [--format=json]
  backups standby-status|standby-sync [--format=json]
  backups replica-check|replica-pull [--format=json]
  sites hosts [--format=json]
  sites theme --theme=<id> (--host=<domain|id> | --all) [--format=json]
  secrets status [--format=json]              key + how many stored credentials are sealed (enc:v1:) vs plain
  secrets seal|unseal [--apply] [--format=json]   dry-run unless --apply; ini keys + DB columns from module.json data.sealed
  security audit [--profile=standard|personal_data|healthcare|isolated] [--all] [--strict] [--format=json]   configuration audit (module security)
  security report [--profile=…] [--out=file.md] [--format=json]   assessment report for the IT department (Markdown)
  security profile list|show|apply [--profile=…] [--apply] [--format=json]   apply is a dry run unless --apply
  package import --file=path.zip [--format=json]
  package export --kind=module|theme|appearance_pack --id=… [--out=path.zip] [--format=json]
  ai-employees export --employee=<id|uid> [--out=<file.json>]
  ai-employees pack --employee=<id|uid> [--out=<file.json>]
  ai-employees import --employee=<id|uid> --file=<bundle.json> --as=<login> [--format=json]
  ai-employees preset-list [--format=json]
  ai-employees preset-apply --employee=<id|uid> --preset=<id> --as=<login> [--format=json]
TXT;
}

/**
 * Storefront hosts + theme switch (CLI twin of /agent/sites/hosts*).
 *
 * @param array<string, string|bool> $opts
 */
/**
 * Local zip import/export (module / theme / appearance_pack) — no GitHub/FTP.
 *
 * @param array<string, string|bool> $opts
 */
function freesaas_cmd_package(string $sub, array $opts): void
{
    if ($sub === 'import') {
        $file = trim((string)($opts['file'] ?? ''));
        if ($file === '') {
            Cli::usage('Usage: package import --file=path.zip [--format=json]');
        }
        $path = $file[0] === '/' ? $file : getcwd() . '/' . $file;
        freesaas_emit_ops(AgentOps::packageImport($path));
    }
    if ($sub === 'export') {
        $kind = trim((string)($opts['kind'] ?? 'module'));
        $id = trim((string)($opts['id'] ?? ''));
        if ($id === '') {
            Cli::usage('Usage: package export --kind=module|theme|appearance_pack --id=… [--out=path.zip] [--format=json]');
        }
        $r = AgentOps::packageExport($kind, $id);
        if (empty($r['ok'])) {
            freesaas_emit_ops($r);
        }
        $out = trim((string)($opts['out'] ?? ''));
        $src = (string)($r['path'] ?? '');
        if ($out !== '') {
            $dest = $out[0] === '/' ? $out : getcwd() . '/' . $out;
            if (!@rename($src, $dest) && !@copy($src, $dest)) {
                freesaas_emit_ops(['ok' => false, 'error' => 'Cannot write ' . $dest, 'http' => 500]);
            }
            @unlink($src);
            $r['path'] = $dest;
            $r['saved'] = $dest;
        }
        freesaas_emit_ops($r);
    }
    Cli::usage("Usage:\n  package import --file=path.zip [--format=json]\n"
        . '  package export --kind=module|theme|appearance_pack --id=… [--out=path.zip] [--format=json]');
}

function freesaas_cmd_sites(string $sub, array $opts): void
{
    $usage = "Usage:\n  sites hosts [--format=json]\n"
        . '  sites theme --theme=<id> (--host=<domain|id> | --all) [--format=json]';
    if (!in_array($sub, ['hosts', 'theme'], true)) {
        Cli::usage($usage);
    }
    if (!ModuleManager::isEnabled('sites')) {
        Cli::fail('module sites is disabled; enable it first', Cli::EXIT_FAIL);
    }
    require_once base_path('modules/sites/lib/SitesAgentOps.php');

    if ($sub === 'hosts') {
        freesaas_emit_ops(SitesAgentOps::hosts());
        return;
    }
    $theme = isset($opts['theme']) && is_string($opts['theme']) ? trim($opts['theme']) : '';
    $host = isset($opts['host']) && is_string($opts['host']) ? trim($opts['host']) : '';
    $all = !empty($opts['all']);
    if ($theme === '' || ($host === '' && !$all)) {
        Cli::usage($usage);
    }
    freesaas_emit_ops(SitesAgentOps::setTheme([
        'theme' => $theme,
        'host' => $host,
        'all' => $all,
    ]));
}

/**
 * Digital employees (ai_employees): portable export/import, connection pack, starter presets.
 * Writes run as the staff user given by --as=<login> (CLI is an operator path, like other CLI ops).
 *
 * @param array<string, string|bool> $opts
 */
function freesaas_cmd_ai_employees(string $sub, array $opts): void
{
    $usage = "Usage:\n  ai-employees export|pack --employee=<id|uid> [--out=<file.json>]\n"
        . "  ai-employees import --employee=<id|uid> --file=<bundle.json> --as=<login> [--format=json]\n"
        . "  ai-employees preset-list [--format=json]\n"
        . '  ai-employees preset-apply --employee=<id|uid> --preset=<id> --as=<login> [--format=json]';
    if (!in_array($sub, ['export', 'pack', 'import', 'preset-list', 'preset-apply'], true)) {
        Cli::usage($usage);
    }
    if (!ModuleManager::isEnabled('ai_employees')) {
        Cli::fail('module ai_employees is disabled; enable it first (alpha: --accept-risk)', Cli::EXIT_FAIL);
    }
    if ($sub === 'preset-list') {
        Cli::emit(['presets' => AiEmpPresets::list()]);
    }

    $ref = isset($opts['employee']) && is_string($opts['employee']) ? trim($opts['employee']) : '';
    if ($ref === '') {
        Cli::usage($usage);
    }
    $emp = ctype_digit($ref)
        ? AiEmpEmployees::find((int)$ref)
        : (static function (string $uid): ?array {
            $st = Database::pdo()->prepare('SELECT ID FROM base_ai_employees WHERE UID = ? LIMIT 1');
            $st->execute([$uid]);
            $id = $st->fetchColumn();
            return $id === false ? null : AiEmpEmployees::find((int)$id);
        })($ref);
    if ($emp === null) {
        Cli::fail('ai employee not found: ' . $ref, Cli::EXIT_FAIL);
    }
    $employeeId = (int)$emp['ID'];

    $actorLogin = isset($opts['as']) && is_string($opts['as']) ? trim($opts['as']) : '';
    $actorId = 0;
    if ($actorLogin !== '') {
        $user = UsersRepository::findByLogin($actorLogin);
        if ($user === null) {
            Cli::fail('user not found: ' . $actorLogin, Cli::EXIT_FAIL);
        }
        $actorId = (int)$user['ID'];
    }

    $outFile = isset($opts['out']) && is_string($opts['out']) ? trim($opts['out']) : '';
    if ($sub === 'export' || $sub === 'pack') {
        $payload = $sub === 'export'
            ? AiEmpPortability::bundle($emp)
            : AiEmpConnectionPack::build($emp);
        $json = AiEmpSupport::json($payload) . "\n";
        if ($outFile !== '') {
            if (file_put_contents($outFile, $json) === false) {
                Cli::fail('cannot write: ' . $outFile, Cli::EXIT_FAIL);
            }
            Cli::emit(['ok' => true, 'file' => $outFile, 'bytes' => strlen($json)]);
        }
        echo $json;
        exit(Cli::EXIT_OK);
    }

    if ($actorId === 0) {
        Cli::usage($usage . "\n(--as=<login> is required)");
    }
    if ($sub === 'import') {
        $file = isset($opts['file']) && is_string($opts['file']) ? trim($opts['file']) : '';
        if ($file === '' || !is_file($file) || filesize($file) > 5 * 1024 * 1024) {
            Cli::fail('bundle file missing or larger than 5 MB: ' . $file, Cli::EXIT_FAIL);
        }
        $bundle = json_decode((string)file_get_contents($file), true);
        if (!is_array($bundle)) {
            Cli::fail('bundle is not valid JSON', Cli::EXIT_FAIL);
        }
        $counts = AiEmpPortability::importInto($employeeId, $bundle, $actorId);
        Cli::emit(['ok' => true, 'employee' => (string)$emp['UID'], 'imported' => $counts]);
    }
    // preset-apply
    $preset = isset($opts['preset']) && is_string($opts['preset']) ? trim($opts['preset']) : '';
    Cli::emit(['ok' => true, 'employee' => (string)$emp['UID']] + AiEmpPresets::apply($employeeId, $preset, $actorId));
}

/**
 * Disk usage snapshot (+ optional deep LongJob scan).
 *
 * @param array<string, string|bool> $opts
 */
function freesaas_cmd_disk(array $opts): void
{
    if (!class_exists('DiskUsage', false)) {
        $path = base_path('modules/core/lib/DiskUsage.php');
        if (is_file($path)) {
            require_once $path;
        }
    }
    if (!class_exists('DiskUsage', false)) {
        Cli::fail('DiskUsage unavailable', Cli::EXIT_FAIL);
    }

    $doDeep = array_key_exists('deep', $opts);
    if ($doDeep) {
        $root = is_string($opts['deep']) && $opts['deep'] !== '' && $opts['deep'] !== '1'
            ? (string)$opts['deep']
            : 'var';
        $job = LongJob::start(DiskUsage::LONGJOB_TYPE, ['root' => $root], ['context' => 'cli']);
        $job = LongJob::runUntilDone((string)$job['id'], DiskUsage::LONGJOB_TYPE);
        $out = [
            'ok' => ($job['status'] ?? '') === LongJob::STATUS_DONE,
            'mode' => 'deep',
            'root' => $root,
            'job' => LongJob::public($job),
        ];
        if (!Cli::isJson()) {
            $res = is_array($job['result'] ?? null) ? $job['result'] : [];
            echo 'DEEP ' . (($out['ok']) ? 'OK' : 'FAIL') . ' — ' . $root
                . ' · ' . (string)($res['bytes_label'] ?? DiskUsage::formatBytes((int)($res['bytes'] ?? 0)))
                . ' · files=' . (int)($res['files'] ?? 0) . "\n";
            foreach (($res['entries'] ?? []) as $e) {
                if (!is_array($e)) {
                    continue;
                }
                echo '  ' . str_pad((string)($e['bytes_label'] ?? ''), 10, ' ', STR_PAD_LEFT)
                    . '  ' . (string)($e['path'] ?? '') . "\n";
            }
            if (!empty($job['error'])) {
                fwrite(STDERR, (string)$job['error'] . "\n");
            }
            exit($out['ok'] ? Cli::EXIT_OK : Cli::EXIT_FAIL);
        }
        freesaas_emit_ops($out);
        return;
    }

    $report = AgentOps::disk();
    if (!Cli::isJson()) {
        $vol = is_array($report['volume'] ?? null) ? $report['volume'] : [];
        $free = isset($vol['free_bytes']) ? DiskUsage::formatBytes((int)$vol['free_bytes']) : '?';
        $total = isset($vol['total_bytes']) ? DiskUsage::formatBytes((int)$vol['total_bytes']) : '?';
        echo 'DISK free=' . $free . ' / ' . $total
            . ' · DB≈' . DiskUsage::formatBytes((int)($report['db_bytes'] ?? 0))
            . (!empty($report['truncated']) ? ' · truncated' : '')
            . "\n";
        foreach (($report['entries'] ?? []) as $e) {
            if (!is_array($e)) {
                continue;
            }
            $mark = !empty($e['truncated']) ? '~' : ' ';
            echo $mark . str_pad((string)($e['bytes_label'] ?? ''), 10, ' ', STR_PAD_LEFT)
                . '  ' . (string)($e['path'] ?? '') . "\n";
        }
        exit(!empty($report['ok']) ? Cli::EXIT_OK : Cli::EXIT_FAIL);
    }
    freesaas_emit_ops($report);
}

/**
 * Backups module ops (requires module enabled).
 *
 * @param array<string, string|bool> $opts
 */
function freesaas_cmd_backups(string $sub, array $opts): void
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
    if (!ModuleManager::isEnabled('backups')) {
        Cli::fail('module backups is disabled; enable it first (alpha: --accept-risk)', Cli::EXIT_FAIL);
    }
    AgentOps::requireBackupLibs();
    if ($sub === 'check') {
        $report = BackupDoctor::run();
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
        freesaas_emit_ops(array_merge(['ok' => !empty($report['ok'])], $report));
        return;
    }
    if ($sub === 'cdc-status') {
        freesaas_emit_ops(array_merge(['ok' => true], BackupCdc::status()));
        return;
    }
    if ($sub === 'cdc-install') {
        BackupConfig::set('cdc_enabled', '1');
        $r = BackupCdc::install();
        freesaas_emit_ops(array_merge(['ok' => !empty($r['ok'])], $r));
        return;
    }
    if ($sub === 'cdc-uninstall') {
        $r = BackupCdc::uninstall();
        BackupConfig::set('cdc_enabled', '0');
        freesaas_emit_ops(array_merge(['ok' => !empty($r['ok'])], $r));
        return;
    }
    if ($sub === 'standby-status') {
        freesaas_emit_ops(BackupStandby::status());
        return;
    }
    if ($sub === 'standby-sync') {
        freesaas_emit_ops(BackupStandby::sync(true));
        return;
    }
    if ($sub === 'replica-check') {
        freesaas_emit_ops(BackupReplica::check(true));
        return;
    }
    if ($sub === 'replica-pull') {
        freesaas_emit_ops(BackupReplica::pull());
        return;
    }
}

/**
 * Demo stand ops (module `demo` + app.demo_readonly=1).
 *
 * @param array<int,string> $args
 * @param array<string, string|bool> $opts
 */
function freesaas_cmd_demo(string $sub, array $args, array $opts): void
{
    if (!in_array($sub, ['seed', 'provision', 'claim', 'status'], true)) {
        Cli::usage(
            "Usage:\n  demo provision [--login=demo] [--password=demodemo] [--name=Demo] [--format=json]\n"
            . "  demo seed [--locale=ru|en] [--profile=spa|clinic] [--reset] [--clients=N] [--only=stages] [--force] [--anchor=\"Y-m-d H:i\"] [--format=json]\n"
            . "  demo claim [--existing] [--format=json]\n"
            . '  demo status [--format=json]'
        );
    }
    if (!class_exists('DemoMode', false) || !DemoMode::readonly()) {
        Cli::fail(
            'demo ' . $sub . ' refused: set app.demo_readonly=1 in cfg/config.ini first (see docs/agents/demo.md)',
            Cli::EXIT_FAIL
        );
    }
    if (!ModuleManager::isEnabled('demo')) {
        Cli::fail(
            'demo ' . $sub . ' refused: enable module demo=1 in cfg/config.ini (modules/demo)',
            Cli::EXIT_FAIL
        );
    }
    try {
        if ($sub === 'claim') {
            freesaas_emit_ops(DemoStand::claim(
                I18n::normalize((string)Config::get('app', 'locale', 'ru')) ?? 'ru',
                !empty($opts['existing'])
            ));
            return;
        }
        if ($sub === 'status') {
            $schedule = DemoSchedule::load();
            freesaas_emit_ops([
                'ok' => true,
                'stand_id' => DemoStand::configuredId(),
                'profile' => DemoSeed::resolveProfile([]),
                'http_lock' => DemoMode::httpLock(),
                'marker' => DemoStand::get(),
                'module_version' => DemoStand::moduleVersion(),
                'domain_counts' => DemoStand::domainCounts(),
                'preflight' => DemoSeed::preflight(),
                'schedule' => $schedule,
                'cron_token_configured' => AgentAuth::isCronTokenConfigured(),
            ]);
            return;
        }
        if ($sub === 'seed') {
            $only = [];
            if (isset($opts['only']) && is_string($opts['only']) && $opts['only'] !== '') {
                $only = array_values(array_filter(array_map('trim', explode(',', (string)$opts['only']))));
            }
            $seedOpts = [
                'locale' => isset($opts['locale']) ? (string)$opts['locale'] : I18n::locale(),
                'profile' => (string)($opts['profile'] ?? Config::get('demo', 'profile', 'spa')),
                'reset' => !empty($opts['reset']),
                'force' => !empty($opts['force']),
                'days' => (int)($opts['days'] ?? 0),
                'audio_days' => (int)($opts['audio-days'] ?? $opts['audio_days'] ?? 0),
                'anchor' => isset($opts['anchor']) && is_string($opts['anchor']) ? (string)$opts['anchor'] : '',
            ];
            if ($only !== []) {
                $seedOpts['only'] = $only;
            }
            if (isset($opts['clients']) && (int)$opts['clients'] > 0) {
                $seedOpts['clients'] = (int)$opts['clients'];
            }
            freesaas_emit_ops(DemoSeed::run($seedOpts));
            return;
        }
        freesaas_emit_ops(DemoProvision::run([
            'login' => (string)($opts['login'] ?? 'demo'),
            'password' => (string)($opts['password'] ?? 'demodemo'),
            'name' => isset($opts['name']) ? (string)$opts['name'] : '',
        ]));
    } catch (Throwable $e) {
        Cli::fail($e->getMessage(), Cli::EXIT_FAIL);
    }
}

/**
 * @param array<string, string|bool> $opts
 */
function freesaas_cmd_assistant(string $sub, array $opts): void
{
    if ($sub !== 'eval') {
        Cli::usage('Usage: assistant eval [--live=0|1] [--format=json]');
    }
    if (!ModuleManager::isEnabled('assistant')) {
        Cli::fail('assistant module disabled', Cli::EXIT_FAIL);
    }
    require_once base_path('modules/assistant/lib/AssistantLinks.php');
    require_once base_path('modules/assistant/lib/AssistantTools.php');
    require_once base_path('modules/assistant/lib/AssistantHarness.php');
    require_once base_path('modules/assistant/lib/AssistantEval.php');
    require_once base_path('modules/assistant/lib/AssistantEvalCases.php');

    $live = true;
    if (isset($opts['live'])) {
        $v = $opts['live'];
        if ($v === false || $v === '0' || $v === 'false' || $v === 'no') {
            $live = false;
        }
    }
    $result = AssistantEval::run(['live' => $live]);
    if (!Cli::isJson()) {
        $sum = is_array($result['summary'] ?? null) ? $result['summary'] : [];
        echo 'pass=' . (int)($sum['pass'] ?? 0)
            . ' fail=' . (int)($sum['fail'] ?? 0)
            . ' skip=' . (int)($sum['skip'] ?? 0)
            . ' ms=' . (int)($sum['ms'] ?? 0)
            . "\n";
        foreach (($result['rows'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            echo sprintf(
                "[%s] %s %s — %s (%dms)\n",
                (string)($row['status'] ?? ''),
                (string)($row['layer'] ?? ''),
                (string)($row['id'] ?? ''),
                (string)($row['detail'] ?? ''),
                (int)($row['ms'] ?? 0)
            );
        }
        if (($result['error'] ?? '') !== '') {
            echo 'error: ' . (string)$result['error'] . "\n";
        }
    } else {
        freesaas_emit_ops([
            'ok' => !empty($result['ok']),
            'summary' => $result['summary'] ?? [],
            'rows' => $result['rows'] ?? [],
            'profile' => $result['profile'] ?? null,
            'error' => (string)($result['error'] ?? ''),
        ]);
    }
    exit(!empty($result['ok']) ? Cli::EXIT_OK : Cli::EXIT_FAIL);
}

/**
 * @param list<string> $args
 * @param array<string, string|bool> $opts
 */
function freesaas_cmd_bot(string $sub, array $args, array $opts): void
{
    if (!ModuleManager::isEnabled('bots')) {
        Cli::fail('bots module disabled', Cli::EXIT_FAIL);
    }
    require_once base_path('modules/bots/lib/BotsConfig.php');
    require_once base_path('modules/bots/lib/BotRegistry.php');
    require_once base_path('modules/bots/lib/BotClient.php');
    require_once base_path('modules/bots/lib/BotLinksRepository.php');
    require_once base_path('modules/bots/lib/BotIdentity.php');
    require_once base_path('modules/bots/lib/BotLinkCodesRepository.php');
    require_once base_path('modules/bots/lib/BotAuthLogRepository.php');
    require_once base_path('modules/bots/lib/BotsAgentOps.php');
    require_once base_path('modules/core/lib/UsersRepository.php');

    if ($sub === 'list') {
        freesaas_emit_ops(['ok' => true, 'bots' => BotRegistry::listForUi()]);
        return;
    }

    if ($sub === 'auth-log') {
        $limit = isset($opts['limit']) ? (int)$opts['limit'] : 50;
        $rows = BotAuthLogRepository::recent($limit);
        if (!Cli::isJson()) {
            if ($rows === []) {
                echo "(empty — migrate bots if needed, then retry a link attempt)\n";
                return;
            }
            foreach ($rows as $row) {
                $ts = (int)($row['created_at'] ?? 0);
                echo sprintf(
                    "%s %s/%s %s phone=%s chat=%s %s\n",
                    $ts > 0 ? date('Y-m-d H:i:s', $ts) : '—',
                    (string)($row['audience'] ?? ''),
                    (string)($row['platform'] ?? ''),
                    (string)($row['outcome'] ?? ''),
                    (string)(($row['phone'] ?? '') !== '' ? $row['phone'] : '—'),
                    (string)(($row['chat_id'] ?? '') !== '' ? $row['chat_id'] : '—'),
                    (string)($row['detail'] ?? '')
                );
            }
            return;
        }
        freesaas_emit_ops([
            'ok' => true,
            'items' => $rows,
            'cap' => BotAuthLogRepository::MAX_ROWS,
            'ttl_seconds' => BotAuthLogRepository::TTL_SECONDS,
        ]);
        return;
    }

    if ($sub === 'add' || $sub === 'delete') {
        $code = isset($opts['code']) ? strtolower(trim((string)$opts['code'])) : '';
        $platform = isset($opts['platform']) ? strtolower(trim((string)$opts['platform'])) : '';
        if ($code === '' || $platform === '') {
            Cli::usage('Usage: bot add|delete --code=<code> --platform=telegram|max [--audience=staff|client] [--title=…] [--purposes=a,b] [--token=…]');
        }
        try {
            if ($sub === 'delete') {
                BotRegistry::delete($code, $platform);
            } else {
                $fields = [];
                foreach (['audience', 'title', 'purposes', 'token', 'webhook_secret'] as $k) {
                    if (isset($opts[$k])) {
                        $fields[$k] = (string)$opts[$k];
                    }
                }
                BotRegistry::save($code, $platform, $fields);
            }
        } catch (Throwable $e) {
            Cli::fail($e->getMessage(), Cli::EXIT_FAIL);
        }
        freesaas_emit_ops(['ok' => true, 'bots' => BotRegistry::listForUi()]);
        return;
    }

    if ($sub === 'subscribe') {
        // --code=<registry code> (staff|client for legacy channels); --audience kept as alias.
        $audience = isset($opts['code'])
            ? strtolower(trim((string)$opts['code']))
            : (isset($opts['audience']) ? strtolower(trim((string)$opts['audience'])) : 'staff');
        $platform = isset($opts['platform']) ? strtolower(trim((string)$opts['platform'])) : '';
        if ($platform === '' || !in_array($platform, BotsConfig::PLATFORMS, true)) {
            Cli::usage('Usage: bot subscribe --code=staff|client|<registry code> --platform=telegram|max [--url=https://…]');
        }
        if (BotRegistry::channel($audience, $platform) === null) {
            Cli::fail('unknown bot code/platform', Cli::EXIT_FAIL);
        }
        $url = isset($opts['url']) ? trim((string)$opts['url']) : '';
        if ($url === '') {
            $origin = AgentOps::publicOrigin();
            if ($origin === '') {
                Cli::fail('pass --url=https://… or set app.admin_host', Cli::EXIT_FAIL);
            }
            $url = $origin . '/bots/webhook/' . $platform . '/' . $audience;
        }
        $res = BotClient::subscribeWebhook($audience, $platform, $url);
        if (!$res['ok']) {
            Cli::fail($res['error'] !== '' ? $res['error'] : 'subscribe failed', Cli::EXIT_FAIL);
        }
        freesaas_emit_ops([
            'ok' => true,
            'platform' => $res['platform'],
            'audience' => $res['audience'],
            'url' => $res['url'],
        ]);
        return;
    }

    $target = trim((string)($args[2] ?? ''));
    if ($sub === 'unlink' || $sub === 'link-code') {
        if ($target === '') {
            Cli::usage('Usage: bot ' . $sub . ' <login|client:<id>> …');
        }
        $source = BotLinksRepository::SOURCE_STAFF;
        $entityId = 0;
        if (stripos($target, 'client:') === 0) {
            $source = BotLinksRepository::SOURCE_CLIENT;
            $entityId = (int)substr($target, 7);
        } else {
            $row = UsersRepository::findByLogin($target);
            if ($row === null) {
                Cli::fail('staff login not found: ' . $target, Cli::EXIT_FAIL);
            }
            $entityId = (int)$row['id'];
        }
        if ($entityId < 1) {
            Cli::fail('invalid target', Cli::EXIT_FAIL);
        }

        if ($sub === 'unlink') {
            $platform = isset($opts['platform']) ? strtolower(trim((string)$opts['platform'])) : '';
            if ($platform !== '' && !in_array($platform, ['telegram', 'max'], true)) {
                Cli::fail('platform must be telegram|max', Cli::EXIT_FAIL);
            }
            BotLinksRepository::unbindPlatform($source, $entityId, $platform);
            freesaas_emit_ops([
                'ok' => true,
                'unlinked' => true,
                'bot_source' => $source,
                'id_entity' => $entityId,
                'platform' => $platform === '' ? 'all' : $platform,
            ]);
            return;
        }

        $ttl = isset($opts['ttl']) ? (int)$opts['ttl'] : BotLinkCodesRepository::TTL_SECONDS;
        try {
            $code = BotLinkCodesRepository::create($source, $entityId, $ttl);
        } catch (Throwable $e) {
            Cli::fail($e->getMessage(), Cli::EXIT_FAIL);
        }
        freesaas_emit_ops([
            'ok' => true,
            'code' => $code['code'],
            'expires_at' => $code['expires_at'],
            'ttl_seconds' => $code['ttl_seconds'],
            'bot_source' => $source,
            'id_entity' => $entityId,
            'hint' => 'Send this 10-character code to the bot from the chat to link',
        ]);
        return;
    }

    Cli::usage('Usage: bot list|add|delete|unlink|link-code|auth-log|subscribe …');
}

/**
 * @param list<string> $args
 * @param array<string, string|bool> $opts
 */
function freesaas_cmd_user(string $sub, array $args, array $opts): void
{
    require_once base_path('modules/core/lib/UsersRepository.php');
    require_once base_path('modules/core/lib/LoginLinksRepository.php');

    if ($sub === 'unlock') {
        $login = trim((string)($args[2] ?? ''));
        if ($login === '') {
            Cli::usage('Usage: user unlock <login> [--format=json]');
        }
        $row = UsersRepository::findByLogin($login);
        if ($row === null) {
            Cli::fail('user not found: ' . $login, Cli::EXIT_FAIL);
        }
        Auth::unlockUser((int)$row['id']);
        freesaas_emit_ops([
            'ok' => true,
            'login' => $login,
            'unlocked' => true,
        ]);
        return;
    }

    if ($sub === 'login-link') {
        $login = trim((string)($args[2] ?? ''));
        if ($login === '') {
            Cli::usage('Usage: user login-link <login> [--ttl=15] [--format=json]');
        }
        $row = UsersRepository::findByLogin($login);
        if ($row === null) {
            Cli::fail('user not found: ' . $login, Cli::EXIT_FAIL);
        }
        $ttl = isset($opts['ttl']) ? (int)$opts['ttl'] : LoginLinksRepository::DEFAULT_TTL_MINUTES;
        try {
            $link = LoginLinksRepository::create((int)$row['id'], 0, $ttl);
        } catch (Throwable $e) {
            Cli::fail($e->getMessage(), Cli::EXIT_FAIL);
        }
        freesaas_emit_ops([
            'ok' => true,
            'login' => $login,
            'url' => $link['url'],
            'expires_at' => $link['expires_at'],
            'ttl_minutes' => $link['ttl_minutes'],
        ]);
        return;
    }

    if ($sub === 'logout-all') {
        $login = trim((string)($args[2] ?? ''));
        if ($login === '') {
            Cli::usage('Usage: user logout-all <login> [--format=json]');
        }
        $row = UsersRepository::findByLogin($login);
        if ($row === null) {
            Cli::fail('user not found: ' . $login, Cli::EXIT_FAIL);
        }
        $epoch = Auth::bumpAuthEpoch((int)$row['id']);
        freesaas_emit_ops([
            'ok' => true,
            'login' => $login,
            'logout_all' => true,
            'auth_epoch' => $epoch,
        ]);
        return;
    }

    if ($sub === 'hash-audit') {
        if (!Database::tableExists('base_users')) {
            Cli::fail('base_users missing', Cli::EXIT_FAIL);
        }
        $st = Database::pdo()->query(
            'SELECT
                COUNT(*) AS total,
                SUM(CASE WHEN password REGEXP \'^[0-9a-fA-F]{40}$\' THEN 1 ELSE 0 END) AS legacy,
                SUM(CASE WHEN password LIKE \'$2y$%\' OR password LIKE \'$2a$%\' THEN 1 ELSE 0 END) AS bcrypt,
                SUM(CASE WHEN password LIKE \'$argon2%\' THEN 1 ELSE 0 END) AS argon2
             FROM base_users'
        );
        $row = $st ? $st->fetch(PDO::FETCH_ASSOC) : [];
        $total = (int)($row['total'] ?? 0);
        $legacy = (int)($row['legacy'] ?? 0);
        freesaas_emit_ops([
            'ok' => true,
            'total' => $total,
            'legacy' => $legacy,
            'bcrypt' => (int)($row['bcrypt'] ?? 0),
            'argon2' => (int)($row['argon2'] ?? 0),
            'modern' => max(0, $total - $legacy),
        ]);
        return;
    }

    Cli::usage('Usage: user unlock|login-link|logout-all|hash-audit …');
}

/** @param array<string, string|bool> $opts */
function freesaas_cmd_cron(string $sub, array $opts): void
{
    if ($sub !== 'tick') {
        Cli::usage('Usage: cron tick [--job=id] [--force] [--format=json]');
    }
    $job = isset($opts['job']) ? trim((string)$opts['job']) : '';
    $force = !empty($opts['force']);
    $r = Cron::tick($force, $job !== '' ? $job : null);
    freesaas_emit_ops($r);
}

/**
 * At-rest protection of stored credentials (see app/Secrets.php).
 *
 * @param array<string, string|bool> $opts
 */
function freesaas_cmd_secrets(string $sub, array $opts): void
{
    if ($sub === 'status' || $sub === '' || $sub === 'seal' || $sub === 'unseal') {
        // Same code path as the HTTP twin /agent/secrets/* (shared hosting has no shell).
        freesaas_emit_ops(AgentOps::secrets($sub, !empty($opts['apply'])));
        return;
    }
    Cli::usage('Usage: secrets status | secrets seal|unseal [--apply] [--format=json]');
}

/**
 * Import hub data mode (identified | pseudonymized, analytics-only). Same code path as the HTTP twin /agent/import/mode*.
 *
 * @param list<string>                $args
 * @param array<string, string|bool> $opts
 */
function freesaas_cmd_import(string $sub, array $args, array $opts): void
{
    $usage = "Usage:\n  import mode get|enter|rotate-key [--format=json]\n"
        . "  import mode exit --confirm=purge [--format=json]   (purge pseudonymized data, return to identified mode)\n"
        . '  import mode settings [--keep-staff-names=0|1] [--purge-extra=table:column,…] [--format=json]';
    $action = $args[2] ?? 'get';
    if ($sub !== 'mode' || !in_array($action, ['get', 'status', 'enter', 'exit', 'rotate-key', 'settings'], true)) {
        Cli::usage($usage);
    }
    if (!ModuleManager::isEnabled('import') || !class_exists('ImportModeOps')) {
        Cli::fail('module import is disabled; enable it first (alpha: --accept-risk)', Cli::EXIT_FAIL);
    }
    switch ($action) {
        case 'enter':
            $r = ImportModeOps::enter();
            break;
        case 'exit':
            $r = ImportModeOps::leave(['confirm' => isset($opts['confirm']) ? (string)$opts['confirm'] : '']);
            break;
        case 'rotate-key':
            $r = ImportModeOps::rotateKey();
            break;
        case 'settings':
            $in = [];
            if (isset($opts['keep-staff-names'])) {
                $in['keep_staff_names'] = (string)$opts['keep-staff-names'];
            }
            if (isset($opts['purge-extra'])) {
                $in['purge_extra_tables'] = (string)$opts['purge-extra'];
            }
            $r = ImportModeOps::saveSettings($in);
            break;
        default:
            $r = ImportModeOps::status();
    }
    freesaas_emit_ops($r);
}

/**
 * Security audit, assessment report and deployment profiles (module `security`; reads settings and counters, never data content).
 *
 * @param list<string>                $args
 * @param array<string, string|bool> $opts
 */
function freesaas_cmd_security(string $sub, array $args, array $opts): void
{
    $usage = "Usage:\n  security audit [--profile=<id>] [--strict] [--format=json]\n  security report [--profile=<id>] [--out=file.md] [--format=json]\n"
        . '  security profile list|show|apply [--profile=<id>] [--apply] [--format=json]';
    if (!in_array($sub, ['audit', 'report', 'profile'], true)) {
        Cli::usage($usage);
    }
    if (!ModuleManager::isEnabled('security') || !class_exists('SecurityAudit')) {
        Cli::fail('module security is disabled; enable it first (alpha: --accept-risk)', Cli::EXIT_FAIL);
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
            freesaas_emit_ops(['ok' => true, 'profiles' => $rows]);
            return;
        }
        if (!in_array($action, ['show', 'apply'], true) || $profile === '') {
            Cli::usage($usage);
        }
        if ($action === 'show') {
            freesaas_emit_ops(['ok' => true, 'profile' => $profile, 'settings' => SecurityProfiles::diff($profile)]);
            return;
        }
        $r = SecurityProfiles::apply($profile, empty($opts['apply']));
        if (!Cli::isJson() && $r['ok']) {
            echo ($r['dry_run'] ? "DRY RUN (add --apply to write)\n" : "APPLIED\n");
            foreach (array_merge($r['changes'], $r['manual']) as $c) {
                echo sprintf("  %s.%s: %s -> %s%s\n", $c['section'], $c['key'], $c['effective'] === '' ? '(unset)' : $c['effective'], ($c['manual'] ? '!= ' : '') . $c['expected'], $c['manual'] ? '  [manual]' : '');
            }
        }
        freesaas_emit_ops($r);
        return;
    }

    $audit = SecurityAudit::run($profile === '' ? null : $profile);
    if ($sub === 'report') {
        $md = SecurityReport::markdown($audit);
        if (isset($opts['out']) && is_string($opts['out']) && $opts['out'] !== '') {
            if (@file_put_contents($opts['out'], $md) === false) {
                Cli::fail('cannot write ' . $opts['out'], Cli::EXIT_FAIL);
            }
            freesaas_emit_ops(['ok' => true, 'written' => $opts['out'], 'verdict' => $audit['verdict'], 'summary' => $audit['summary']]);
            return;
        }
        if (Cli::isJson()) {
            freesaas_emit_ops(['ok' => true] + $audit);
            return;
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

/** @param array<string, string|bool> $opts */
function freesaas_cmd_core(string $sub, array $opts): void
{
    if ($sub === 'habits-reminders') {
        $simulate = !empty($opts['simulate']);
        $r = MyTasksHabits::cronSendDueReminders($simulate);
        freesaas_emit_ops([
            'ok' => true,
            'job' => 'habits-reminders',
            'ymd' => $r['ymd'],
            'checked' => $r['checked'],
            'sent' => $r['sent'],
            'simulate' => $simulate,
            'log' => $r['log'],
        ]);
        return;
    }
    Cli::usage('Usage: core habits-reminders [--simulate] [--format=json]');
}

/** @param array<string, string|bool> $opts */
function freesaas_cmd_update(string $sub, array $opts): void
{
    $target = isset($opts['target']) ? trim((string)$opts['target']) : null;
    if ($target === '') {
        $target = null;
    }
    if ($sub === 'status' || $sub === '') {
        freesaas_emit_ops(AgentOps::updateStatus());
        return;
    }
    if ($sub === 'check') {
        freesaas_emit_ops(AgentOps::updateCheck($target));
        return;
    }
    if ($sub === 'apply') {
        $migrate = empty($opts['no-migrate']);
        $dbBackup = !empty($opts['db-backup']) || !empty($opts['db_backup']);
        freesaas_emit_ops(AgentOps::updateApply($target, $migrate, $dbBackup));
        return;
    }
    if ($sub === 'conflicts') {
        freesaas_emit_ops(AgentOps::updateConflicts());
        return;
    }
    if ($sub === 'resolve') {
        $take = isset($opts['take']) ? (string)$opts['take'] : '';
        $all = !empty($opts['all']);
        $path = isset($opts['path']) ? (string)$opts['path'] : null;
        if ($take === '' || (!$all && ($path === null || $path === ''))) {
            Cli::usage('Usage: update resolve --take=ours|mine (--path=rel/path | --all)');
        }
        freesaas_emit_ops(AgentOps::updateResolve($path, $take, $all));
        return;
    }
    if ($sub === 'sources') {
        freesaas_emit_ops(AgentOps::updateSources());
        return;
    }
    if ($sub === 'source-save' || $sub === 'source-delete') {
        $in = ['action' => $sub === 'source-save' ? 'save' : 'delete'];
        foreach (['kind', 'id', 'provider', 'repo', 'channel', 'ref', 'path_prefix', 'manifest_url', 'token', 'clear_token'] as $k) {
            $opt = str_replace('_', '-', $k);
            if (isset($opts[$opt])) {
                $in[$k] = is_bool($opts[$opt]) ? ($opts[$opt] ? '1' : '') : (string)$opts[$opt];
            }
        }
        if (empty($in['kind']) || empty($in['id'])) {
            Cli::usage('Usage: update source-save --kind=module|theme --id=… --repo=owner/name [--path-prefix=…] [--channel=main] [--token=…] | update source-delete --kind=… --id=…');
        }
        freesaas_emit_ops(AgentOps::updateSourceWrite($in));
        return;
    }
    if ($sub === 'trust') {
        $in = [];
        foreach (['verify', 'add-key' => 'add_key', 'remove-key' => 'remove_key'] as $opt => $k) {
            $opt = is_int($opt) ? $k : $opt;
            if (isset($opts[$opt]) && is_string($opts[$opt])) {
                $in[$k] = $opts[$opt];
            }
        }
        freesaas_emit_ops(AgentOps::updateTrust($in));
        return;
    }
    Cli::usage('Usage: update status|check|apply|conflicts|resolve|sources|source-save|source-delete|trust [--verify=off|warn|enforce] [--add-key=<b64>] [--remove-key=<id>] [--target=core|moduleId|theme:<id>|all] [--no-migrate] [--db-backup] [--take=ours|mine --path=…|--all] [--format=json]');
}

/** @param array<string,mixed> $r */
function freesaas_emit_ops(array $r): void
{
    $ok = !empty($r['ok']);
    // health uses status field
    if (isset($r['status']) && !isset($r['ok'])) {
        $ok = ($r['status'] !== 'fail');
    }
    unset($r['http']);
    Cli::emit($r, $ok ? Cli::EXIT_OK : Cli::EXIT_FAIL);
}

/** @param array<string, string|bool> $opts */
function freesaas_cmd_bootstrap(array $opts): void
{
    $payload = [
        'login' => isset($opts['login']) ? (string)$opts['login'] : '',
        'password' => isset($opts['password']) ? (string)$opts['password'] : '',
        'name' => isset($opts['name']) ? (string)$opts['name'] : '',
        'mail' => isset($opts['mail']) ? (string)$opts['mail'] : '',
        'locale' => isset($opts['locale']) ? (string)$opts['locale'] : '',
        'agent_token' => isset($opts['agent-token']) ? (string)$opts['agent-token'] : (isset($opts['agent_token']) ? (string)$opts['agent_token'] : ''),
        'migrate' => !isset($opts['no-migrate']),
        'grant_all_permissions' => !isset($opts['no-grant-perms']),
    ];
    if (isset($opts['modules']) && is_string($opts['modules']) && $opts['modules'] !== '') {
        $payload['modules'] = array_values(array_filter(array_map('trim', explode(',', $opts['modules']))));
    }
    if ($payload['login'] === '' || $payload['password'] === '') {
        // Allow migrate-only refresh when users already exist
        if (AgentOps::isVirginInstall()) {
            Cli::usage('Usage: bootstrap --login=admin --password=secret [--name=…] [--agent-token=…] [--modules=a,b]');
        }
    }
    freesaas_emit_ops(AgentOps::bootstrap($payload));
}

/** @param array<string, string|bool> $opts */
function freesaas_cmd_bootstrap_from_backup(array $opts): void
{
    $payload = [
        'url' => isset($opts['url']) ? (string)$opts['url'] : '',
        'file' => isset($opts['file']) ? (string)$opts['file'] : '',
        'remote_path' => isset($opts['remote-path']) ? (string)$opts['remote-path'] : (isset($opts['remote_path']) ? (string)$opts['remote_path'] : ''),
        'passphrase' => isset($opts['passphrase']) ? (string)$opts['passphrase'] : '',
        'migrate' => !isset($opts['no-migrate']),
    ];
    if ($payload['url'] === '' && $payload['file'] === '' && $payload['remote_path'] === '') {
        Cli::usage('Usage: bootstrap-from-backup --url=https://…/stamp.tar.enc|--file=/path/stamp.tar[--remote-path=instance/stamp.tar] [--passphrase=…] [--no-migrate]');
    }
    freesaas_emit_ops(AgentOps::bootstrapFromBackup($payload));
}

/** @param array<string, string|bool> $opts */
function freesaas_cmd_setup_key(string $sub, array $opts): void
{
    $op = $sub !== '' ? $sub : 'generate';
    if ($op === 'path') {
        freesaas_emit_ops(['ok' => true, 'path' => SetupKey::path(), 'exists' => SetupKey::exists()]);
        return;
    }
    if ($op === 'clear') {
        SetupKey::clear();
        freesaas_emit_ops(['ok' => true, 'cleared' => true, 'path' => SetupKey::path()]);
        return;
    }
    if ($op === 'generate' || $op === '') {
        $key = SetupKey::generate();
        freesaas_emit_ops([
            'ok' => true,
            'path' => SetupKey::path(),
            'setup_key' => $key,
            'ttl_seconds' => SetupKey::TTL_SECONDS,
            'hint' => 'HTTP: header X-FreeSaaS-Setup-Key or JSON body setup_key (not query). Auto-cleared on rescue/bootstrap; TTL 24h; or setup-key clear',
        ]);
        return;
    }
    Cli::usage('Usage: setup-key [generate|clear|path] [--format=json]');
}

/** @param array<string, string|bool> $opts */
function freesaas_cmd_rescue(array $opts): void
{
    $payload = [
        'login' => isset($opts['login']) ? (string)$opts['login'] : '',
        'password' => isset($opts['password']) ? (string)$opts['password'] : '',
        'name' => isset($opts['name']) ? (string)$opts['name'] : '',
        'mail' => isset($opts['mail']) ? (string)$opts['mail'] : '',
        'migrate' => !isset($opts['no-migrate']),
        'clear_setup_key' => !empty($opts['clear-setup-key']) || !empty($opts['clear_setup_key']),
    ];
    if ($payload['login'] === '' || $payload['password'] === '') {
        Cli::usage('Usage: rescue --login=admin --password=secret [--name=…] [--clear-setup-key] [--no-migrate]');
    }
    freesaas_emit_ops(AgentOps::rescue($payload));
}

/** @param list<string> $args */
/**
 * @param array<string, string|bool> $opts
 */
function freesaas_cmd_module(string $sub, array $args, array $opts = []): void
{
    if ($sub === 'list') {
        freesaas_emit_ops(AgentOps::moduleList([
            'q' => isset($opts['q']) ? (string)$opts['q'] : '',
            'category' => isset($opts['category']) ? (string)$opts['category'] : '',
            'tag' => isset($opts['tag']) ? (string)$opts['tag'] : '',
            'status' => isset($opts['status']) ? (string)$opts['status'] : '',
            'maturity' => isset($opts['maturity']) ? (string)$opts['maturity'] : '',
        ]));
    }
    if ($sub === 'inspect') {
        $id = $args[2] ?? '';
        if ($id === '') {
            Cli::usage('Usage: module inspect <id>');
        }
        freesaas_emit_ops(AgentOps::moduleInspect($id));
    }
    if ($sub === 'install') {
        $id = $args[2] ?? '';
        if ($id === '') {
            Cli::usage('Usage: module install <id>');
        }
        freesaas_emit_ops(AgentOps::moduleInstall($id));
    }
    if ($sub === 'uninstall') {
        $id = $args[2] ?? '';
        if ($id === '') {
            Cli::usage('Usage: module uninstall <id> --confirm');
        }
        $confirm = !empty($opts['confirm']) || !empty($opts['confirm-uninstall']) || !empty($opts['confirm_uninstall']);
        freesaas_emit_ops(AgentOps::moduleUninstall($id, $confirm));
    }
    if ($sub === 'enable' || $sub === 'disable') {
        $id = $args[2] ?? '';
        if ($id === '') {
            Cli::usage("Usage: module {$sub} <id> [--accept-risk]");
        }
        $acceptRisk = !empty($opts['accept-risk']) || !empty($opts['accept_risk']);
        freesaas_emit_ops(AgentOps::moduleSetEnabled($id, $sub === 'enable', $acceptRisk));
    }
    if ($sub === 'activate') {
        $id = $args[2] ?? '';
        if ($id === '') {
            Cli::usage('Usage: module activate <id> [--action=enable|grant|setup_step|setup_defer_all|leave_disabled|finish] [--accept-risk] [--access=view|full] [--status-ids=1,2] [--user-ids=1] [--step-id=…] [--choice=…]');
        }
        $action = isset($opts['action']) ? trim((string)$opts['action']) : '';
        if ($action === '') {
            freesaas_emit_ops(AgentOps::moduleActivateSnapshot($id));
        }
        $payload = [
            'accept_risk' => !empty($opts['accept-risk']) || !empty($opts['accept_risk']),
            'access' => isset($opts['access']) ? (string)$opts['access'] : 'full',
            'step_id' => isset($opts['step-id']) ? (string)$opts['step-id'] : (isset($opts['step_id']) ? (string)$opts['step_id'] : ''),
            'choice' => isset($opts['choice']) ? (string)$opts['choice'] : 'defer',
        ];
        if (isset($opts['status-ids']) || isset($opts['status_ids'])) {
            $raw = (string)($opts['status-ids'] ?? $opts['status_ids'] ?? '');
            $payload['status_ids'] = array_values(array_filter(array_map('intval', preg_split('/[\s,;]+/', $raw) ?: [])));
        }
        if (isset($opts['user-ids']) || isset($opts['user_ids'])) {
            $raw = (string)($opts['user-ids'] ?? $opts['user_ids'] ?? '');
            $payload['user_ids'] = array_values(array_filter(array_map('intval', preg_split('/[\s,;]+/', $raw) ?: [])));
        }
        freesaas_emit_ops(AgentOps::moduleActivateApply($id, $action, $payload));
    }
    if ($sub === 'pin-effective') {
        freesaas_emit_ops(AgentOps::modulePinEffective());
    }
    if ($sub === 'recover-from-example') {
        freesaas_emit_ops(AgentOps::moduleRecoverFromExample());
    }
    if ($sub === 'validate') {
        $id = $args[2] ?? '';
        freesaas_emit_ops(AgentOps::moduleValidate($id !== '' ? $id : null));
    }
    if ($sub === 'dismiss' || $sub === 'undismiss') {
        $id = $args[2] ?? '';
        if ($id === '') {
            Cli::usage("Usage: module {$sub} <id>");
        }
        freesaas_emit_ops(AgentOps::moduleDismiss($id, $sub === 'dismiss'));
    }
    if ($sub === 'bump') {
        $id = $args[2] ?? '';
        if ($id === '') {
            Cli::usage('Usage: module bump <id> [--patch|--minor|--major|--set=x.y.z]');
        }
        $mode = 'patch';
        $set = null;
        if (!empty($opts['major'])) {
            $mode = 'major';
        } elseif (!empty($opts['minor'])) {
            $mode = 'minor';
        } elseif (isset($opts['set']) && (string)$opts['set'] !== '') {
            $mode = 'set';
            $set = (string)$opts['set'];
        } elseif (!empty($opts['patch'])) {
            $mode = 'patch';
        }
        freesaas_emit_ops(AgentOps::moduleBump($id, $mode, $set));
    }
    if ($sub === 'create') {
        $id = $args[2] ?? '';
        if ($id === '') {
            Cli::usage('Usage: module create <id> [--title=…]');
        }
        $title = isset($opts['title']) ? (string)$opts['title'] : '';
        freesaas_emit_ops(AgentOps::moduleCreate($id, $title));
    }
    if ($sub === 'add-migration') {
        $id = $args[2] ?? '';
        $slug = $args[3] ?? '';
        if ($id === '' || $slug === '') {
            Cli::usage('Usage: module add-migration <id> <slug>');
        }
        freesaas_emit_ops(AgentOps::moduleAddMigration($id, $slug));
    }
    Cli::usage('Usage: module list|inspect|install|uninstall --confirm|enable|disable|validate|bump|dismiss|undismiss|create|add-migration …');
}

/** @param array<string, string|bool> $opts */
function freesaas_cmd_migrate(string $sub, array $opts): void
{
    $module = isset($opts['module']) ? trim((string)$opts['module']) : null;
    if ($sub === 'status') {
        freesaas_emit_ops(AgentOps::migrateStatus($module));
    }
    if ($sub === 'run') {
        freesaas_emit_ops(AgentOps::migrateRun($module));
    }
    Cli::usage('Usage: migrate status|run [--module=id] [--format=json]');
}

/** @param array<string, string|bool> $opts */
function freesaas_cmd_db(string $sub, array $opts): void
{
    if ($sub === 'status') {
        freesaas_emit_ops(AgentOps::dbStatus());
    }
    if ($sub === 'dumps' || $sub === 'list') {
        freesaas_emit_ops(AgentOps::dbListDumps());
    }
    if ($sub === 'dump') {
        $label = isset($opts['label']) ? (string)$opts['label'] : null;
        freesaas_emit_ops(AgentOps::dbDump($label));
    }
    if ($sub === 'restore') {
        $file = isset($opts['file']) ? (string)$opts['file'] : '';
        if ($file === '') {
            Cli::usage('Usage: db restore --file=NAME.sql[.gz] [--format=json]');
        }
        freesaas_emit_ops(AgentOps::dbRestore($file));
    }
    if ($sub === 'delete-dump' || $sub === 'dump-delete') {
        $file = isset($opts['file']) ? (string)$opts['file'] : '';
        if ($file === '') {
            Cli::usage('Usage: db delete-dump --file=NAME.sql[.gz] [--format=json]');
        }
        freesaas_emit_ops(AgentOps::dbDeleteDump($file));
    }
    if ($sub === 'check') {
        freesaas_emit_ops(AgentOps::dbCheck());
    }
    if ($sub === 'repair') {
        freesaas_emit_ops(AgentOps::dbRepair());
    }
    if ($sub === 'optimize') {
        freesaas_emit_ops(AgentOps::dbOptimize());
    }
    Cli::usage('Usage: db status|dumps|dump|restore|delete-dump|check|repair|optimize [--file=…] [--label=…] [--format=json]');
}

/** @param array<string, string|bool> $opts */
function freesaas_cmd_locale(string $sub, array $opts): void
{
    if ($sub === 'list') {
        freesaas_emit_ops(AgentOps::localeList());
    }
    if ($sub === 'validate') {
        $loc = isset($opts['locale']) ? (string)$opts['locale'] : null;
        freesaas_emit_ops(AgentOps::localeValidate($loc));
    }
    Cli::usage('Usage: locale list|validate [--locale=xx] [--format=json]');
}

/** @param array<string,mixed> $report */
function freesaas_i18n_text(array $report): void
{
    $lines = [];
    $lines[] = 'locales: ' . implode(', ', $report['locales'] ?? []);
    foreach ($report['totals'] ?? [] as $l => $n) {
        $lines[] = "total {$l}={$n}";
    }
    foreach ($report['only_in'] ?? [] as $label => $keys) {
        $lines[] = "{$label}: " . count($keys);
        foreach (array_slice($keys, 0, 40) as $k) {
            $lines[] = '  ' . $k;
        }
    }
    foreach ($report['missing_used'] ?? [] as $l => $map) {
        $lines[] = "missing used in {$l}: " . count($map);
        $i = 0;
        foreach ($map as $k => $f) {
            $lines[] = "  {$k} ({$f})";
            if (++$i >= 40) {
                break;
            }
        }
    }
    $mj = $report['module_json_missing'] ?? [];
    $lines[] = 'module.json missing labels: ' . count($mj);
    foreach (array_slice($mj, 0, 40) as $row) {
        $lines[] = '  ' . $row['module'] . ' / ' . $row['locale'] . ' / ' . $row['key'];
    }
    $lines[] = 'ok: ' . (!empty($report['ok']) ? 'true' : 'false');
    Cli::emit(implode("\n", $lines) . "\n", !empty($report['ok']) ? Cli::EXIT_OK : Cli::EXIT_FAIL);
}
