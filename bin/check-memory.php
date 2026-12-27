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
    if (MemFiles::ready()) {
        MediaAttachmentsRepository::deleteByIds(array_map('intval', $pdo->query("SELECT ID FROM base_media_attachments WHERE ID_AUTHOR IN ({$A}, {$B})")->fetchAll(PDO::FETCH_COLUMN)), true);
    }
    array_map('unlink', array_merge(glob(base_path("var/memory/import/{$A}-*")) ?: [], glob(base_path("var/memory/import/{$B}-*")) ?: []));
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
$stA->updateChat($c2, ['pinned' => true]);
$ok(array_column($stA->chats(['pinned' => true]), 'id') == [$c2] && !in_array($c2, array_column($stA->chats(['pinned' => false]), 'id')), 'a pinned chat of a project is in the pinned list only');
$stA->updateChat($c2, ['pinned' => false]);
$fr = static fn(int $id): array => ['message_id' => $id, 'body' => "text {$id}"];
$ok(array_column(MemContext::fuse([[$fr(1), $fr(2)], [$fr(3), $fr(2)], [$fr(2)]]), 'message_id') === [2, 1, 3], 'several searches give one ranking without repeats');
$ok(MemFactsJob::transient(t('llm.err.curl') . ': Connection reset') && MemFactsJob::transient(t('llm.err.http') . ' 503: busy') && !MemFactsJob::transient(t('llm.err.http') . ' 401: key'), 'only a lost connection or a busy server is tried again');
$near = [1 => 'Живёт в Тольятти с семьёй', 2 => 'Семья живёт в Тольятти', 3 => 'Пьёт зелёный чай', 4 => 'Любит зелёный чай', 5 => 'Работает в спа-салоне'];
$sets = MemFactsJob::alike($near, array_fill_keys(array_keys($near), true));
array_walk($sets, static function (array &$x): void { sort($x); });
sort($sets);
$ok($sets === [[1, 2], [3, 4]] && MemFactsJob::alike($near, [5 => true]) === [], 'only facts with common words are compared, and only next to a new one');
$many = array_map(static fn(int $i): string => 'Проект FreeSaaS: модуль номер ' . $i, range(0, 40));
$ok(max(array_map('count', MemFactsJob::alike($many, array_fill_keys(array_keys($many), true)))) <= 12, 'a set stays small when many facts are alike');
$cardPid = (int)$stA->chat($c2)['project_id'];
$cardOf = static fn(MemStore $st): array => AssistantChats::projectCard(['project' => ['ID' => $cardPid], 'sections' => [], 'json_sections' => []], $st);
$cardA = $cardOf($stA);
$ok(count($cardA['sections']) === 1 && strpos($cardA['sections'][0]['html'], AssistantChats::url($c2) . '"') !== false && array_keys($cardA['json_sections']['assistant']) === ['chats', 'href'], 'the project card lists own chats, its JSON has no titles');
$ok($cardOf($stB)['sections'] === [], 'the project card shows nothing to another user');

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
$near = $stA->createChat('Велосипед');
$stA->addMessage($near, 'user', 'Какой складной велосипед лучше брать для электрички?');
$stA->addMessage($near, 'assistant', 'Смотрите на вес.');
$stA->addMessage($near, 'user', 'Взял Dahon, тринадцать кило.');
$got = $ctx->build($probe, 'складной велосипед для электрички', false)['text'];
$ok(strpos($got, 'Взял Dahon') > strpos($got, 'лучше брать для электрички') && strlen($got) < 40000, 'messages next to the found one are given too, in their order');
$ok(strpos($ctx->build($probe, 'складной велосипед для электрички', true)['text'], 'Dahon') === false, 'neighbours of a closed chat do not go to an external model');
$stA->deleteChat($near);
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

// --- full export: links, reasoning, files, group chat, notes, project names
$png = (string)base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
$cite = "Подробнее\u{E200}cite\u{E202}turn0search0\u{E201}, это \u{E200}entity\u{E202}[\"city\",\"Казань\",\"город\"]\u{E201}.";
$full = [
    $conv('f-1', 'Поездка', [
        'q1' => ['root', $msg('user', 'Смотри билеты', 1700300001, ['metadata' => ['attachments' => [['id' => 'file_doc', 'name' => 'маршрут.pdf'], ['id' => 'file_gone', 'name' => 'старый.docx']]],
            'content' => ['content_type' => 'multimodal_text', 'parts' => [['content_type' => 'image_asset_pointer', 'asset_pointer' => 'sediment://file_img'], 'Смотри билеты']]])],
        'q2' => ['q1', ['author' => ['role' => 'assistant'], 'create_time' => 1700300002, 'recipient' => 'all', 'metadata' => [], 'content' => ['content_type' => 'thoughts', 'thoughts' => [['summary' => 'Сверяю', 'content' => 'крокодил думает', 'chunks' => [], 'finished' => true]]]]],
        'q3' => ['q2', $msg('assistant', $cite, 1700300003, ['metadata' => ['content_references' => [
            ['type' => 'grouped_webpages', 'items' => [['title' => 'РЖД', 'url' => 'https://rzd.ru/a?utm_source=chatgpt.com']]],
            ['type' => 'entity', 'name' => 'Казань'], ['type' => 'sources_footnote'],
        ]]])],
    ], 'q3', ['conversation_template_id' => 'g-p-full77', 'pinned_time' => 1700300000.0]),
    new stdClass(),
    $conv('f-2', 'Старое', ['o1' => ['root', $msg('user', 'Старая беседа', 1700300009)]], 'o1', ['is_archived' => true]),
];
$makeZip = static function (string $path, array $chatsData, array $more = []) use ($png): void {
    $z = new ZipArchive();
    $z->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $z->addFromString('conversations-000.json', (string)json_encode($chatsData, JSON_UNESCAPED_UNICODE));
    foreach ($more + [
        'file_img.dat' => $png, 'file_doc.dat' => '%PDF-1.4 документ', 'file_twin.dat' => '%PDF-1.4 документ', 'sites/s1/index.html' => '<script>alert(1)</script>',
        'conversation_asset_file_names.json' => json_encode(['file_img.dat' => 'билет.png']),
        'library_files.json' => json_encode([['file_id' => 'file_twin', 'file_name' => 'копия.pdf', 'gizmo_id' => 'g-p-full77']]),
        'group_chats.json' => json_encode(['chats' => [['id' => 'g1', 'name' => 'Семья', 'messages' => [
            ['id' => str_repeat('g', 90) . '1', 'role' => 'user', 'text' => 'Едем к бегемотам', 'created_at' => '2026-01-02T10:00:00Z'],
            ['id' => str_repeat('g', 90) . '2', 'role' => 'user', 'text' => 'В субботу', 'created_at' => '2026-01-02T10:01:00Z'],
        ]]]]),
        'conversation_summaries.json' => json_encode([['n1' => json_encode(['memory' => 'Любит жирафов', 'reason' => 'x'])]]),
        'user.json' => json_encode(['email' => 'new@example.com', 'phone_number' => '+79990001122', 'birth_date' => '1980-01-02']),
    ] as $n => $body) {
        $z->addFromString($n, (string)$body);
    }
    $z->close();
};
$makeZip($dir . '/full.zip', $full, ['../../evil.php' => 'x', '/abs.php' => 'x']);
$runs = new MemImportRuns($sa);
$body = (string)file_get_contents($dir . '/full.zip');
$half = intdiv(strlen($body), 2);
$ok($throws(static fn() => $runs->begin('a.php', 10, 1)), 'only a ZIP is accepted');
$up = $runs->begin('full.zip', strlen($body), 1);
$runs->part($up['id'], 0, substr($body, 0, $half));
$again = $runs->begin('full.zip', strlen($body), 1);
$ok($again['id'] === $up['id'] && $again['offset'] === $half, 'an interrupted upload continues from the received part');
$ok($runs->part($up['id'], 0, 'repeat')['offset'] === $half, 'a repeated part is not written twice');
$ok($throws(static fn() => (new MemImportRuns($sb))->part($up['id'], $half, 'x')) && $throws(static fn() => (new MemImportRuns($sb))->require($up['id'])), "another owner's upload is closed");
$ok($runs->part($up['id'], $half, substr($body, $half))['done'], 'upload is complete');
$run = $runs->require($up['id']);
$path = $runs->file($run);
$ok(sha1_file($path) === sha1($body) && (fileperms($path) & 0077) === 0, 'the uploaded file is intact and readable by the server only');
$state = [];
$before = $count($A);
(new MemImporter($sa))->scan($path, $state, INF);
$o = $state['overview'];
$ok($count($A) === $before && $o['chats'] === 2 && $o['empty'] === 1 && $o['pinned'] === 1 && $o['archived'] === 1 && $o['new'] === 2 && $o['missing'] === 1 && $o['groups'] === 1 && $o['notes'] === 1, 'the overview counts everything and writes nothing');
$ok($o['rejected'] === 2 && !is_file(dirname($path, 3) . '/evil.php'), 'dangerous names in the archive are refused');
$ok(($o['projects']['g-p-full77']['files'] ?? []) === ['маршрут.pdf', 'старый.docx', 'билет.png', 'копия.pdf'], 'a project is described by its files');
$state['names'] = ['g-p-full77' => 'Отпуск'];
$stats = [];
$steps = 0;
// Every call gets no time at all beyond one unit of work: stopping is possible anywhere.
while ($steps++ < 200 && !(new MemImporter($sa))->step($path, $run['id'], $state, $stats, microtime(true) + 0.004)) {
    if (($state['stage'] ?? '') === 'vectors') {
        break; // no network in checks
    }
}
$ok($state['stage'] === 'vectors' && $stats['conversations'] === 3 && $stats['created'] === 4 && $stats['empty'] === 1 && $stats['errors'] === 0, 'import in tiny steps is complete (' . $steps . ' steps)');
$all = array_column(array_merge($stA->chats(), $stA->chats(['archived' => true])), null, 'title');
$pf = array_column($stA->projects(), null, 'name')['Отпуск'] ?? null;
$ok($pf !== null && (int)($all['Поездка']['project_id'] ?? 0) === (int)$pf['id'], 'the project got the name typed on the screen');
$f1 = (int)$all['Поездка']['id'];
$rows = $stA->messages($f1);
$text = (string)end($rows)['content'];
$ok($text === 'Подробнее ([РЖД](https://rzd.ru/a)), это Казань.', 'source markers become links: ' . $text);
$ok(strpos((string)$rows[1]['content'], 'крокодил думает') !== false && $s->search('крокодил', ['all_branches' => true, 'project_id' => (int)$pf['id']]) === [], 'reasoning is stored but not searched');
$ok($hit($s->search('маршрут pdf'), $f1), 'names of documents are searchable');
$ok((int)$pdo->query("SELECT PINNED FROM base_mem_chats WHERE ID = {$f1}")->fetchColumn() === 1 && $hit($s->search('бегемотам'), (int)$all['Семья']['id']), 'pinned chat and group chat are imported');
$ok($s->search('жираф', ['all_branches' => true]) === [] && isset($all[t('memory.import.notes_title')]), 'notes of ChatGPT are kept apart from search');
if (MemFiles::ready()) {
    $fa = new MemFiles($sa);
    $list = array_column(array_merge(...array_values($fa->ofChat($f1))), null, 'name');
    $ok(count($list) === 3 && $list['старый.docx']['url'] === '' && $list['маршрут.pdf']['url'] !== '' && $list['билет.png']['thumb'] !== '', 'files are attached, the absent one is only named');
    $st1 = $fa->stats();
    $ok($st1 === ['files' => 5, 'missing' => 1, 'stored' => 3, 'bytes' => strlen($png) + strlen('%PDF-1.4 документ') + 25], 'identical files are stored once ' . json_encode($st1));
    $ok(count($fa->of(MemFiles::PROJECT, (int)$pf['id'])) === 1 && count($fa->of(MemFiles::IMPORT, $run['id'])) === 1, 'files without a message belong to the project or to the import');
    $fid = $fa->idsOfChat($f1)[0];
    $ok($sup > 0 && Auth::runAs($sup, static function () use ($fid, $f1, $rows): bool {
        return !MediaAcl::canAccessOwner(MemFiles::MESSAGE, (int)$rows[0]['id'], 'view') && (new MemFiles(MemScope::current()))->ofChat($f1) === [];
    }) === true, 'superadmin has no access to private files');
    $state2 = ['overview' => $o];
    $stats2 = [];
    while (!(new MemImporter($sa))->step($path, $run['id'], $state2, $stats2, microtime(true) + 1) && $state2['stage'] !== 'vectors') {
        continue;
    }
    $ok($stats2['unchanged'] === 4 && $stats2['files'] === 0 && $fa->stats() === $st1, 'the second import adds no chats and no files');
    $disk = base_path('var/media/' . $pdo->query("SELECT STORAGE_PATH FROM base_media_attachments WHERE ID = {$fa->idsOf(MemFiles::PROJECT, (int)$pf['id'])[0]}")->fetchColumn());
    $stA->deleteChat($f1);
    $ok($fa->ofChat($f1) === [] && is_file($disk), 'deleting a chat keeps a file still used by the project');
    $stA->deleteProject((int)$pf['id']);
    $ok(!is_file($disk) && $fa->stats()['files'] === 1, 'the last owner gone, the file is gone');
}
$runs->discard($run['id']);
$ok(!is_file($path), 'a cancelled import removes the archive');
file_put_contents($dir . '/broken.zip', substr($body, 0, $half));
$ok($throws(static function () use ($sa, $dir): void {
    $x = [];
    (new MemImporter($sa))->scan($dir . '/broken.zip', $x, INF);
}), 'a damaged archive is refused with an explanation');
$makeZip($dir . '/noconv.zip', []);
$x = [];
$ok((new MemImporter($sa))->scan($dir . '/noconv.zip', $x, INF) && $x['overview']['chats'] === 0, 'an archive without chats is not an error of the program');

// ---- conversation sent by an outside assistant ----------------------------------------------------
$say = static fn(string $role, string $text): array => ['role' => $role, 'text' => $text];
$q = [
    'q1' => ['root', $msg('user', 'Составь план тренировок на неделю для начинающего', 1700300001)],
    'q2' => ['q1', $msg('assistant', 'Понедельник: ноги и спина. Среда: грудь и плечи. Пятница: бег двадцать минут.', 1700300002)],
];
$more = [$say('user', 'Да'), $say('assistant', 'Тогда добавим растяжку после каждой тренировки, десять минут.'), $say('user', 'А что с питанием в дни тренировок?'), $say('assistant', 'Белок и каша за два часа до зала, после зала творог или рыба.')];
$sport = static function (array $nodes, string $cur) use ($dir, $conv, $sa): array {
    $p = $dir . '/conversations.json';
    file_put_contents($p, json_encode([$conv('t-1', 'Тренировки', $nodes, $cur)], JSON_UNESCAPED_UNICODE));

    return (new MemImporter($sa))->import($p);
};
$texts = static fn(int $id): array => array_map(static fn(array $m): string => $m['role'] . ':' . $m['content'], $stA->messages($id));
$sport($q, 'q2');
$sync = new MemSync($sa);
$t1 = $sync->find('тренировки!', '', [])['chat_id'];
$ok($t1 > 0 && $sync->find('', '', ['Составь план тренировок на неделю для начинающего'])['chat_id'] === $t1 && $sync->find('Погода', '', [])['candidates'] === [], 'the chat is found by its title or by a phrase');
$ok((new MemSync($sb))->find('Тренировки', '', ['Составь план тренировок на неделю для начинающего'])['candidates'] === [] && $throws(static fn() => (new MemSync($sb))->append($t1, $more)) && $throws(static fn() => (new MemSync($sb))->tail($t1)), 'a chat of another owner is not found and not changed');
$whole = array_merge([$say('user', 'Составь план тренировок на неделю для начинающего'), $say('assistant', '**Понедельник:** ноги и спина. **Среда:** грудь и плечи. **Пятница:** бег двадцать минут.')], array_slice($more, 0, 2));
$ok($sync->append($t1, $whole) === ['added' => 2, 'known' => 2] && $sync->append($t1, $whole)['added'] === 0, 'only missing messages are added, a repeat adds nothing');
$ok($sync->append($t1, array_slice($more, 2)) === ['added' => 2, 'known' => 0] && count($texts($t1)) === 6, 'the next part continues the chat');
$ok($hit((new MemSearch($sa))->search('творог после зала'), $t1), 'saved messages are found by search');
$daily = [$say('user', 'Составь утренний аудит по всем отделам'), $say('assistant', 'Вчера всё хорошо, замечаний нет.')];
$ok(MemSync::firstNew(array_merge($daily, $more), [$daily[0], $say('assistant', 'Сегодня два опоздания в первую смену.')]) === 0, 'the same question asked again is a new message');
$ok($throws(static fn() => MemSync::firstNew(array_merge($whole, $more, [$say('user', 'Спасибо, а теперь про сон'), $say('assistant', 'Спать лучше семь часов.'), $say('user', 'Хорошо'), $say('assistant', 'Удачи!')]), array_merge($whole, [$say('user', 'Что-то новое')]))), 'a history that does not meet the end is refused, not doubled');
$before = $texts($t1);
$sport($q, 'q2');
$sport($q + ['q3' => ['q2', $msg('user', 'Да', 1700300003)]], 'q3');
$ok($texts($t1) === $before, 'an older export does not hide the messages saved after it');
$full = $q + ['q3' => ['q2', $msg('user', 'Да', 1700300003)]];
$prev = 'q3';
foreach (array_slice($more, 1) as $i => $m) {
    $full['q' . ($i + 4)] = [$prev, $msg($m['role'], $m['text'], 1700300004 + $i)];
    $prev = 'q' . ($i + 4);
}
$full['q7'] = ['q6', $msg('user', 'Спасибо за план и питание, всё понятно', 1700300009)];
$sport($full, 'q7');
$ok($texts($t1) === array_merge($before, ['user:Спасибо за план и питание, всё понятно']) && count($stA->messages($t1, true)) === 7, 'the full export takes over the saved messages without copies');
$t2 = $sync->create('Новый разговор', '');
$sync->append($t2, [$say('user', 'Какой чай лучше пить вечером перед сном?'), $say('assistant', 'Ромашка или мята, без кофеина.')]);
file_put_contents($dir . '/conversations.json', json_encode([$conv('t-2', 'Вечерний чай', [
    'v1' => ['root', $msg('user', 'Какой чай лучше пить вечером перед сном?', 1700400001)],
    'v2' => ['v1', $msg('assistant', 'Ромашка или мята, без кофеина.', 1700400002)],
], 'v2')], JSON_UNESCAPED_UNICODE));
$r = (new MemImporter($sa))->import($dir . '/conversations.json');
$ok($r['created'] === 0 && $r['updated'] === 1 && count($stA->messages($t2, true)) === 2 && $stA->chat($t2)['ext_id'] === 't-2', 'a chat created from outside is recognised by the export');
$ok($throws(static fn() => $sync->news($t2, [])), 'a chat closed to external models gives no news');
$stA->updateChat($t2, ['egress_allowed' => true]);
$ok($sync->news($t2, [])['messages'] === [] && $sync->newsCount($t2) === 0, 'no news when nothing was written here');
$stA->addMessage($t2, 'user', 'А если добавить в ромашку немного мёда?');
$stA->addMessage($t2, 'assistant', 'Можно чайную ложку, это около двадцати калорий.');
$n = $sync->news($t2, ['Ромашка или мята, без кофеина.']);
$ok(array_column($n['messages'], 'role') === ['user', 'assistant'] && $n['left'] === 0 && $sync->newsCount($t2) === 2, 'messages written here are the news');
$ok($sync->news($t2, ['Можно чайную ложку, это около двадцати калорий.'])['messages'] === [] && count($sync->news($t2, [], $n['messages'][0]['id'])['messages']) === 1, 'what was loaded earlier is not repeated, the next part continues');
$tea = [$say('user', 'Какой чай лучше пить вечером перед сном?'), $say('assistant', 'Ромашка или мята, без кофеина.')];
$new = [$say('user', 'А утром что лучше выпить вместо кофе?')];
$ok($sync->append($t2, array_merge($tea, $new)) === ['added' => 1, 'known' => 2] && $sync->newsCount($t2) === 0, 'saving after a talk here adds only the new message');
$stA->addMessage($t2, 'assistant', str_repeat('Очень длинный ответ про утренний чай. ', 700));
$stA->addMessage($t2, 'user', 'Понял, спасибо');
$n = $sync->news($t2, []);
$ok(count($n['messages']) === 1 && $n['left'] === 1 && $sync->news($t2, [], $n['after'])['left'] === 0, 'long news come in parts');
$ok($throws(static fn() => (new MemSync($sb))->news($t2, [])), 'news of another owner are closed');
$ok($throws(static fn() => MemSync::messages([['role' => 'system', 'text' => 'x']])) && $throws(static fn() => MemSync::messages([])), 'wrong or empty messages are refused');
$stA->deleteChat($t1);
$stA->deleteChat($t2);

// ---- facts ------------------------------------------------------------------------------------
$fa = new MemFacts($sa);
$fb = new MemFacts($sb);
$note = $fa->paste("Живёт в Твери.\n\nЛюбит зелёный чай.", strtotime('2026-01-05'));
$noteMsg = (int)$stA->messages($note)[0]['id'];
$ok(MemFactsJob::notes($sa) !== [] && in_array($note, MemFactsJob::notes($sa), true) && !in_array($note, array_column(MemFactsJob::chats($sa), 'id'), true)
    && !in_array($note, array_column((new MemSearch($sa))->search('зелёный чай'), 'chat_id'), false), 'a pasted summary waits for reading and stays out of search');
$add = static function (MemFacts $f, string $text, int $project = 0, int $dt = 1700000000) use ($noteMsg): int {
    $f->propose(['statement' => $text, 'topic' => 'food', 'source' => 'note', 'project_id' => $project, 'message_id' => $noteMsg, 'quote' => 'Любит зелёный чай', 'dt' => $dt]);

    return (int)(array_column($f->list(MemFacts::STATUSES), 'id', 'statement')[$text] ?? 0);
};
$tea = $add($fa, 'Любит зелёный чай.');
$ok($tea > 0 && $add($fa, 'Любит чай, зелёный') === 0 && $fa->counts()['proposed'] === 1, 'the same words are one fact');
$ok(strpos($fa->forContext(0, 'чай', false), 'зелёный чай') === false, 'a proposal is not told to the assistant');
$fa->decide([$tea], 'active');
$ok(strpos($fa->forContext(0, 'чай', false), 'зелёный чай') !== false && $fa->forContext(0, 'чай', true) === '', 'an accepted fact is told, but not to an external model');
$fa->decide([$tea], 'rejected');
$ok($add($fa, 'Любит зелёный чай.') === $tea && $fa->counts()['rejected'] === 1 && $fa->counts()['proposed'] === 0, 'a refused fact does not come back');
[$k1, $k2] = [$add($fa, 'Норма 1650 ккал'), $add($fa, 'Норма 1350 ккал')];
$fa->conflict($k1, $k2);
$ok($throws(static fn() => $fa->decide([$k1, $k2], 'active')), 'both sides of a contradiction cannot be accepted together');
$fa->decide([$k2], 'active');
$st = array_column($fa->list(MemFacts::STATUSES), null, 'id');
$ok($st[$k2]['status'] === 'active' && $st[$k1]['status'] === 'superseded' && (int)$st[$k1]['superseded_by'] === $k2 && (int)$st[$k2]['conflict_id'] === 0, 'accepting one side replaces the other');
$k3 = $add($fa, 'Норма калорий 1350 в сутки');
$ok($fa->merge($k3, $k2) === $k3 && array_column($fa->list(['active']), 'id') === [$k2], 'an accepted fact survives merging');
[$b1, $b2] = [$add($fa, 'Двое детей'), $add($fa, 'Дочери три года')];
$fa->conflict($b1, $b2);
$fa->acceptBoth($b1);
$st = array_column($fa->list(['active']), 'conflict_id', 'id');
$ok(($st[$b1] ?? 1) == 0 && ($st[$b2] ?? 1) == 0, 'a wrong contradiction is removed and both facts stay');
$closed = $stA->saveProject(0, 'Закрытый', '', true);
$secret = $add($fa, 'Секретный рецепт пирога', $closed);
$fa->decide([$secret], 'active');
$ok(strpos($fa->forContext(0, 'рецепт пирога', false), 'пирога') === false && strpos($fa->forContext($closed, 'рецепт', false), 'пирога') !== false && strpos($fa->forContext($closed, 'норма', false), 'ккал') === false, 'facts of a separate project stay inside it');
$ok($fb->list(MemFacts::STATUSES) === [] && $throws(static fn() => $fb->decide([$k2], 'rejected')) && $throws(static fn() => $fb->save($k2, 'чужое', 'food')) && $throws(static fn() => $fb->delete([$k2])) && $throws(static fn() => $fb->replace($k2, $k2)), 'facts of another owner cannot be read or changed');
$ok($throws(static fn() => MemFactsJob::start($sb, [$note], 'local')), 'chats of another owner cannot be sent to a model');
$stA->deleteChat($note);
$ok($fa->counts() === array_fill_keys(MemFacts::STATUSES, 0) || $fa->list(MemFacts::STATUSES) === [], 'facts without any source left go away with the chat');

echo $failed === 0 ? "All checks passed\n" : "{$failed} failed\n";
exit($failed === 0 ? 0 : 1);
