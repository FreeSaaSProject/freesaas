#!/usr/bin/env php
<?php
declare(strict_types=1);

if (!is_dir(dirname(__DIR__) . "/modules/security")) {
    echo "SKIP modules/security is not on disk\n";
    exit(0);
}
if (!is_dir(dirname(__DIR__) . "/modules/llm")) {
    echo "SKIP modules/llm is not on disk\n";
    exit(0);
}

/**
 * Security event journal (module `security`): repository, listeners for the generic platform events,
 * retention, emit points. Rows are written inside a transaction that is rolled back; the journal table
 * itself is created idempotently (migration 001) because the module may be disabled on this machine.
 *
 * Exit: 0 ok, 1 fail
 */
require_once dirname(__DIR__) . '/app/bootstrap.php';
foreach (['SecurityAuditFile', 'JournalStore', 'SecurityEventsRepository', 'SecurityJournal', 'SecurityPosture', 'DataClass', 'DataPatterns', 'DataMap', 'AiEgress', 'SecurityListeners'] as $lib) {
    require_once dirname(__DIR__) . '/modules/security/lib/' . $lib . '.php';
}

$failed = 0;
$assert = static function (bool $ok, string $msg) use (&$failed): void {
    if ($ok) {
        echo "OK  {$msg}\n";

        return;
    }
    echo "FAIL {$msg}\n";
    $failed++;
};
$root = dirname(__DIR__);
/** Run $fn with only the module's own listeners attached for $event (isolates from other subscribers). */
$withListener = static function (string $event, callable $listener, callable $fn) {
    return EventBus::without([$event], static function () use ($event, $listener, $fn) {
        EventBus::on($event, $listener);

        return $fn();
    });
};

if (!Database::tableExists('base_journal')) {
    (require $root . '/modules/security/migrations/001_create_security_events.php')(Database::pdo());
    (require $root . '/modules/security/migrations/002_security_events_uid.php')(Database::pdo());
}
(require $root . '/modules/security/migrations/003_unified_journal.php')(Database::pdo());
Database::clearSchemaCache();
$assert(SecurityEventsRepository::tableReady(), 'migration creates base_journal');
$assert(Database::columnExists('base_journal', 'uid'), 'journal keeps uid for the off-database copy');
$assert(!Database::tableExists('base_security_events'), 'migration drops base_security_events');
$auditTmp = sys_get_temp_dir() . '/fs-sec-audit-' . bin2hex(random_bytes(4));
SecurityAuditFile::useDir($auditTmp);

$pdo = Database::pdo();
$pdo->beginTransaction();
try {
    $marker = 'sec-test-' . bin2hex(random_bytes(3));

    $assert(SecurityEventsRepository::log(['type' => 'test.alpha', 'severity' => 'warn', 'user_id' => 0, 'ip' => '203.0.113.7', 'data' => ['marker' => $marker, 'n' => 2]]), 'log: row is stored');
    $assert(!SecurityEventsRepository::log(['type' => '', 'severity' => 'info']), 'log: empty type is refused');
    SecurityEventsRepository::log(['type' => 'test.beta', 'severity' => 'bogus', 'data' => ['marker' => $marker]]);
    SecurityEventsRepository::log(['type' => 'other.gamma', 'severity' => 'alert', 'data' => ['marker' => $marker]]);

    $all = SecurityEventsRepository::list(['type' => 'test.'], ['limit' => 100]);
    $mine = array_values(array_filter($all['items'], static fn (array $r): bool => ($r['data']['marker'] ?? '') === $marker));
    $assert(count($mine) === 2, 'list: family prefix "test." returns both test.* rows and not other.*');
    $types = array_column($mine, 'type');
    sort($types);
    $assert($types === ['test.alpha', 'test.beta'], 'list: type family matches exactly');
    $beta = array_values(array_filter($mine, static fn (array $r): bool => $r['type'] === 'test.beta'))[0] ?? [];
    $assert(($beta['severity'] ?? '') === 'info', 'log: unknown severity is stored as info');
    $alpha = array_values(array_filter($mine, static fn (array $r): bool => $r['type'] === 'test.alpha'))[0] ?? [];
    $assert(($alpha['ip'] ?? '') === '203.0.113.7' && ($alpha['data']['n'] ?? 0) === 2, 'list: ip and data round-trip');

    $exact = SecurityEventsRepository::list(['type' => 'other.gamma'], ['limit' => 100]);
    $assert(count(array_filter($exact['items'], static fn (array $r): bool => ($r['data']['marker'] ?? '') === $marker)) === 1, 'list: exact type filter');
    $sev = SecurityEventsRepository::list(['severity' => 'alert'], ['limit' => 200]);
    $assert(count(array_filter($sev['items'], static fn (array $r): bool => ($r['data']['marker'] ?? '') === $marker)) === 1, 'list: severity filter');
    $none = SecurityEventsRepository::list(['type' => 'test.nonexistent'], ['limit' => 10]);
    $assert($none['total'] === 0, 'list: unknown type yields nothing');
    $inj = SecurityEventsRepository::list(['type' => "x' OR 1=1 --"], ['limit' => 10]);
    $assert($inj['total'] === 0, 'list: SQL metacharacters in the type filter are inert');
    $wild = SecurityEventsRepository::list(['type' => '%.'], ['limit' => 10]);
    $assert($wild['total'] === 0, 'list: LIKE wildcards in a family prefix are escaped');
    $future = SecurityEventsRepository::list(['date_from' => date('Y-m-d', time() + 86400 * 2)], ['limit' => 10]);
    $assert($future['total'] === 0, 'list: date_from in the future yields nothing');
    $assert(SecurityEventsRepository::normalizeYmd('2026-02-30') === '' && SecurityEventsRepository::normalizeYmd('2026-02-10') === '2026-02-10', 'normalizeYmd validates dates');

    $sum = SecurityEventsRepository::summary(7);
    $assert(in_array('test.alpha', array_column($sum, 'type'), true), 'summary: includes recent types');
    $vals = SecurityEventsRepository::filterValues([]);
    $assert(in_array('test.alpha', $vals['types'], true), 'filterValues: lists types present');

    // defence at the sink: secret-looking keys never reach the table, whoever the emitter was
    SecurityEventsRepository::log(['type' => 'test.redact', 'data' => ['marker' => $marker, 'api_key' => 'sk-should-not-be-stored', 'nested' => ['password' => 'x', 'ok' => 1], 'long' => str_repeat('я', 500)]]);
    $red = SecurityEventsRepository::list(['type' => 'test.redact'], ['limit' => 5]);
    $blob = json_encode($red['items'], JSON_UNESCAPED_UNICODE);
    $assert(strpos((string)$blob, 'sk-should-not-be-stored') === false && strpos((string)$blob, '"password":"x"') === false, 'sink: secret-looking keys are redacted');
    $assert(mb_strlen((string)($red['items'][0]['data']['long'] ?? ''), 'UTF-8') === 300, 'sink: long strings are cut');

    // retention
    $pdo->prepare("UPDATE base_journal SET created_at = DATE_SUB(NOW(), INTERVAL 400 DAY) WHERE stream = 'security' AND type = 'test.beta'")->execute();
    $purged = SecurityEventsRepository::purge(365);
    $left = SecurityEventsRepository::list(['type' => 'test.'], ['limit' => 100]);
    $leftMine = array_filter($left['items'], static fn (array $r): bool => ($r['data']['marker'] ?? '') === $marker);
    $assert($purged >= 1 && count($leftMine) >= 1 && !in_array('test.beta', array_column($leftMine, 'type'), true), 'purge: removes entries older than retention, keeps recent ones');
    $assert(SecurityEventsRepository::retentionDays() === 365, 'retention: default is 365 days');

    // listeners: generic events announced by the platform
    SecurityListeners::onLogin(['user_id' => 0, 'login' => $marker]);
    SecurityListeners::onLogout(['user_id' => 0]);
    SecurityListeners::onEpochBumped(['user_id' => 987654, 'epoch' => 3]);
    $auth = SecurityEventsRepository::list(['type' => 'auth.'], ['limit' => 200]);
    $authTypes = array_column($auth['items'], 'type');
    $assert(in_array('auth.login', $authTypes, true) && in_array('auth.logout', $authTypes, true), 'listeners: login and logout are journaled');
    $rev = array_values(array_filter($auth['items'], static fn (array $r): bool => $r['type'] === 'auth.sessions_revoked' && ($r['data']['target_user_id'] ?? 0) === 987654));
    $assert(count($rev) === 1 && $rev[0]['severity'] === 'warn' && ($rev[0]['data']['epoch'] ?? 0) === 3, 'listeners: epoch bump is journaled as sessions_revoked');

    $withListener('security.event', [SecurityListeners::class, 'onSecurityEvent'], static function () use ($marker): void {
        EventBus::emit('security.event', ['type' => 'Test.Generic!', 'severity' => 'alert', 'user_id' => 0, 'data' => ['marker' => $marker]]);
        EventBus::emit('security.event', ['type' => '   ', 'data' => []]);
    });
    $gen = SecurityEventsRepository::list(['type' => 'test.generic'], ['limit' => 5]);
    $assert($gen['total'] === 1 && $gen['items'][0]['severity'] === 'alert', 'security.event: any module can report a fact; type is normalised, empty type is dropped');

    // login failures: the platform only announces
    $withListener('core.auth.login_failed', [SecurityListeners::class, 'onLoginFailed'], static function () use ($marker): void {
        EventBus::emit('core.auth.login_failed', ['login' => 'no-such-login-' . $marker, 'status' => 'bad_credentials']);
    });
    $lf = SecurityEventsRepository::list(['type' => 'auth.login_failed'], ['limit' => 20])['items'];
    $unknown = array_values(array_filter($lf, static fn (array $r): bool => isset($r['data']['login_hash'])));
    $assert(count($unknown) >= 1 && !isset($unknown[0]['data']['login']) && strpos((string)json_encode($lf), $marker) === false, 'login failure: an unknown login is stored only as a short hash');
    $existing = $pdo->query('SELECT login FROM base_users LIMIT 1')->fetchColumn();
    if (is_string($existing) && $existing !== '') {
        $withListener('core.auth.login_failed', [SecurityListeners::class, 'onLoginFailed'], static function () use ($existing): void {
            EventBus::emit('core.auth.login_failed', ['login' => $existing, 'status' => 'locked']);
        });
        $lf = SecurityEventsRepository::list(['type' => 'auth.login_failed', 'severity' => 'alert'], ['limit' => 20])['items'];
        $real = array_values(array_filter($lf, static fn (array $r): bool => ($r['data']['login'] ?? '') === $existing));
        $assert(count($real) >= 1 && ($real[0]['data']['target_user_id'] ?? 0) > 0, 'login failure: a real account is recorded with its id; lockout is an alert');
    }

    // agent token failures
    SecurityListeners::onAgentAuthFailed(['path' => '/agent/x', 'throttled' => false, 'window_sec' => 900]);
    SecurityListeners::onAgentAuthFailed(['path' => '/agent/y', 'throttled' => true, 'window_sec' => 900]);
    $ag = SecurityEventsRepository::list(['type' => 'agent.'], ['limit' => 20])['items'];
    $byPath = [];
    foreach ($ag as $r) {
        $byPath[(string)($r['data']['path'] ?? '')] = $r;
    }
    $assert(($byPath['/agent/x']['type'] ?? '') === 'agent.auth_failed' && ($byPath['/agent/x']['severity'] ?? '') === 'warn', 'agent: a failed token is a warning');
    $assert(($byPath['/agent/y']['type'] ?? '') === 'agent.throttled' && ($byPath['/agent/y']['severity'] ?? '') === 'alert', 'agent: the throttling failure is an alert');

    // oauth + module toggles
    SecurityListeners::onOauthRegistered(['client_id' => 'c1', 'client_name' => 'Tool', 'public' => 1]);
    SecurityListeners::onDcrDenied(['reason' => 'rate_limit']);
    SecurityListeners::onModuleToggled(['module' => 'demo', 'enabled' => 1]);
    $misc = SecurityEventsRepository::list(['type' => 'oauth.'], ['limit' => 20])['items'];
    $assert(in_array('oauth.client_registered', array_column($misc, 'type'), true) && in_array('oauth.dcr_denied', array_column($misc, 'type'), true), 'oauth: registration and denial are journaled');
    $assert(SecurityEventsRepository::list(['type' => 'module.toggled'], ['limit' => 5])['total'] >= 1, 'module toggles are journaled');

    // policy changes through Config::set (temp config, restored afterwards)
    $realCfg = Config::path();
    $tmp = sys_get_temp_dir() . '/fs-sec-events-' . bin2hex(random_bytes(4));
    mkdir($tmp . '/modules', 0755, true);
    file_put_contents($tmp . '/config.ini', "[app]\nname=t\nlogin_uniform_errors=0\n");
    try {
        Config::load($tmp . '/config.ini');
        $withListener('core.config.changed', [SecurityListeners::class, 'onConfigChanged'], static function (): void {
            Config::set('app', 'login_uniform_errors', '1');
            Config::set('app', 'login_uniform_errors', '1');   // unchanged: no event
            Config::set('app', 'name', 'renamed');             // not a watched key
        });
        $pol = SecurityEventsRepository::list(['type' => 'policy.changed'], ['limit' => 50])['items'];
        // Other checks in the same smoke run may already have journaled this key; count only this change.
        $mineP = array_values(array_filter($pol, static fn (array $r): bool => ($r['data']['key'] ?? '') === 'login_uniform_errors' && ($r['data']['from'] ?? '') === '0' && ($r['data']['to'] ?? '') === '1'));
        $assert(count($mineP) === 1 && $mineP[0]['severity'] === 'warn', 'policy: one event for a watched key that really changed');
        $assert(($mineP[0]['data']['from'] ?? '') === '0' && ($mineP[0]['data']['to'] ?? '') === '1', 'policy: event records key, old and new value');
        $assert(count(array_filter($pol, static fn (array $r): bool => ($r['data']['key'] ?? '') === 'name')) === 0, 'policy: other keys are not journaled');
    } finally {
        if ($realCfg !== '') {
            Config::load($realCfg);
        }
        @unlink($tmp . '/config.ini');
        @rmdir($tmp . '/modules');
        @rmdir($tmp);
    }
    $assert(SecurityListeners::isWatchedConfig('security', 'ai_egress_mode') && SecurityListeners::isWatchedConfig('security', 'ai_egress_external') && !SecurityListeners::isWatchedConfig('app', 'name'), 'policy: watch list covers the egress keys and not arbitrary keys');
    $assert(!SecurityListeners::isWatchedConfig('llm', 'profiles') && !SecurityListeners::isWatchedConfig('app', 'agent_token'), 'policy: secret-bearing keys are never watched');

    // module validate hook
    $v = SecurityListeners::onModuleValidate(['module' => 'nonexistent_x', 'manifest' => ['data' => ['tables' => ['base_x' => ['a' => 'bogus']]]], 'errors' => [], 'warnings' => []]);
    $assert(count($v['errors']) === 1, 'core.module.validate: an unknown class in the data section is an error');

    // posture is read-only and well-formed
    $posture = SecurityPosture::items();
    $assert($posture !== [] && isset($posture[0]['status']) && in_array($posture[0]['status'], ['ok', 'partial', 'attention'], true), 'posture: items carry a status');
} finally {
    $pdo->rollBack();
}

// Audit file lives outside the rolled-back transaction.
$v = SecurityAuditFile::verify();
$assert($v['ok'] && $v['lines'] > 0, 'audit file: chain verifies after journal writes');
$lines = file(SecurityAuditFile::logPath(), FILE_IGNORE_NEW_LINES) ?: [];
$assert($lines !== [], 'audit file: has lines');
$last = json_decode((string)end($lines), true);
$uid = is_array($last) ? (string)($last['uid'] ?? '') : '';
$assert($uid !== '', 'audit file: last line has uid');
$dropUid = static function (string $uid) use ($pdo): void {
    $st = $pdo->prepare('SELECT id FROM base_journal WHERE uid = ?');
    $st->execute([$uid]);
    $id = (int)$st->fetchColumn();
    if ($id > 0) {
        $pdo->prepare('DELETE FROM base_journal_detail WHERE journal_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM base_journal WHERE id = ?')->execute([$id]);
    }
};
$dropUid($uid);
$assert(SecurityAuditFile::needsRehydrate(), 'audit file: missing head row is detected');
$n = SecurityJournal::reconcile();
$st = $pdo->prepare('SELECT type FROM base_journal WHERE uid = ?');
$st->execute([$uid]);
$assert($n >= 1 && is_string($st->fetchColumn()), 'audit file: reconcile writes the missing row back');
foreach ($lines as $line) {
    $rec = json_decode((string)$line, true);
    if (is_array($rec) && isset($rec['uid'])) {
        $dropUid((string)$rec['uid']);
    }
}

$tamper = $lines;
$tamper[count($tamper) - 1] = preg_replace('/"hash":"[a-f0-9]+"/', '"hash":"' . str_repeat('0', 64) . '"', (string)$tamper[count($tamper) - 1]) ?? '';
file_put_contents(SecurityAuditFile::logPath(), implode("\n", $tamper) . "\n");
$bad = SecurityAuditFile::verify();
$assert(!$bad['ok'], 'audit file: a changed hash breaks the chain');

DbJournal::reset();
$assert(DbJournal::isJournalTable('base_journal') && DbJournal::isJournalTable('base_journal_detail'), 'journal tables: unified journal is declared');
$dropFailed = false;
try {
    DbMaint::dropTables(['base_journal']);
} catch (Throwable $e) {
    $dropFailed = true;
}
$assert($dropFailed && Database::tableExists('base_journal'), 'drop: a journal table is refused and still exists');
$pdo->exec("DELETE d FROM base_journal_detail d INNER JOIN base_journal j ON j.id = d.journal_id WHERE j.type = 'db.drop.denied' AND j.created_at >= DATE_SUB(NOW(), INTERVAL 2 MINUTE)");
$pdo->exec("DELETE FROM base_journal WHERE type = 'db.drop.denied' AND created_at >= DATE_SUB(NOW(), INTERVAL 2 MINUTE)");

foreach (glob($auditTmp . '/*') ?: [] as $f) {
    @unlink($f);
}
@rmdir($auditTmp);
SecurityAuditFile::useDir(null);

// Static wiring of the announcing side
$agentAuth = (string)file_get_contents($root . '/app/AgentAuth.php');
$assert(strpos($agentAuth, "'core.agent.auth_failed'") !== false, 'wiring: AgentAuth announces failed tokens');
$authSrc = (string)file_get_contents($root . '/app/Auth.php');
$assert(strpos($authSrc, "'core.auth.login_failed'") !== false, 'wiring: Auth announces failed sign-ins');
$cfgSrc = (string)file_get_contents($root . '/app/Config.php');
$assert(strpos($cfgSrc, "'core.config.changed'") !== false && strpos($cfgSrc, "'core.module.toggled'") !== false, 'wiring: Config announces setting changes and module toggles');
$reg = (string)file_get_contents($root . '/modules/llm/pages/oauth_register.php');
$assert(substr_count($reg, "EventBus::emit('llm.oauth.") === 4, 'wiring: DCR registration and denials are announced');
$boot = (string)file_get_contents($root . '/modules/security/bootstrap.php');
foreach (['security.event', 'core.auth.login_failed', 'core.agent.auth_failed', 'core.config.changed', 'core.module.toggled', 'core.module.validate', 'llm.request.guard', 'llm.oauth.client_registered', 'llm.oauth.dcr_denied'] as $ev) {
    $assert(strpos($boot, "'{$ev}'") !== false, "wiring: module subscribes to {$ev}");
}
$assert(strpos($boot, "'security.purge'") !== false, 'wiring: module registers the purge job');
$manifest = json_decode((string)file_get_contents($root . '/modules/security/module.json'), true);
$subscribed = (array)($manifest['hooks']['subscribe'] ?? []);
$assert(array_diff(['llm.request.guard', 'core.config.changed', 'core.auth.login_failed'], $subscribed) === [], 'manifest: hooks.subscribe lists the events');
$ops = array_column((array)($manifest['agent']['ops'] ?? []), null, 'id');
$assert(($ops['security.events']['permission'] ?? '') === 'security.view' && ($ops['security.events']['side_effect'] ?? '') === 'read', 'manifest: the journal op is read-only and permission-gated');
$assert(($ops['security.patterns.save']['capability'] ?? '') === 'SUPERADMIN_ACCESS' && ($ops['security.patterns.save']['assistant'] ?? true) === false, 'manifest: rule editing is director-only and not offered to the in-system assistant');

exit($failed > 0 ? 1 : 0);
