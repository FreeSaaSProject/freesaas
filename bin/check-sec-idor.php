#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Access-control locks (CI / pre-PR; enable all modules first, like check-routes.php):
 * 1) Authenticated routes WITHOUT 'permission'/'capability' must be allow-listed with the reason the
 *    page itself gates access (own data, in-page predicate, public-ish helper). A new one fails CI.
 * 2) Mail outbound journal: draft-only staff are limited to their own rows, view-only staff cannot
 *    delete/requeue, managers keep everything (row-level scope + write gate).
 *
 * Exit: 0 ok, 1 fail
 */
if (!is_dir(dirname(__DIR__) . '/modules/mail')) {
    echo "SKIP modules/mail is not on disk\n";
    exit(0);
}

require_once dirname(__DIR__) . '/app/bootstrap.php';

$failed = 0;
$assert = static function (bool $ok, string $msg) use (&$failed): void {
    echo ($ok ? 'OK   ' : 'FAIL ') . $msg . "\n";
    if (!$ok) {
        $failed++;
    }
};

/** @var array<string,string> path => why the page is safe without a route-level permission */
$allowed = [
    '/appearance/preview' => 'own UI preference (session only)',
    '/appearance/pack-asset/{id}/{file}' => 'static pack assets, no data',
    '/assistant' => 'per-user chat; tools re-check agent.ops permissions',
    '/assistant/chat' => 'per-user chat; tools re-check agent.ops permissions',
    '/assistant/chats' => 'own chats and personal projects only (MemScope owner filter)',
    '/assistant/voice' => 'own recordings only (job owner is checked)',
    '/assistant/confirm' => 'per-user pending action; tools re-check permissions',
    '/assistant/clear' => 'own conversation only',
    '/assistant/connections' => 'own connections only (ID_USER filter in AssistantConnections)',
    '/assistant/connections/callback' => 'finishes the connection started in the same session',
    '/assistant/import' => 'own archive and chats only (MemScope owner filter)',
    '/assistant/memory' => 'own facts only (MemScope owner filter)',
    '/assistant/prefs' => 'own prefs only',
    '/assistant/fab/hide' => 'own prefs only',
    '/assistant/feedback' => 'own conversation only',
    '/audio/api/badge' => 'binds a badge to the current user only',
    '/bi' => 'page checks bi.manage / staff share token',
    '/bi/chart' => 'datasets need bi.manage in the page; otherwise it only draws numbers from the request',
    '/bi/run' => 'page checks bi.manage / staff share token',
    '/bi/work' => 'page checks bi.manage / staff share token',
    '/branches/switch' => 'switch limited to branches in the user ACL',
    '/contracts/action' => 'ticket visibility (NewsRepository::canView) + repository ownership rules',
    '/logout' => 'ends own session',
    '/users/{id}' => 'page: core.users or self; POST actions SUPERADMIN only',
    '/mail/dialogs' => 'page: MailDialogs::canUse + employee scope',
    '/mail/dialogs/{key}' => 'page: MailDialogs::canUse + employee scope',
    '/mail/sends' => 'page: MailUi::canViewSends + operator scope',
    '/mail/sends/{id}' => 'page: canViewSends + row scope; writes need mail.manage',
    '/media/requirements' => 'media ACL by owner table+id',
    '/media/upload' => 'media ACL by owner table+id',
    '/media/{id}/meta' => 'media ACL by owner table+id',
    '/media/owners' => 'media ACL by owner table+id',
    '/media/for-owner' => 'media ACL by owner table+id',
    '/media/file/{id}' => 'media ACL by owner table+id',
    '/media/thumb/{id}' => 'media ACL by owner table+id',
];

$unknown = 0;
foreach (ModuleManager::routes() as $path => $route) {
    if (!is_array($route) || !empty($route['public'])) {
        continue;
    }
    $perm = trim((string)($route['permission'] ?? ''));
    $cap = trim((string)($route['capability'] ?? ''));
    if ($perm !== '' || $cap !== '') {
        continue;
    }
    if (!isset($allowed[$path])) {
        $assert(false, "authenticated route without permission/capability is not allow-listed: {$path}");
        $unknown++;
    }
}
$assert($unknown === 0, 'every permission-less authenticated route is allow-listed with a reason');

// ---- Mail outbound journal scoping ----
require_once dirname(__DIR__) . '/modules/mail/lib/MailUi.php';
require_once dirname(__DIR__) . '/modules/mail/lib/MailAccess.php';

$asUser = static function (int $uid, array $perms): void {
    $_SESSION = [
        'user_id' => $uid,
        'login' => 'sec' . $uid,
        'permissions' => $perms,
        'remember' => 1,
        '_seen_at' => time(),
        '_guard_at' => time(),
    ];
};
$sessBak = $_SESSION ?? [];

$realCfg = Config::path();
$tmpCfg = sys_get_temp_dir() . '/fs-sec-idor-' . bin2hex(random_bytes(4));
mkdir($tmpCfg . '/modules', 0755, true);
$setStrict = static function (bool $strict) use ($tmpCfg): void {
    file_put_contents($tmpCfg . '/config.ini', "[app]\nname=t\n[mail]\nsends_scope_strict=" . ($strict ? '1' : '0') . "\n");
    Config::load($tmpCfg . '/config.ini');
};

try {
    // Legacy default: draft-only staff keep reading the whole journal (no behaviour change).
    $setStrict(false);
    $asUser(501, ['mail.draft' => 1]);
    $assert(MailUi::canViewSends() === true, 'legacy: draft-only can open the sends page');
    $assert(MailUi::sendsOperatorScope() === 0, 'legacy: draft-only reads the whole journal as before');
    $assert(MailUi::canAccessSendRow(['ID_OPERATOR' => 502]) === true, 'legacy: draft-only can open any row as before');
    $assert(MailUi::canManageSends() === false, 'legacy: draft-only still cannot delete/requeue');
    $asUser(505, []);
    $assert(MailUi::canViewSends() === false && MailUi::sendsOperatorScope() === 505, 'legacy: no mail permission stays out');

    // Strict opt-in.
    $setStrict(true);
    $asUser(501, ['mail.draft' => 1]);
    $assert(MailUi::canViewSends() === true, 'strict: draft-only can open the sends page');
    $assert(MailUi::canViewAllSends() === false, 'strict: no whole-journal view');
    $assert(MailUi::sendsOperatorScope() === 501, 'strict: scoped to own operator id');
    $assert(MailUi::canAccessSendRow(['ID_OPERATOR' => 501]) === true, 'strict: own row accessible');
    $assert(MailUi::canAccessSendRow(['ID_OPERATOR' => 502]) === false, 'strict: foreign row refused');
    $assert(MailUi::canManageSends() === false, 'strict: cannot delete/requeue');

    $asUser(503, ['mail.view' => 1]);
    $assert(MailUi::sendsOperatorScope() === 0 && MailUi::canAccessSendRow(['ID_OPERATOR' => 9]) === true, 'view: reads the whole journal');
    $assert(MailUi::canManageSends() === false, 'view: cannot delete/requeue');

    $asUser(504, ['mail.manage' => 1]);
    $assert(MailUi::canManageSends() === true && MailUi::sendsOperatorScope() === 0, 'manage: full access');

    $asUser(505, []);
    $assert(MailUi::canViewSends() === false && MailUi::canManageSends() === false, 'no mail permission: nothing');
} finally {
    $_SESSION = $sessBak;
    if ($realCfg !== '') {
        Config::load($realCfg);
    }
    @unlink($tmpCfg . '/config.ini');
    @rmdir($tmpCfg . '/modules');
    @rmdir($tmpCfg);
}

// Repository filter (read-only SQL shape check, no writes).
$src = (string)file_get_contents(dirname(__DIR__) . '/modules/mail/lib/MailSendsRepository.php');
$assert(str_contains($src, "ID_OPERATOR = ?"), 'MailSendsRepository::list supports the operator filter');
$page = (string)file_get_contents(dirname(__DIR__) . '/modules/mail/pages/sends.php');
$assert(str_contains($page, 'sendsOperatorScope()'), 'sends list passes the operator scope');
$one = (string)file_get_contents(dirname(__DIR__) . '/modules/mail/pages/send.php');
$assert(str_contains($one, 'canAccessSendRow(') && str_contains($one, 'canManageSends()'), 'send card checks row scope and write gate');
$boot = (string)file_get_contents(dirname(__DIR__) . '/modules/mail/bootstrap.php');
$assert(substr_count($boot, 'MailUi::canManageSends()') >= 2, 'bulk delete/requeue of sends require manage');

exit($failed > 0 ? 1 : 0);
