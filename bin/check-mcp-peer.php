#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * One FreeSaaS connected to another: card of a domain, writes with a key, tools of a connection and their owner.
 * Inside a transaction that is rolled back; nothing leaves this machine (the only address used cannot resolve).
 */
require_once dirname(__DIR__) . '/app/bootstrap.php';

if (!ModuleManager::isEnabled('llm') || !ModuleManager::isEnabled('assistant') || !Database::tableExists('base_llm_mcp_writes') || !AssistantConnections::enabled()) {
    echo "SKIP llm or assistant disabled or not migrated\n";
    exit(0);
}
$failed = 0;
$ok = static function (bool $c, string $m) use (&$failed): void {
    echo ($c ? 'OK   ' : 'FAIL ') . $m . "\n";
    $failed += $c ? 0 : 1;
};
$pdo = Database::pdo();
// An enabled row may still be refused by its role: take the first two that can act.
$users = array_slice(array_values(array_filter(
    array_map('intval', $pdo->query("SELECT id FROM base_users WHERE enabled = '1' ORDER BY id LIMIT 20")->fetchAll(PDO::FETCH_COLUMN)),
    static function (int $u): bool {
        try {
            return Auth::runAs($u, static fn(): bool => true);
        } catch (RuntimeException $e) {
            return false;
        }
    }
)), 0, 2);
if ($users === []) {
    echo "SKIP no enabled user\n";
    exit(0);
}
$A = $users[0];
$B = $users[1] ?? 0;
$as = static fn(int $u, callable $f) => Auth::runAs($u, $f);

// ---- card -----------------------------------------------------------------------------------------
$card = 'https://crm.example.com' . McpPeer::CARD_PATH;
$ok(McpPeer::isCard($card), 'card address is recognised');
foreach (['http://crm.example.com' . McpPeer::CARD_PATH, $card . '?a=1', 'https://crm.example.com/other.json', 'https://127.0.0.1' . McpPeer::CARD_PATH, 'https://localhost' . McpPeer::CARD_PATH, 'https://u@crm.example.com' . McpPeer::CARD_PATH] as $bad) {
    $ok(!McpPeer::isCard($bad), 'not a card: ' . $bad);
}
$body = ['client_id' => $card, 'software_id' => McpPeer::PROFILE, 'redirect_uris' => ['https://crm.example.com/cb', 'https://evil.example.net/cb', 'https://crm.example.com.evil.net/cb', 'http://crm.example.com/cb', 'https://crm.example.com/cb#x', 5]];
$ok(McpPeer::acceptedRedirects($card, $body) === ['https://crm.example.com/cb'], 'return addresses stay on the domain of the card');
$ok(McpPeer::acceptedRedirects($card, ['client_id' => 'https://other.example.com' . McpPeer::CARD_PATH] + $body) === [], 'a card speaks for its own domain only');
$ok(McpPeer::acceptedRedirects($card, null) === [], 'an unreadable card is refused');

// ---- address --------------------------------------------------------------------------------------
foreach (['crm.example.com' => 'crm.example.com', ' https://CRM.example.com/llm/mcp?x=1 ' => 'crm.example.com', 'localhost' => '', 'a b.com' => '', 'crm.example.com:8080' => '', 'https://u:p@crm.example.com' => '', '' => ''] as $in => $want) {
    $ok(McpClient::host((string)$in) === $want, 'address "' . $in . '" → "' . $want . '"');
}

$pdo->beginTransaction();
try {
    // ---- a write with a key ---------------------------------------------------------------------------
    $runs = 0;
    $write = static function () use (&$runs): array {
        $runs++;

        return ['ok' => true, 'data' => ['id' => $runs], 'error' => ''];
    };
    $ctx = ['user_id' => $A, 'client_id' => $card];
    $one = McpPeer::once($ctx, 'k1', 'core.news.create', ['a' => 1], $write);
    $two = McpPeer::once($ctx, 'k1', 'core.news.create', ['a' => 1], $write);
    $ok($runs === 1 && $one === $two, 'the same key is executed once and returns the first result');
    $ok(!McpPeer::once($ctx, 'k1', 'core.news.create', ['a' => 2], $write)['ok'] && $runs === 1, 'the key of another call is refused');
    McpPeer::once(['user_id' => $A, 'client_id' => 'other'] + $ctx, 'k1', 'core.news.create', ['a' => 1], $write);
    $ok($runs === 2, 'keys of different clients do not meet');
    $pdo->exec('UPDATE base_llm_mcp_writes SET RESULT_JSON = NULL');
    $ok((McpPeer::once($ctx, 'k1', 'core.news.create', ['a' => 1], $write)['data']['error'] ?? '') === 'in_progress' && $runs === 2, 'an unfinished write is not repeated');

    // ---- methods of the server ------------------------------------------------------------------------
    $info = $as($A, static fn() => McpPeer::call('freesaas/info', []));
    $ok(($info['modules'] ?? []) !== [] && isset($info['modules'][0]['id'], $info['modules'][0]['title'], $info['modules'][0]['tools']), 'info lists the modules');
    $ok($as($A, static fn() => McpPeer::call('freesaas/preview', ['tool' => 'no.such.tool']))['blocked'] !== '', 'preview of an unknown tool is blocked');
    $ok(McpPeer::call('freesaas/other', []) === null, 'an unknown method is not answered');

    // ---- a connection ---------------------------------------------------------------------------------
    $tools = [
        ['op' => 'core.news.list', 'name' => 'core__news__list', 'd' => 'List', 'p' => null, 'w' => false],
        ['op' => 'core.news.create', 'name' => 'core__news__create', 'd' => 'Create', 'p' => null, 'w' => true],
    ];
    $pdo->prepare("INSERT INTO base_assistant_connections (ID_USER, CODE, HOST, TITLE, STATUS, ACCESS_TOKEN, REFRESH_TOKEN, ACCESS_UNTIL, PROJECTS, INFO_JSON, TOOLS, DT_TOOLS, DT_CREATE) VALUES (?, 'zzpeer', 'peer.invalid', 'Peer', 'ok', ?, ?, ?, '', ?, ?, ?, ?)")->execute([
        $A, Secrets::seal('at', Secrets::dbContext('base_assistant_connections', 'ACCESS_TOKEN')), Secrets::seal('rt', Secrets::dbContext('base_assistant_connections', 'REFRESH_TOKEN')), time() + 3600,
        json_encode(['title' => 'Peer', 'user' => 'U', 'modules' => [['id' => 'core', 'title' => 'Core', 'tools' => 2]]]), gzcompress((string)json_encode($tools)), time(), time(),
    ]);
    $id = (int)$pdo->lastInsertId();
    $ids = $as($A, static fn() => array_column(AssistantConnections::ops(), 'id'));
    $ok(in_array('zzpeer.core.news.list', $ids, true) && in_array('zzpeer.core.news.create', $ids, true), 'tools carry the code of the connection');
    $ok(array_filter($as($A, static fn() => array_column(AssistantTools::availableOps(), 'id')), static fn($x): bool => strpos((string)$x, 'zzpeer.') === 0) === [], 'and are not among our own tools');
    $ok(strpos($as($A, static fn() => AssistantConnections::prompt(0)), 'zzpeer') !== false, 'the model is told about the connection');
    $ok(strpos((string)$as($A, static fn() => AssistantHarness::humanOpTitle('zzpeer.core.news.create')), 'Peer: ') === 0, 'the title of a write names the place');
    $res = $as($A, static fn() => AssistantTools::invoke('zzpeer.core.news.create', []));
    $ok(!$res['ok'] && $res['error'] !== '', 'a write without a confirmation is refused');
    $kept = (string)$pdo->query('SELECT CONCAT(ACCESS_TOKEN, REFRESH_TOKEN) FROM base_assistant_connections WHERE ID = ' . $id)->fetchColumn();
    $ok(strpos($kept, 'at') !== 0 && Secrets::openDb((string)$pdo->query('SELECT ACCESS_TOKEN FROM base_assistant_connections WHERE ID = ' . $id)->fetchColumn(), 'base_assistant_connections', 'ACCESS_TOKEN') === 'at', 'tokens are stored sealed');
    $ok(strpos((string)json_encode($as($A, static fn() => AssistantConnections::all())), 'TOKEN') === false, 'and never leave the storage with the list');
    if ($B > 0) {
        $ok($as($B, static fn() => AssistantConnections::find('zzpeer.core.news.list')) === null, 'another user does not see the connection');
        $denied = false;
        try {
            $as($B, static fn() => AssistantConnections::save($id, 'x', []));
        } catch (InvalidArgumentException $e) {
            $denied = true;
        }
        $ok($denied, 'and cannot change it');
    }
} finally {
    $pdo->rollBack();
}
echo $failed === 0 ? "check-mcp-peer: ok\n" : "check-mcp-peer: {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
