#!/usr/bin/env php
<?php
declare(strict_types=1);

if (!is_dir(dirname(__DIR__) . "/modules/llm")) {
    echo "SKIP modules/llm is not on disk\n";
    exit(0);
}
require_once dirname(__DIR__) . '/app/bootstrap.php';
if (!ModuleManager::isEnabled('llm') || !ModuleManager::isEnabled('assistant')) {
    echo "SKIP llm or assistant disabled\n";
    exit(0);
}

/**
 * What OAuth/MCP bearers may do with product tools (`OAuthOpScope`, [llm] oauth_superadmin_ops,
 * oauth_deny_classes / _modules / _ops):
 * - default (no keys) changes nothing;
 * - SUPERADMIN_ACCESS ops, denied modules/classes/ops are hidden from the catalog and refused on call;
 * - only calls that carry an OAuth bearer are narrowed — the staff UI / in-app assistant are not;
 * - the assistant exposes the two generic hooks the policy relies on.
 * Config is a temp file (restored in finally).
 *
 * Exit: 0 ok, 1 fail
 */
require_once dirname(__DIR__) . '/app/bootstrap.php';
foreach (['OAuthServer', 'OAuthClientsRepository', 'OAuthTokensRepository', 'OAuthAgentPolicy', 'BearerAuth', 'OAuthOpScope'] as $lib) {
    require_once dirname(__DIR__) . '/modules/llm/lib/' . $lib . '.php';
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

$realCfg = Config::path();
$tmp = sys_get_temp_dir() . '/fs-sec-opscope-' . bin2hex(random_bytes(4));
mkdir($tmp . '/modules', 0755, true);
$cfg = static function (string $llm) use ($tmp): void {
    @unlink($tmp . '/modules/llm.ini');
    file_put_contents($tmp . '/config.ini', "[app]\nname=t\n[llm]\n" . $llm . "\n");
    Config::load($tmp . '/config.ini');
};
$ops = [
    ['id' => 'clients.list', 'module' => 'clients', 'capability' => ''],
    ['id' => 'docs.get', 'module' => 'docs', 'capability' => ''],
    ['id' => 'audio.records', 'module' => 'audio', 'capability' => ''],
    ['id' => 'ledger.moves', 'module' => 'ledger', 'capability' => ''],
    ['id' => 'core.modules.install', 'module' => 'core', 'capability' => 'SUPERADMIN_ACCESS'],
    ['id' => 'core.users.update', 'module' => 'core', 'capability' => ''],
    ['id' => 'updates.apply', 'module' => 'updates', 'capability' => 'SUPERADMIN_ACCESS'],
];
$ids = static fn (array $rows): array => array_column($rows, 'id');
$bearer = ['user_id' => 1, 'client_id' => 'fs_test', 'scope' => 'ops.read ops.write'];

try {
    // Source guards: the hooks exist in the assistant and are subscribed by llm.
    $root = dirname(__DIR__);
    $tools = (string)file_get_contents($root . '/modules/assistant/lib/AssistantTools.php');
    $assert(str_contains($tools, "'assistant.tools.catalog'") && str_contains($tools, "'assistant.tool.guard'"), 'assistant publishes the catalog and guard hooks');
    $assert(substr_count($tools, "'assistant.tool.guard'") === 1, 'guard hook is emitted exactly once (invokeOpMeta)');
    $boot = (string)file_get_contents($root . '/modules/llm/bootstrap.php');
    $assert(str_contains($boot, "'assistant.tools.catalog', [OAuthOpScope::class") && str_contains($boot, "'assistant.tool.guard', [OAuthOpScope::class"), 'llm subscribes to both hooks');

    // Default: nothing changes.
    $cfg('');
    $assert(!OAuthOpScope::restricted(), 'no keys = unrestricted (legacy)');
    $assert(array_map(static fn (array $o): string => OAuthOpScope::denyReason($o), $ops) === array_fill(0, count($ops), ''), 'default: every op is open');

    // Reasons.
    $cfg("oauth_superadmin_ops=deny");
    $assert(OAuthOpScope::denyReason($ops[4]) === 'superadmin_op' && OAuthOpScope::denyReason($ops[6]) === 'superadmin_op', 'superadmin=deny: SUPERADMIN_ACCESS ops are closed');
    $assert(OAuthOpScope::denyReason($ops[0]) === '' && OAuthOpScope::denyReason($ops[5]) === '', 'superadmin=deny: ordinary ops stay open');

    $cfg("oauth_deny_classes=health,biometric,bogus");
    $assert(OAuthOpScope::denyClasses() === ['health', 'biometric'], 'unknown class is dropped');
    $assert(OAuthOpScope::denyReason($ops[1]) === 'class_denied' && OAuthOpScope::denyReason($ops[2]) === 'class_denied', 'class=health,biometric: docs and audio are closed');
    $assert(OAuthOpScope::denyReason($ops[0]) === '' && OAuthOpScope::denyReason($ops[3]) === '', 'class=health,biometric: clients (personal) and ledger stay open');
    $cfg("oauth_deny_classes=secret");
    $assert(OAuthOpScope::denyReason($ops[5]) === '' && OAuthOpScope::denyReason($ops[4]) === '', 'class: module core is exempt');

    $cfg("oauth_deny_modules=ledger, Docs");
    $assert(OAuthOpScope::denyReason($ops[3]) === 'module_denied' && OAuthOpScope::denyReason($ops[1]) === 'module_denied', 'modules: ids are case-insensitive and comma-separated');

    $cfg("oauth_deny_ops=core.users.,updates.apply");
    $assert(OAuthOpScope::denyReason($ops[5]) === 'op_denied', 'ops: prefix with a trailing dot matches');
    $assert(OAuthOpScope::denyReason($ops[6]) === 'op_denied', 'ops: exact id matches');
    $assert(OAuthOpScope::denyReason($ops[4]) === '', 'ops: a sibling outside the prefix is open');
    $assert(OAuthOpScope::denyReason(['id' => 'core.usersx.get', 'module' => 'core']) === '', 'ops: prefix is not a substring match');

    // Hooks: only bearer calls are narrowed.
    $cfg("oauth_superadmin_ops=deny\noauth_deny_modules=ledger");
    $denied = [];
    EventBus::without(['llm.oauth.tool_denied'], static function () use (&$denied, $assert, $ops, $ids, $bearer): void {
        EventBus::on('llm.oauth.tool_denied', static function ($p) use (&$denied) {
            $denied[] = $p;

            return $p;
        });
        unset($GLOBALS['freesaas_oauth_ctx']);
        $staff = OAuthOpScope::onCatalog(['ops' => $ops]);
        $assert(count($staff['ops']) === count($ops), 'staff UI / assistant (no bearer): catalog is untouched');
        $g = OAuthOpScope::onGuard(['op' => $ops[4], 'allow' => true, 'error' => '']);
        $assert($g['allow'] === true && $denied === [], 'staff UI / assistant (no bearer): guard allows');

        $GLOBALS['freesaas_oauth_ctx'] = $bearer;
        try {
            $cat = OAuthOpScope::onCatalog(['ops' => $ops]);
            $assert($ids($cat['ops']) === ['clients.list', 'docs.get', 'audio.records', 'core.users.update'], 'bearer: catalog loses superadmin ops and denied modules');
            $g = OAuthOpScope::onGuard(['op' => $ops[4], 'allow' => true, 'error' => '']);
            $assert($g['allow'] === false && str_contains((string)$g['error'], 'core.modules.install'), 'bearer: a hidden tool cannot be called');
            $assert(count($denied) === 1 && $denied[0]['reason'] === 'superadmin_op' && $denied[0]['client_id'] === 'fs_test', 'bearer: refusal is published as llm.oauth.tool_denied');
            $g = OAuthOpScope::onGuard(['op' => $ops[0], 'allow' => true, 'error' => '']);
            $assert($g['allow'] === true, 'bearer: an open tool is allowed');
        } finally {
            unset($GLOBALS['freesaas_oauth_ctx']);
        }
    });

    // Scope `model`: the in-app assistant on an external model.
    $prof = static fn (string $url): string => "\nprofile_fallback=0\ndefault_profile=t\nprofiles='" . json_encode(['t' => ['label' => 't', 'api_key' => 'k', 'api_base' => $url, 'model_chat' => 'm', 'enabled' => true]]) . "'";
    $offer = static fn (): array => $ids(AssistantTools::forModel($ops, 't'));
    $cfg($prof('https://api.example.com/v1/chat/completions'));
    $assert(count($offer()) === count($ops), 'model scope: nothing is hidden by default');
    $cfg('model_deny_modules=ledger' . $prof('https://api.example.com/v1/chat/completions'));
    $assert($offer() !== [] && !in_array('ledger', array_column(AssistantTools::forModel($ops, 't'), 'module'), true), 'model scope: an external model is not offered a denied module');
    $assert(OAuthOpScope::denyModules() === [] && !OAuthOpScope::restricted(), 'model scope: OAuth policy is separate');
    $cfg('model_deny_modules=ledger' . $prof('http://127.0.0.1:11434/v1/chat/completions'));
    $assert(count($offer()) === count($ops), 'model scope: a local model keeps every tool');
    $cfg('oauth_deny_modules=ledger' . $prof('https://api.example.com/v1/chat/completions'));
    $assert(count($offer()) === count($ops), 'model scope: OAuth limits do not leak into the assistant');

    // Unrestricted policy never touches a bearer.
    $cfg('');
    $GLOBALS['freesaas_oauth_ctx'] = $bearer;
    $cat = OAuthOpScope::onCatalog(['ops' => $ops]);
    unset($GLOBALS['freesaas_oauth_ctx']);
    $assert(count($cat['ops']) === count($ops), 'unrestricted: bearer catalog is untouched');

    // save() round trip + preview on the real catalog.
    $cfg('');
    OAuthOpScope::save(true, ['health', 'bogus', 'health'], ['Ledger', 'bad id!'], ['core.users.'], 'revoke');
    $assert(OAuthOpScope::superadminDenied() && OAuthOpScope::denyClasses() === ['health'], 'save(): flag and classes stored');
    $assert(OAuthOpScope::denyModules() === ['ledger'] && OAuthOpScope::denyOps() === ['core.users.'], 'save(): modules/ops normalised, invalid ids dropped');
    $assert(OAuthTokensRepository::reuseMode() === 'revoke', 'save(): refresh reuse mode stored');
    OAuthOpScope::save(false, [], [], [], 'nonsense');
    $assert(!OAuthOpScope::restricted() && OAuthTokensRepository::reuseMode() === 'log', 'save(): empty policy = unrestricted; bad mode falls back to log');
    $cfg("oauth_superadmin_ops=deny");
    $pv = OAuthOpScope::preview();
    $assert($pv['total'] > 0 && $pv['hidden'] > 0 && $pv['hidden'] < $pv['total'], 'preview: superadmin=deny hides some but not all of the real catalog (' . $pv['hidden'] . '/' . $pv['total'] . ')');
} finally {
    unset($GLOBALS['freesaas_oauth_ctx']);
    if ($realCfg !== '') {
        Config::load($realCfg);
    }
    @unlink($tmp . '/config.ini');
    @unlink($tmp . '/modules/llm.ini');
    @rmdir($tmp . '/modules');
    @rmdir($tmp);
}

echo $failed === 0 ? "\nAll checks passed.\n" : "\n{$failed} check(s) failed.\n";
exit($failed === 0 ? 0 : 1);
