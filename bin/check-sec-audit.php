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
 * Deployment profiles, configuration audit and assessment report (module `security`).
 * - profiles load and inherit (healthcare ⊇ personal_data, isolated ⊇ healthcare, standard = no policy);
 * - a dry run changes nothing on disk; apply writes exactly the differing settings, records the profile, is
 *   idempotent, and never sets an "op=ne" setting (the owner's decision);
 * - a setting of a disabled module is skipped, not reported;
 * - the audit judges a profile (fail before apply, no profile.* findings except manual ones after) and its output
 *   (JSON and Markdown) carries no personal data classes;
 * - module.json declares the routes and ops, and the CLI is wired.
 * Works on a temp config (cfg is never touched). No network.
 *
 * Exit: 0 ok, 1 fail
 */
require_once dirname(__DIR__) . '/app/bootstrap.php';
foreach (['SecurityEventsRepository', 'DataClass', 'DataPatterns', 'DataMap', 'AiEgress', 'SecurityPosture', 'SecurityProfiles', 'SecurityAudit', 'SecurityReport', 'SecurityAccess', 'SecurityAdvisor'] as $lib) {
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

$realCfg = Config::path();
$tmp = sys_get_temp_dir() . '/fs-sec-audit-' . bin2hex(random_bytes(4));
mkdir($tmp . '/modules', 0755, true);
$write = static function (string $extra) use ($tmp): void {
    file_put_contents($tmp . '/config.ini', "[app]\nname=t\n[modules]\nllm=1\nmail=0\nbackups=0\n[security]\n" . $extra . "\n");
    Config::load($tmp . '/config.ini');
    SecurityProfiles::reset();
};
$iniState = static fn (): string => md5((string)file_get_contents($tmp . '/config.ini') . '|' . implode('', array_map(static fn (string $f): string => (string)file_get_contents($f), glob($tmp . '/modules/*.ini') ?: [])));

// With the security module on, config changes and profile applications are journaled; keep the journal as it was.
$pdo = Database::pdo();
$pdo->beginTransaction();
try {
    // --- profiles ---------------------------------------------------------------------------------------
    $write('');
    $all = SecurityProfiles::all();
    $assert(array_keys($all) !== [] && isset($all['standard'], $all['personal_data'], $all['healthcare'], $all['isolated']), 'the four profiles load');
    $keys = static fn (string $id): array => array_map(static fn (array $s): string => $s['section'] . '.' . $s['key'], $all[$id]['settings']);
    $assert($all['standard']['settings'] === [], 'standard has no settings (no policy)');
    $assert(array_diff($keys('personal_data'), $keys('healthcare')) === [] && count($keys('healthcare')) > count($keys('personal_data')), 'healthcare extends personal_data');
    $assert(array_diff($keys('healthcare'), $keys('isolated')) === [], 'isolated extends healthcare');
    $assert(SecurityProfiles::current() === 'standard', 'without [security] profile the instance is standard');
    $assert(SecurityProfiles::get('nope') === null && SecurityProfiles::apply('nope', false)['ok'] === false, 'an unknown profile is refused');

    // --- diff / dry run / apply -------------------------------------------------------------------------
    $before = $iniState();
    $dry = SecurityProfiles::apply('healthcare', true);
    $assert($dry['ok'] && $dry['dry_run'] && count($dry['changes']) > 5, 'dry run lists the settings that would change');
    $assert($iniState() === $before && SecurityProfiles::current() === 'standard', 'dry run writes nothing');
    $manualKeys = array_map(static fn (array $r): string => $r['section'] . '.' . $r['key'], $dry['manual']);
    $assert(in_array('llm.oauth_agents_allowed', $manualKeys, true), 'op=ne setting (agents allow-list) is left to the owner');
    $changeKeys = array_map(static fn (array $r): string => $r['section'] . '.' . $r['key'], $dry['changes']);
    $assert(!in_array('backups.encrypt', $changeKeys, true) && !in_array('mail.sends_scope_strict', $changeKeys, true), 'settings of a disabled module are skipped');
    $assert(in_array('security.ai_egress_external', $changeKeys, true) && in_array('security.ai_egress_mode', $changeKeys, true), 'security and llm settings are proposed');

    $audit0 = SecurityAudit::run('healthcare');
    $assert($audit0['verdict'] === 'fail' && $audit0['summary']['fail'] > 5, 'before apply the audit fails the profile');
    $profileFails = array_filter($audit0['checks'], static fn (array $c): bool => str_starts_with($c['id'], 'profile.') && $c['status'] === 'fail');
    $assert(count($profileFails) >= count($dry['changes']) + count($dry['manual']), 'every difference is a finding');

    $applied = SecurityProfiles::apply('healthcare', false);
    $assert($applied['ok'] && !$applied['dry_run'] && count($applied['changes']) === count($dry['changes']), 'apply writes exactly the differing settings');
    $assert(SecurityProfiles::current() === 'healthcare' && Config::get('security', 'ai_egress_mode') === 'enforce' && Config::get('security', 'ai_egress_external') === 'deny', 'apply records the profile and sets the values');
    $assert(Config::get('llm', 'oauth_agents_allowed', null) === null, 'the manual setting was not written');
    $assert(SecurityProfiles::apply('healthcare', false)['changes'] === [], 'apply is idempotent');
    $assert(SecurityProfiles::apply('healthcare', true)['changes'] === [], 'a second dry run has nothing to change');

    $audit1 = SecurityAudit::run();
    $assert($audit1['profile'] === 'healthcare' && $audit1['applied_profile'] === 'healthcare', 'the audit judges the applied profile by default');
    $left = array_values(array_map(static fn (array $c): string => $c['id'], array_filter($audit1['checks'], static fn (array $c): bool => str_starts_with($c['id'], 'profile.') && $c['status'] === 'fail')));
    $assert($left === ['profile.llm.oauth_agents_allowed'], 'only the manual decision is left as a profile finding (' . implode(',', $left) . ')');

    // list setting: order and case do not matter
    Config::set('security', 'ai_egress_block_classes', 'Secret, financial,biometric,health,personal');
    SecurityProfiles::reset();
    $row = array_values(array_filter(SecurityProfiles::diff('healthcare'), static fn (array $r): bool => $r['key'] === 'ai_egress_block_classes'))[0] ?? [];
    $assert(($row['status'] ?? '') === 'match', 'a comma list is compared as a set');

    // --- audit / report content -------------------------------------------------------------------------
    $audit = SecurityAudit::run('standard');
    $ids = array_column($audit['checks'], 'id');
    $assert(count($ids) === count(array_unique($ids)), 'check ids are unique');
    foreach ($audit['checks'] as $c) {
        if (!in_array($c['status'], ['ok', 'warn', 'fail', 'info'], true) || (string)$c['message'] === '' || !isset($c['area'])) {
            $assert(false, 'check ' . $c['id'] . ' is well-formed');
        }
    }
    $assert(array_sum($audit['summary']) === count($audit['checks']), 'the summary adds up');
    $md = SecurityReport::markdown($audit);
    $assert(str_contains($md, '# ') && str_contains($md, '`standard`') && str_contains($md, '|---|'), 'the report is Markdown with the profile and the table');
    $dump = SecurityReport::json($audit) . "\n" . $md;
    $found = array_diff(array_keys(DataClass::detect($dump)), ['internal', 'public']);
    $assert($found === [], 'the audit output carries no personal data classes (' . implode(',', $found) . ')');
    $assert(preg_match('/(passw|secret|token)\s*[=:]\s*\S{8,}/i', $dump) !== 1, 'the audit output carries no credentials');

    // --- access page, exports, advisor ------------------------------------------------------------------
    EventBus::on('security.access.collect', static function ($p) {
        $p['sections'][] = ['id' => 't.ok', 'owner' => 't', 'title' => 'T', 'columns' => ['a'], 'rows' => [['b']]];
        $p['sections'][] = ['id' => 't.bad', 'title' => 'no columns or rows'];

        return $p;
    });
    $acc = SecurityAccess::build(30);
    $accIds = array_column($acc['sections'], 'id');
    $assert($accIds[0] === 'security.platform' && in_array('t.ok', $accIds, true) && !in_array('t.bad', $accIds, true), 'access: own section first, providers appended, malformed ones dropped');
    $accDump = json_encode($acc, JSON_UNESCAPED_UNICODE) ?: '';
    $tok = class_exists('AgentAuth', false) ? AgentAuth::configuredToken() : '';
    $assert($tok === '' || !str_contains($accDump, $tok), 'access: the agent token value is never shown');
    foreach ($acc['exports'] as $r) {
        if (strncmp($r['type'], 'export.', 7) !== 0) {
            $assert(false, 'access: only export.* types are summarised');
        }
    }
    foreach ([
        'modules/core/pages/db.php' => 'export.db_dump',
        'app/agent_http.php' => 'export.db_dump',
        'modules/bi/lib/BiXlsxExport.php' => 'export.xlsx',
        'modules/audio/pages/play.php' => 'export.audio',
        'modules/core/pages/modules_export.php' => 'export.module_package',
        'modules/ai_employees/pages/connection_pack.php' => 'export.ai_employee',
        'modules/ai_employees/pages/export.php' => 'export.ai_employee',
    ] as $file => $type) {
        $assert(str_contains((string)file_get_contents($root . '/' . $file), "'" . $type . "'"), 'export journaled: ' . $file);
    }
    foreach (['modules/llm/lib/LlmSecurityAccess.php', 'modules/ai_employees/lib/AiEmpSecurityAccess.php'] as $file) {
        $src = (string)file_get_contents($root . '/' . $file);
        $assert($src !== '' && !preg_match('/token_hash|secret_hash|client_secret|\bSELECT\s+\*/i', $src), 'access provider selects no secrets: ' . $file);
    }

    foreach (glob($tmp . '/modules/*.ini') ?: [] as $ini) {
        @unlink($ini); // settings applied above live in the module ini; start from a clean slate
    }
    $write('');
    $a0 = SecurityAdvisor::collect(['items' => []]);
    $assert($a0['items'] === [], 'advisor: no profile applied, no drift item');
    $write('profile=healthcare');
    $a1 = SecurityAdvisor::collect(['items' => []]);
    $drift = $a1['items'][0] ?? [];
    $assert(($drift['id'] ?? '') === 'security.profile_drift' && ($drift['severity'] ?? '') === 'warn' && (string)($drift['why'] ?? '') !== '' && (string)($drift['risk'] ?? '') !== '' && ($drift['href'] ?? '') === '/advisor?tab=audit', 'advisor: profile drift item is complete');
    $steps = SecurityAdvisor::deepSteps(['steps' => []])['steps'];
    $assert(count($steps) === 1 && $steps[0]['id'] === 'security.audit' && is_array(($steps[0]['run'])()), 'advisor: the deep step runs the audit and returns items');
    $write('');

    // --- wiring -----------------------------------------------------------------------------------------
    $meta = json_decode((string)file_get_contents($root . '/modules/security/module.json'), true) ?: [];
    $adv = json_decode((string)file_get_contents($root . '/modules/advisor/module.json'), true) ?: [];
    $ops = [];
    foreach (array_merge($meta['agent']['ops'] ?? [], $adv['agent']['ops'] ?? []) as $op) {
        $ops[$op['id']] = $op;
    }
    $assert(isset($ops['security.audit']) && ($ops['security.audit']['side_effect'] ?? '') === 'read' && ($ops['security.audit']['path'] ?? '') === '/advisor', 'agent op security.audit is declared (read) on /advisor');
    $assert(isset($ops['security.profile.apply']) && ($ops['security.profile.apply']['capability'] ?? '') === 'SUPERADMIN_ACCESS' && ($ops['security.profile.apply']['assistant'] ?? true) === false, 'applying a profile is director-only and not offered to the assistant');
    $assert(!in_array('/security/audit', $meta['routes']['pages'] ?? [], true) && !in_array('/security/access', $meta['routes']['pages'] ?? [], true) && in_array('/security/profile', $meta['routes']['pages'] ?? [], true), 'old audit and access pages are gone; profile apply stays');
    $assert(isset($ops['security.access']) && ($ops['security.access']['side_effect'] ?? '') === 'read' && ($ops['security.access']['path'] ?? '') === '/advisor', 'agent op security.access is declared (read) on /advisor');
    $assert(in_array('security.access.collect', $meta['hooks']['publish'] ?? [], true) && in_array('advisor.collect', $meta['hooks']['subscribe'] ?? [], true), 'hooks: access.collect published, advisor subscribed');
    $assert(is_file($root . '/modules/security/lib/SecurityCli.php')
        && str_contains((string)file_get_contents($root . '/modules/security/bootstrap.php'), 'SecurityCli::register()'), 'the security module registers the CLI command');
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    Config::load($realCfg);
    SecurityProfiles::reset();
    foreach (array_merge(glob($tmp . '/modules/*') ?: [], glob($tmp . '/*') ?: []) as $f) {
        @unlink($f);
    }
    @rmdir($tmp . '/modules');
    @rmdir($tmp);
}

if ($failed > 0) {
    echo "\n{$failed} check(s) FAILED\n";
    exit(1);
}
echo "\nAll sec-audit checks passed\n";
exit(0);
