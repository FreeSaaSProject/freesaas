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
$tables = ['chats', 'messages', 'chunks', 'terms', 'vectors', 'claims', 'evidence', 'overviews', 'context_log', 'imports', 'files'];
$dir = sys_get_temp_dir() . '/memcheck' . getmypid();
$clean = static function () use ($pdo, $A, $B, $tables, $dir): void {
    if (MemFiles::ready()) {
        MediaAttachmentsRepository::deleteByIds(array_map('intval', $pdo->query("SELECT ID FROM base_media_attachments WHERE ID_AUTHOR IN ({$A}, {$B})")->fetchAll(PDO::FETCH_COLUMN)), true);
    }
    array_map('unlink', array_merge(glob(base_path("var/memory/import/{$A}-*")) ?: [], glob(base_path("var/memory/import/{$B}-*")) ?: []));
    array_map('unlink', array_merge(glob(base_path("var/memory/view/{$A}-*")) ?: [], glob(base_path("var/memory/view/{$B}-*")) ?: []));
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
    if (in_array((string)($state['stage'] ?? ''), ['vectors', 'done'], true)) {
        break; // no network in checks; a fast slice may finish vectors in the same step
    }
}
$stage = (string)($state['stage'] ?? '');
$ok(in_array($stage, ['vectors', 'done'], true) && $stats['conversations'] === 3 && $stats['created'] === 4 && $stats['empty'] === 1 && $stats['errors'] === 0, 'import in tiny steps is complete (' . $steps . ' steps, ' . $stage . ')');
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

// ---- files of a question ---------------------------------------------------------------------------
if (MemFileReader::ready()) {
    $fr = new MemFileReader($sa);
    $photo = $dir . '/photo.jpg';
    $im = imagecreatetruecolor(3000, 1500);
    imagejpeg($im, $photo);
    // Orientation 6: the phone was held upright.
    file_put_contents($photo, "\xFF\xD8\xFF\xE1\x00\x22Exif\0\0MM\0*\0\0\0\x08\0\x01\x01\x12\0\x03\0\0\0\x01\0\x06\0\0\0\0\0\0" . substr((string)file_get_contents($photo), 2));
    $ok($throws(static fn() => MemFileReader::check([['path' => $photo, 'name' => 'a.jpg']], false)), 'a model that sees no pictures is told before sending');
    $ok($throws(static fn() => MemFileReader::check(array_fill(0, 5, ['path' => $photo, 'name' => 'a.jpg']), true)), 'no more than four files');
    file_put_contents($dir . '/x.txt', '<?php echo 1;');
    $ok($throws(static fn() => MemFileReader::check([['path' => $dir . '/x.txt', 'name' => 'x.jpg']], true)), 'the type is taken from the contents, not from the name');
    $fc = $stA->createChat('файлы');
    $q1 = $stA->addMessage($fc, 'user', 'что это');
    $fr->save($q1, MemFileReader::check([['path' => $photo, 'name' => "../фото\n[1].jpg"]], true));
    $hist = [['id' => $q1, 'role' => 'user', 'content' => 'что это']];
    $parts = $fr->attach($hist, true)[0]['parts'];
    $url = (string)($fr->content('что это', $parts)[1]['image_url']['url'] ?? '');
    $jpg = (string)base64_decode(substr($url, 23));
    $size = getimagesizefromstring($jpg);
    $ok($size !== false && $size[0] === 1024 && $size[1] === 2048 && strpos($jpg, 'Exif') === false, 'the picture is reduced, turned upright and has no metadata');
    $ok(count($fr->attach($hist, false)[0]['parts']) === 1, 'a model that sees no pictures gets only their description');
    $fid = (new MemFiles($sa))->idsOfChat($fc)[0];
    $ok($throws(static fn() => (new MemFileReader($sb))->open($fid, 1)), 'a file of another person cannot be opened');
    $q2 = $stA->addMessage($fc, 'user', 'что это на фото', '', 0);
    $fr->copy($q1, $q2);
    $ok(count($fr->attach([['id' => $q2, 'role' => 'user', 'content' => 'x']], true)[0]['parts']) === 2, 'a changed question keeps its files');
    if (MemPdf::ready()) {
        // Three pages: text, nothing (as a scan), text.
        $obj = ['<</Type/Catalog/Pages 2 0 R>>', '<</Type/Pages/Kids[3 0 R 4 0 R 5 0 R]/Count 3>>'];
        foreach ([6, 7, 8] as $c) {
            $obj[] = "<</Type/Page/Parent 2 0 R/MediaBox[0 0 612 792]/Resources<</Font<</F 9 0 R>>>>/Contents {$c} 0 R>>";
        }
        foreach ([1, 0, 3] as $n) {
            $body2 = $n > 0 ? "BT /F 12 Tf 40 700 Td (Invoice zebrafish{$n} for the delivery of massage oil in canisters, total amount 2900 rubles) Tj ET" : '';
            $obj[] = '<</Length ' . strlen($body2) . ">>\nstream\n{$body2}\nendstream";
        }
        $obj[] = '<</Type/Font/Subtype/Type1/BaseFont/Helvetica>>';
        $raw = "%PDF-1.4\n";
        foreach ($obj as $i => $o2) {
            $raw .= ($i + 1) . " 0 obj\n{$o2}\nendobj\n";
        }
        file_put_contents($dir . '/d.pdf', $raw . "trailer<</Root 1 0 R/Size 10>>\n%%EOF");
        $q3 = $stA->addMessage($fc, 'user', 'документ');
        $fr->save($q3, MemFileReader::check([['path' => $dir . '/d.pdf', 'name' => 'd.pdf']], false));
        $doc = [['id' => $q3, 'role' => 'user', 'content' => 'документ']];
        $p1 = $fr->attach($doc, true)[0]['parts'];
        $ok(count(array_filter($p1, 'is_array')) === 1 && strpos((string)$p1[0], 'pages 1-3') !== false && strpos(implode('', array_filter($p1, 'is_string')), 'zebrafish3') !== false, 'a document: text pages as text, a scanned page as a picture');
        $p2 = $fr->attach($doc, false)[0]['parts'];
        $ok(strpos((string)$p2[0], 'You have not read pages 2') !== false, 'the model knows which pages it has not seen');
        $ok($hit((new MemSearch($sa))->search('zebrafish3'), $fc), 'the text of a document is found by the search');
        file_put_contents($dir . '/bad.pdf', '%PDF-1.4 nothing');
        $ok($throws(static fn() => MemFileReader::check([['path' => $dir . '/bad.pdf', 'name' => 'bad.pdf']], true)), 'a damaged PDF is refused with an explanation');
    }
    $stA->deleteChat($fc);
    $ok((int)$pdo->query("SELECT COUNT(*) FROM base_mem_files WHERE OWNER_USER_ID = {$A}")->fetchColumn() === 0 && (int)$pdo->query("SELECT COUNT(*) FROM base_media_attachments WHERE ID = {$fid}")->fetchColumn() === 0, 'files go with their chat');
}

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
$pdo->exec("UPDATE base_mem_chats SET FACTS_MESSAGE_ID = 4000000000 WHERE OWNER_USER_ID = {$A}");
$note = $fa->paste("Живёт в Твери.\n\nЛюбит зелёный чай.", strtotime('2026-01-05'));
$noteMsg = (int)$stA->messages($note)[0]['id'];
$ok(MemFactsJob::unread($sa, true) === $note && !in_array($note, array_column(MemFactsJob::chats($sa), 'id'), true)
    && !in_array($note, array_column((new MemSearch($sa))->search('зелёный чай'), 'chat_id'), false), 'a pasted summary is read first and stays out of search');
$pdo->exec("UPDATE base_mem_chats SET FACTS_MESSAGE_ID = 4000000000, EGRESS_ALLOWED = 0 WHERE OWNER_USER_ID = {$A}");
$ok(MemFactsJob::unread($sa, false) === 0, 'nothing is read twice');
$fresh = $stA->createChat('Новое');
$stA->addMessage($fresh, 'user', 'Переехал в Самару');
$ok(MemFactsJob::unread($sa, false) === $fresh && MemFactsJob::unread($sa, true) === 0, 'a chat closed for external models is not read by them');
$stA->updateChat($fresh, ['egress_allowed' => true]);
$ok(MemFactsJob::unread($sa, true) === $fresh, 'an open one is');
$stA->deleteChat($fresh);
$facts = static fn(MemFacts $f): array => array_column(array_merge($f->find(['limit' => 200])['facts'], $f->find(['limit' => 200, 'old' => true])['facts']), null, 'id');
$add = static function (MemFacts $f, string $text, int $project = 0, int $dt = 1700000000, string $source = 'note') use ($noteMsg, $facts): int {
    $f->propose(['statement' => $text, 'topic' => 'food', 'source' => $source, 'project_id' => $project, 'message_id' => $noteMsg, 'quote' => 'Любит зелёный чай', 'dt' => $dt]);

    return (int)(array_column($facts($f), 'id', 'statement')[$text] ?? 0);
};
$tea = $add($fa, 'Любит зелёный чай.');
$ok($tea > 0 && $add($fa, 'Любит чай, зелёный') === 0 && $fa->counts()['proposed'] === 1, 'the same words are one fact');
$ok(strpos($fa->forContext(0, 'какой чай', false), 'зелёный чай') !== false && $fa->forContext(0, 'чай', true) === '', 'a fact is used without a confirmation, but not by an external model until it is allowed');
$fa->exclude([$tea]);
$ok($add($fa, 'Любит зелёный чай.') === $tea && $fa->counts()['rejected'] === 1 && $fa->counts()['proposed'] === 0 && strpos($fa->forContext(0, 'чай', false), 'зелёный') === false, 'an excluded fact does not come back');
$k1 = $add($fa, 'Норма 1650 ккал');
$k2 = $add($fa, 'Норма 1350 ккал', 0, 1800000000, 'chat');
$row = static fn(int $id): array => $facts($fa)[$id];
$ok(MemFacts::outdates($row($k2), $row($k1)) && !MemFacts::outdates($row($k1), $row($k2)), 'the later fact is the current one');
$fa->restore([$k1]);
$ok(!MemFacts::outdates(['dt' => time() - 60] + $row($k2), $row($k1)) && MemFacts::outdates(['dt' => time() + 60] + $row($k2), $row($k1)) && !MemFacts::outdates(['dt' => time() + 60, 'source' => 'note'] + $row($k2), $row($k1))
    && MemFacts::outdates($row($k1), $row($k2)), 'the word of the owner gives way only to later own words');
$k3 = $add($fa, 'Норма калорий 1650 в сутки');
$ok($fa->merge($k3, $k1) === $k3 && $row($k1)['status'] === 'active' && $row($k3)['status'] === 'superseded', 'a fact of the owner survives merging');
$fa->conflict($k1, $k2);
$fa->exclude([$k2]);
$ok((int)$row($k1)['conflict_id'] === 0, 'an excluded fact contradicts nothing');
$pid = $stA->saveProject(0, 'Ремонт', '', false);
$closed = $stA->saveProject(0, 'Закрытый', '', true);
for ($i = 1; $i <= 7; $i++) {
    $fa->place($add($fa, "Плитка для комнаты {$i} уже куплена", $pid), 'project', $pid, 3);
}
$loose = $add($fa, 'Зовут кота Барсик', $pid);
$fa->place($loose, 'general', 0, 4);
$ok((int)$row($loose)['project_id'] === 0 && $fa->byProject()[$pid] === 7, 'a general fact leaves the folder of its chat');
$ok(count($fa->find(['q' => 'плитку'])['facts']) === 7 && count($fa->find(['q' => 'кот Барсик'])['facts']) === 1 && $fa->find(['q' => '100%'])['facts'] === [], 'facts are found in any form of the word');
$p1 = $fa->find(['project' => $pid, 'limit' => 5]);
$ok(count($p1['facts']) === 5 && $p1['more'] && !$fa->find(['project' => $pid, 'limit' => 5, 'offset' => 5])['more'], 'the list comes in pages');
$ok(count($fa->quotes($loose)) === 1 && $throws(static fn() => $fb->quotes($loose)), 'quotes are read for one fact of the owner');

// ---- overviews --------------------------------------------------------------------------------
$oa = new MemOverview($sa);
$fake = static fn(array $lines): callable => static fn(string $system, string $text): array => ['lines' => $lines];
$same = static fn(string $s): string => $s;
$ok($oa->stale() === $pid, 'a project is built before the common overview');
$ok(!$oa->build($pid, $fake([['s' => 'state', 'text' => 'Плитка куплена', 'f' => [1, 2]], ['s' => 'people', 'text' => 'Без фактов', 'f' => [99]]]), $same, 'm') && $oa->current($pid) === null, 'the draft is kept until the second call');
$ok($oa->build($pid, $fake([['n' => [1], 'text' => 'Плитка куплена', 'p' => 5], ['n' => [1], 'text' => 'Плитки 480 метров', 'p' => 5], ['n' => [7], 'text' => 'Нет такой строки', 'p' => 5]]), $same, 'm')
    && array_column($oa->current($pid)['lines'], 'text') === ['Плитка куплена'], 'lines without facts and invented numbers are dropped');
$ok($oa->stale() === 0, 'then the common one');
$oa->build(0, $fake([['s' => 'who', 'text' => 'Есть кот Барсик', 'f' => [1]], ['s' => 'help', 'text' => 'Норма 1650 ккал', 'f' => [2]]]), $same, 'm');
$oa->build(0, $fake([['n' => [1], 'text' => 'Есть кот Барсик', 'p' => 4], ['n' => [2], 'text' => 'Норма 1650 ккал', 'p' => 5]]), $same, 'm');
$ok($oa->stale() === null, 'nothing new: no model is needed');
$ctx = $fa->forContext($pid, 'привет', false);
$ok(strpos($ctx, 'Барсик') !== false && strpos($ctx, 'Плитка куплена') !== false && strpos($fa->forContext(0, 'привет', false), 'Плитка') === false, 'a project sees both overviews, an ordinary chat only the common one');
$cat = array_values(array_filter($oa->current(0)['lines'], static fn(array $l): bool => strpos($l['text'], 'Барсик') !== false))[0]['f'];
$fa->exclude($cat);
$ok(strpos($fa->forContext(0, 'кот', false), 'Барсик') === false && $oa->stale() === 0, 'an excluded fact leaves the overview at once');
$fa->restore($cat);
$pdo->exec("UPDATE base_mem_overviews SET DT = DT - 100 WHERE OWNER_USER_ID = {$A}");
$fa->save($cat[0], 'Зовут кота Мурзик', 'family');
$ctx = $fa->forContext(0, 'привет', false);
$ok(strpos($ctx, 'Мурзик') !== false && strpos($ctx, 'Барсик') === false, 'a corrected fact is used at once');
$own = $fa->save(0, 'Пьёт кофе без сахара', 'food', $pid);
$ok(strpos($fa->forContext($pid, 'привет', false), 'без сахара') !== false && (int)$row($own)['project_id'] === $pid && $throws(static fn() => $fa->save(0, 'x', 'food', 999999999)), 'a remembered fact is used before the next refresh');
$secret = $add($fa, 'Секретный рецепт пирога', $closed);
$fa->place($secret, 'project', $closed, 5);
$ok(strpos($fa->forContext(0, 'рецепт пирога', false), 'пирога') === false && strpos($fa->forContext($closed, 'рецепт', false), 'пирога') !== false && strpos($fa->forContext($closed, 'норма ккал', false), 'ккал') === false, 'facts of a separate project stay inside it');
$oa->build($closed, $fake([]), $same, 'm');
$ok(array_column($oa->current($closed)['lines'], 'text') === ['Секретный рецепт пирога'], 'a few facts are shown without a model');
$old = $oa->versions(0);
$ok($oa->version($old[0]['id'])['lines'] !== [] && $throws(static fn() => (new MemOverview($sb))->version($old[0]['id'])) && (new MemOverview($sb))->current(0) === null, 'overviews of another owner are closed');
$room = MemOverview::fit(array_map(static fn(int $i): array => ['n' => [$i], 'text' => "Строка номер {$i}", 'p' => 4], range(1, 5)), array_fill(0, 5, ['s' => 'now', 'f' => [1], 'pid' => 43]), 'general', [43 => 2], []);
$ok(count($room) === 2 && MemOverview::room(0.2) === 3 && MemOverview::room(0.05) === 1 && MemOverview::room(0.01) === 0, 'a project takes no more lines than its share');
$long = MemOverview::fit(array_map(static fn(int $i): array => ['n' => [1], 'text' => str_repeat('слово ', 60), 'p' => 4], range(1, 40)), [['s' => 'who', 'f' => [1], 'pid' => 0]], 'general', [], []);
$ok(array_sum(array_map(static fn(array $l): int => mb_strlen($l['text']) + 3, $long)) <= 3000, 'the size of an overview is a hard limit');
$mix = array_merge(array_fill(0, 20, ['s' => 'now', 'f' => [1], 'pid' => 0]), [['s' => 'health', 'f' => [2], 'pid' => 0]]);
$long = MemOverview::fit(array_map(static fn(int $i): array => ['n' => [$i], 'text' => str_repeat('слово ', 40), 'p' => $i > 20 ? 3 : 5], range(1, 21)), $mix, 'general', [], []);
$ok(count($long) > 10 && end($long)['s'] === 'health', 'one section does not push the others out');
$stA->saveProject($pid, 'Ремонт', '', true);
$ok(strpos($fa->forContext(0, 'плитка', false), 'Плитка') === false, 'a project that became separate leaves the common memory');
$ok($facts($fb) === [] && $throws(static fn() => $fb->exclude([$k1])) && $throws(static fn() => $fb->save($k1, 'чужое', 'food')) && $throws(static fn() => $fb->delete([$k1])) && $throws(static fn() => $fb->replace($k1, $k1)), 'facts of another owner cannot be read or changed');
$ok($throws(static fn() => MemFactsJob::again($sb, [$note])) && $throws(static fn() => MemRefresh::start($sb, [$note], 'no-such-model')), 'chats of another owner cannot be sent to a model');
$ok(MemRefresh::nightly(12)['processed'] === 0, 'the night refresh does nothing by day');
$stA->deleteProject($pid);
$ok($oa->current($pid) === null && !isset($fa->byProject()[$pid]), 'the overview goes away with its project');
$fa->delete(array_keys(array_filter($facts($fa), static fn(array $f): bool => $f['source'] === 'manual')));
$stA->deleteChat($note);
$ok($facts($fa) === [], 'facts without any source left go away with the chat');

echo $failed === 0 ? "All checks passed\n" : "{$failed} failed\n";
exit($failed === 0 ? 0 : 1);
