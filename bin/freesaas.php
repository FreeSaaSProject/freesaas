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
        case 'cron':
            freesaas_cmd_cron($sub, $opts);
            break;
        case 'user':
            freesaas_cmd_user($sub, $args, $opts);
            break;
        case 'package':
            freesaas_cmd_package($sub, $opts);
            break;
        case 'secrets':
            freesaas_cmd_secrets($sub, $opts);
            break;
        case 'agent':
            freesaas_cmd_agent($sub, $args, $opts);
            break;
        default:
            if (!Cli::dispatch($cmd, $args, $opts)) {
                Cli::usage("Unknown command: {$cmd}\n\n" . freesaas_cli_help());
            }
    }
} catch (Throwable $e) {
    Cli::fail($e->getMessage(), Cli::EXIT_FAIL);
}

function freesaas_cli_help(): string
{
    $text = <<<TXT
FreeSaaS CLI (HTTP: GET/POST /agent/* + header X-FreeSaaS-Agent-Token)

  system status [--format=json]
  bootstrap --login=… --password=… [--name=…] [--agent-token=…] [--modules=a,b] [--format=json]
  bootstrap-from-backup --url=…|--file=… [--passphrase=…] [--no-migrate]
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
  module prune-disabled [--confirm] [--module=id]   remove folders of disabled modules; tables stay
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
  cron tick [--job=id] [--force] [--format=json]
  user unlock <login> [--format=json]
  user login-link <login> [--ttl=15] [--format=json]
  user logout-all <login> [--format=json]
  user hash-audit [--format=json]
  secrets status [--format=json]              key + how many stored credentials are sealed (enc:v1:) vs plain
  secrets seal|unseal [--apply] [--format=json]   dry-run unless --apply; ini keys + DB columns from module.json data.sealed
  package import --file=path.zip [--format=json]
  package export --kind=module|theme|appearance_pack --id=… [--out=path.zip] [--format=json]
  agent catalog [--format=json]
  agent GET|POST /agent/… [--key=value] [--format=json]
TXT;
    $extra = Cli::helpText();
    if ($extra !== '') {
        $text .= "\n" . $extra;
    }

    return $text;
}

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

/**
 * Call a registered Surface A module op (same handlers as HTTP /agent/*).
 *
 * @param list<string> $args
 * @param array<string, string|bool> $opts
 */
function freesaas_cmd_agent(string $sub, array $args, array $opts): void
{
    if ($sub === 'catalog' || $sub === '') {
        freesaas_emit_ops(AgentOps::catalog());
        return;
    }
    $method = strtoupper($sub);
    $path = trim((string)($args[2] ?? ''));
    if (!in_array($method, ['GET', 'POST'], true) || $path === '') {
        Cli::usage("Usage:\n  agent catalog [--format=json]\n  agent GET|POST /agent/… [--key=value] [--format=json]");
    }
    $input = [];
    foreach ($opts as $k => $v) {
        if ($k === 'format' || $k === 'json') {
            continue;
        }
        $val = $v === true ? '1' : $v;
        $input[$k] = $val;
        $under = str_replace('-', '_', (string)$k);
        if ($under !== $k && !array_key_exists($under, $input)) {
            $input[$under] = $val;
        }
    }
    freesaas_emit_ops(AgentOps::dispatchCliModuleOp($path, $method, $input));
}

/** @param array<string,mixed> $r */
function freesaas_emit_ops(array $r): void
{
    Cli::emitOps($r);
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
    if ($sub === 'prune-disabled' || $sub === 'prune_disabled') {
        $confirm = !empty($opts['confirm']);
        $only = isset($opts['module']) ? trim((string)$opts['module']) : '';
        freesaas_emit_ops(AgentOps::modulePruneDisabled($confirm, $only !== '' ? $only : null));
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
