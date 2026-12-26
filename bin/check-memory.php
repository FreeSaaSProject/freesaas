#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Personal memory: import, search, owner isolation, recall limits and personal projects on synthetic data.
 * Works in throwaway owners (ids above 4 000 000 000) and removes them at the end. No network calls.
 */
require_once dirname(__DIR__) . '/app/bootstrap.php';

if (!ModuleManager::isEnabled('memory')) {
    echo "SKIP memory disabled\n";
    exit(0);
}
$failed = 0;
$ok = static function (bool $c, string $m) use (&$failed): void {
    echo ($c ? 'OK   ' : 'FAIL ') . $m . "\n";
    $failed += $c ? 0 : 1;
};
$throws = static function (callable $f): bool {
    try {
        $f();
    } catch (InvalidArgumentException $e) {
        return true;
    }

    return false;
};
$pdo = Database::pdo();
[$A, $B] = [4000000001, 4000000002];
$tables = ['chats', 'messages', 'chunks', 'terms', 'vectors', 'claims', 'evidence', 'context_log', 'imports'];
$dir = sys_get_temp_dir() . '/memcheck' . getmypid();
$clean = static function () use ($pdo, $A, $B, $tables, $dir): void {
    foreach ($tables as $t) {
        $pdo->exec("DELETE FROM base_mem_{$t} WHERE OWNER_USER_ID IN ({$A}, {$B})");
    }
    $pdo->exec("DELETE FROM base_projects WHERE OWNER_USER_ID IN ({$A}, {$B})");
    array_map('unlink', glob($dir . '/*') ?: []);
    @rmdir($dir);
};
$clean();
mkdir($dir, 0700);
register_shutdown_function($clean);

$msg = static fn(string $role, string $text, int $t, array $x = []): array => array_replace_recursive(
    ['author' => ['role' => $role], 'create_time' => $t, 'content' => ['content_type' => 'text', 'parts' => [$text]], 'recipient' => 'all', 'metadata' => []],
    $x
);
$conv = static function (string $id, string $title, array $nodes, string $cur, array $x = []): array {
    $map = ['root' => ['id' => 'root', 'message' => null, 'parent' => null, 'children' => []]];
    foreach ($nodes as $k => [$p, $m]) {
        $map[$k] = ['id' => $k, 'message' => $m, 'parent' => $p, 'children' => []];
        $map[$p]['children'][] = $k;
    }

    return $x + ['conversation_id' => $id, 'title' => $title, 'create_time' => 1700000000.5, 'update_time' => 1700000900.0, 'mapping' => $map, 'current_node' => $cur];
};
$export = [
    $conv('c-1', 'Выбор наушников {"скобки"}', [
        'a1' => ['root', $msg('user', 'Какие наушники взять для перелётов? Бюджет 30 тысяч. "}{[ \\" кавычки', 1700000001)],
        'a2' => ['a1', $msg('assistant', 'Подойдут Sony WH-1000XM5, у них хорошее шумоподавление.', 1700000002)],
        'b2' => ['a1', $msg('assistant', 'Возьмите Bose QuietComfort, они легче.', 1700000003)],
        'b3' => ['b2', $msg('user', 'Остановимся на Bose, решено.', 1700000004)],
        'h1' => ['b3', $msg('assistant', 'скрытый служебный текст гиппопотам', 1700000005, ['metadata' => ['is_visually_hidden_from_conversation' => true]])],
    ], 'h1'),
    $conv('c-2', 'Дача', [
        'd1' => ['root', $msg('user', 'Дети хотят бассейн на даче, участок шесть соток.', 1700100001)],
        'd2' => ['d1', $msg('assistant', 'Для шести соток подойдёт каркасный бассейн три метра.', 1700100002)],
    ], 'd2', ['conversation_template_id' => 'g-p-abc123']),
    $conv('c-3', 'Сервер', [
        's1' => ['root', $msg('user', 'Пароль: Qwerty12345 и ключ sk-abcdefghijklmnopqrstuvwx от сервера', 1700200001)],
    ], 's1'),
];
$file = $dir . '/conversations.json';
file_put_contents($file, json_encode($export, JSON_UNESCAPED_UNICODE));

$sa = MemScope::forJob($A);
$sb = MemScope::forJob($B);
[$stA, $stB] = [new MemStore($sa), new MemStore($sb)];
$count = static function (int $u) use ($pdo, $tables): string {
    return implode(',', array_map(static fn(string $t): string => (string)$pdo->query("SELECT COUNT(*) FROM base_mem_{$t} WHERE OWNER_USER_ID = {$u}")->fetchColumn(), array_slice($tables, 0, 5)));
};

// --- import
$r = (new MemImporter($sa))->import($file, ['max' => 1]);
$ok($r['status'] === 'running' && $r['created'] === 1, 'import stops after the first conversation');
$r = (new MemImporter($sa))->import($file);
$ok($r['status'] === 'done' && $r['created'] === 2, 'import continues from the saved position');
$before = $count($A);
$r = (new MemImporter($sa))->import($file);
$ok($r['unchanged'] === 3 && $count($A) === $before, 'repeated import changes nothing (' . $before . ')');
$zip = new ZipArchive();
$zip->open($dir . '/e.zip', ZipArchive::CREATE);
$zip->addFile($file, 'conversations-000.json');
$zip->close();
$r = (new MemImporter($sa))->import($dir . '/e.zip');
$ok($r['unchanged'] === 3 && $count($A) === $before, 'the same history from ZIP adds nothing');
$chats = array_column($stA->chats(), null, 'title');
$c1 = (int)$chats['Выбор наушников {"скобки"}']['id'];
$c2 = (int)$chats['Дача']['id'];
$c3 = (int)$chats['Сервер']['id'];
$active = implode('|', array_column($stA->messages($c1), 'content'));
$ok(strpos($active, 'Bose QuietComfort') !== false && strpos($active, 'Sony') === false, 'current_node selects the active branch');
$ok(count($stA->messages($c1, true)) === 5, 'all branches are stored');
$ok(count($stA->projects()) === 1 && (int)$chats['Дача']['project_id'] === (int)$stA->projects()[0]['id'], 'ChatGPT project becomes a folder');

// --- search
$s = new MemSearch($sa);
$hit = static fn(array $rows, int $chat): bool => in_array($chat, array_map('intval', array_column($rows, 'chat_id')), true);
$ok($hit($s->search('ребёнок и бассейны'), $c2), 'lemmas: "ребёнок" finds "дети"');
$ok($s->search('Sony шумоподавление') === [], 'inactive branch is outside default search');
$ok($hit($s->search('сони', ['all_branches' => true]), $c1), 'transliteration: "сони" finds "Sony"');
$ok($s->search('гиппопотам', ['all_branches' => true]) === [], 'hidden messages are not searchable');
$ok($hit($s->search('бассейн', ['method' => 'fulltext']), $c2), 'FULLTEXT works');

// --- projects
$pid = (int)$chats['Дача']['project_id'];
$stA->saveProject($pid, 'Дача', '', true);
$ok(!$hit($s->search('бассейн'), $c2), 'isolated project is invisible outside');
$ok($hit($s->search('бассейн', ['project_id' => $pid]), $c2) && !$hit($s->search('Bose', ['project_id' => $pid]), $c1), 'isolated project sees only itself');

// --- isolation, both directions
(new MemImporter($sb))->import($file);
$ok($count($B) === $before, 'the same export for another owner is an independent copy');
$onlyB = $stB->createChat('Секрет Б');
$mb = $stB->addMessage($onlyB, 'user', 'Подарок мужу: телескоп');
$pb = $stB->saveProject(0, 'Проект Б', '', false);
$ok($s->search('телескоп', ['all_branches' => true]) === [] && $s->search('телескоп', ['method' => 'fulltext']) === [], 'search does not cross owners');
$ok($stA->chat($onlyB) === null && $stA->message($mb) === null && $stA->messages($onlyB) === [] && $stA->project($pb) === null, 'direct ids do not cross owners');
$ok($throws(static fn() => $stA->updateChat($onlyB, ['title' => 'x'])) && $throws(static fn() => $stA->deleteChat($onlyB))
    && $throws(static fn() => $stA->addMessage($onlyB, 'user', 'x')) && $throws(static fn() => $stA->updateChat($c1, ['project_id' => $pb]))
    && $throws(static fn() => $s->search('x', ['project_id' => $pb])), 'writes and foreign project ids are refused');
$ok($throws(static fn() => $stA->deleteProject($pb)) && $stB->project($pb) !== null, 'foreign project cannot be deleted');
$sum = static fn(array $r): string => json_encode(array_column($r, 'score'));
$w1 = $sum($s->search('Bose решено'));
for ($i = 0; $i < 5; $i++) {
    $stB->addMessage($onlyB, 'user', 'Bose решено ' . $i);
}
$ok($w1 === $sum($s->search('Bose решено')), "another owner's data does not affect ranking");
$sup = (int)$pdo->query("SELECT u.id FROM base_users u JOIN base_admin_statuses s ON s.ID = u.ID_STATUS WHERE s.SUPERADMIN_ACCESS > 0 AND u.enabled = '1' ORDER BY u.id LIMIT 1")->fetchColumn();
if ($sup > 0) {
    $ok(Auth::runAs($sup, static fn(): bool => Auth::isSuperAdmin() && (new MemStore(MemScope::current()))->chat($c1) === null
        && !in_array($c1, array_map('intval', array_column((new MemSearch(MemScope::current()))->search('Bose'), 'chat_id')), true)) === true, 'superadmin does not see private memory');
}

// --- what a model is given
$ctx = new MemContext($sa);
$probe = ['id' => 0, 'project_id' => 0];
$q = $stA->messages($c1)[0]['content'];
$ids = static fn(array $r): array => array_map('intval', array_column($r['found'], 'chat_id'));
$ok(in_array($c1, $ids($ctx->build($probe, $q, false)), true), 'local model: fragments of any own chat');
$ok($ctx->build($probe, $q, true)['found'] === [], 'external model: chats without permission are left out');
$stA->updateChat($c1, ['egress_allowed' => true]);
$ext = $ctx->build($probe, $q, true);
$ok(array_unique($ids($ext)) === [$c1] && strpos($ext['text'], '<fragment') !== false, 'external model: only the allowed chat is used');
$ok(strpos($ctx->build(['id' => 0, 'project_id' => $pid], $q, false)['text'], 'Project: ') !== false, 'project name and instructions are part of the context');

// --- personal projects (module projects)
$row = ProjectsRepository::find($pid);
$ok(ProjectsRepository::isPersonal($row) && ProjectsRepository::canUserAccess($row, $A, false), 'imported folder is a personal project of its owner');
$ok(!ProjectsRepository::canUserAccess($row, $B, true), 'projects.view_all does not open a personal project');
$inList = static fn(int $u, array $f = []): bool => in_array($pid, array_map('intval', array_column(ProjectsRepository::listProjects($f + ['status' => 'all', 'limit' => 200], $u, true)['rows'], 'ID')), true);
$ok($inList($A) && !$inList($B) && !$inList($B, ['q' => (string)$row['NAME']]), 'personal project is listed for its owner only');
$ok(ProjectsRepository::filterOptions([$pid], $pid) === [] && ProjectsRepository::matchActiveByNameOrAlias((string)$row['NAME']) === [], 'filters and title matching do not disclose its name');
$ok(strpos((string)$row['CODE'], 'g-p-') === false, 'its code discloses nothing');

// --- branches and deletion
$n1 = $stA->createChat('Новый');
$q1 = $stA->addMessage($n1, 'user', 'Едем в Карелию');
$stA->addMessage($n1, 'assistant', 'Хороший выбор');
$alt = $stA->addMessage($n1, 'user', 'Едем на Алтай', '', 0);
$ok($s->search('Карелия') === [] && $hit($s->search('Алтай'), $n1) && count($stA->messages($n1)) === 1, 'editing the first message starts a new branch');
$stA->activateBranch($n1, $q1);
$ok($hit($s->search('Карелия'), $n1) && $s->search('Алтай') === [], 'switching back restores the branch');
$stA->switchBranch($n1, $alt);
$ok($hit($s->search('Алтай'), $n1) && $s->search('Карелия') === [], 'another version of a message is shown');
$stA->switchBranch($n1, $q1);
$ok(count($stA->messages($n1)) === 2, 'a version returns together with its answer');
$ok($throws(static fn() => $stB->switchBranch($n1, $alt)) && $throws(static fn() => $stA->switchBranch($n1, 1)), 'versions of a foreign chat or message are refused');
$stA->deleteChat($n1);
$left = (int)$pdo->query("SELECT (SELECT COUNT(*) FROM base_mem_messages WHERE CHAT_ID = {$n1}) + (SELECT COUNT(*) FROM base_mem_chunks WHERE CHAT_ID = {$n1}) + (SELECT COUNT(*) FROM base_mem_terms WHERE OWNER_USER_ID = {$A} AND TERM = 'алтай')")->fetchColumn();
$ok($left === 0 && $s->search('Карелия', ['all_branches' => true]) === [], 'deleted chat leaves no derived rows');

echo $failed === 0 ? "All checks passed\n" : "{$failed} failed\n";
exit($failed === 0 ? 0 : 1);
