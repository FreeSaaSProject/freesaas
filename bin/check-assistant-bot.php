#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Assistant in the messenger: choice of chat and project, owner isolation, voice questions.
 * Two real users inside a transaction that is rolled back; nothing is sent.
 */
require_once dirname(__DIR__) . '/app/bootstrap.php';

if (!ModuleManager::isEnabled('assistant') || !ModuleManager::isEnabled('memory')) {
    echo "SKIP assistant or memory disabled\n";
    exit(0);
}
$failed = 0;
$ok = static function (bool $c, string $m) use (&$failed): void {
    echo ($c ? 'OK   ' : 'FAIL ') . $m . "\n";
    $failed += $c ? 0 : 1;
};
$pdo = Database::pdo();
$users = array_map('intval', $pdo->query("SELECT id FROM base_users WHERE enabled = '1' ORDER BY id LIMIT 2")->fetchAll(PDO::FETCH_COLUMN));
if (count($users) < 2) {
    echo "SKIP two enabled users are needed\n";
    exit(0);
}
[$A, $B] = $users;
$as = static fn(int $u, callable $f) => Auth::runAs($u, $f);
$data = static fn(?array $s): string => json_encode($s['rows'] ?? null, JSON_UNESCAPED_UNICODE) . ($s['text'] ?? '');
$place = static fn(int $u): ?array => $as($u, static fn() => AssistantBotChats::place());

$pdo->beginTransaction();
$jobs = [];
try {
    $pdo->exec("DELETE FROM base_user_prefs WHERE PREF_KEY = 'assistant.bot_place'");
    $ok($place($A)['dialog'] === true && $as($A, static fn() => AssistantBotChats::open('x')) === null, 'nothing chosen: the shared dialog');
    [$pid, $cid] = $as($A, static function (): array {
        $s = AssistantChats::store();
        $p = $s->saveProject(0, 'Отпуск <2027>', '', false);

        return [$p, $s->createChat('Секретный чат', $p)];
    });
    $s = $as($A, static fn() => AssistantBotChats::screen('home'));
    $ok(strpos($data($s), 'assistant:c:' . $cid) !== false, 'own chats are offered');
    $s = $as($A, static fn() => AssistantBotChats::screen('c:' . $cid));
    $label = $as($A, static fn() => AssistantBotChats::label());
    $ok((int)$place($A)['chat']['id'] === $cid && strpos($label, 'Секретный чат') !== false && strpos($label, '<b>Отпуск &lt;2027&gt;</b>') !== false, 'a chosen chat is shown with its project, names cannot carry markup');
    $ok($place($B)['dialog'] === true, 'the choice belongs to one user');

    foreach (['home', 'projects', 'p:' . $pid, 'c:' . $cid] as $cmd) {
        $ok(strpos($data($as($B, static fn() => AssistantBotChats::screen($cmd))), 'Секретный') === false
            && strpos($data($as($B, static fn() => AssistantBotChats::screen($cmd))), 'Отпуск') === false, "another user sees nothing on {$cmd}");
    }
    $ok($place($B)['chat'] === null, 'a foreign chat cannot be opened');
    $as($B, static fn() => AssistantBotChats::screen('new:' . $pid));
    $ok($place($B)['project'] === null, 'a chat cannot be started in a foreign project');

    $as($A, static fn() => AssistantBotChats::screen('new:' . $pid));
    $new = $as($A, static fn() => AssistantBotChats::open('Первый вопрос'));
    $ok((int)$new['project_id'] === $pid && (int)$place($A)['chat']['id'] === (int)$new['id'], 'a new chat starts in the chosen project and stays chosen');
    // Tools on demand: names of all of them in the prompt, descriptions of those the chat has used.
    $ops = $as($A, static fn() => AssistantTools::availableOps());
    $index = $as($A, static fn() => AssistantTools::index($ops));
    $ok($ops !== [] && strpos($index, 'core (') !== false && mb_strlen($index) * 5 < mb_strlen((string)json_encode(AssistantTools::toLlmTools($ops))), 'the index of tools is many times shorter than their descriptions');
    $ok(preg_match('/^core \(.+\): \d+$/mu', $as($A, static fn() => AssistantTools::index($ops, 100))) === 1, 'a long index is cut to modules with counts');
    $groups = AssistantTools::usedGroups([['op_id' => 'wellness.food_diary.create', 'status' => 'pending'], ['op_id' => 'wellness.food_diary.list', 'status' => 'ok'],
        ['op_id' => 'assistant.tools.unlock', 'status' => 'ok'], ['op_id' => '_claim_repair', 'status' => 'ok'], ['op_id' => 'bi.report.run', 'status' => 'error']]);
    $ok($groups === ['wellness.food_diary'], 'only real tools that worked are remembered');
    $food = $as($A, static fn() => AssistantChats::store()->createChat('Еда'));
    $as($A, static fn() => AssistantChats::store()->addMessage($food, 'assistant', 'Записано', 'm', null, ['ms' => 5, 'tools' => $groups]));
    $ok($as($A, static fn() => AssistantChats::store()->usedTools($food)) === $groups && $as($B, static fn() => AssistantChats::store()->usedTools($food)) === [], 'the next turn of the same chat loads them again, another user gets nothing');

    $sent = static fn(int $u, int $id): bool => (bool)$as($u, static fn() => AssistantChats::store()->chat($id))['egress_allowed'];
    $as($A, static fn() => AssistantChats::setEgressAll(false));
    $foreign = $as($B, static fn(): int => AssistantChats::store()->createChat('Чужой чат'));
    $imported = $as($A, static fn(): int => AssistantChats::store()->createChat('Из архива'));
    $pdo->exec("UPDATE base_mem_chats SET SOURCE = 'chatgpt' WHERE ID = {$imported}");
    $ok(!$sent($A, $cid) && !$as($A, static fn() => AssistantChats::open([], 'Вопрос'))['egress_allowed'], 'without the setting every chat asks for permission');
    $as($A, static fn() => AssistantChats::setEgressAll(true));
    $ok($sent($A, $cid) && $as($A, static fn() => AssistantChats::open([], 'Вопрос'))['egress_allowed'], 'the setting allows existing and new chats');
    $ok(!$sent($A, $imported) && !$sent($B, $foreign), 'imported chats and other users are not covered');
    $as($A, static fn() => AssistantChats::setEgressAll(false));
    $ok(!$sent($A, $cid), 'turning it off asks again');

    $order = static fn(): array => array_map('intval', array_column($as($A, static fn() => AssistantChats::store()->chats(['project_id' => $pid])), 'id'));
    $as($A, static fn() => AssistantChats::store()->updateChat($cid, ['pinned' => true]));
    $pdo->exec("UPDATE base_mem_chats SET DT_UPDATE = 1 WHERE ID = {$cid}");
    $first = $order()[0];
    $as($A, static fn() => AssistantChats::store()->updateChat($cid, ['archived' => true]));
    $as($A, static fn() => AssistantChats::store()->updateChat($cid, ['archived' => false]));
    $ok($first === $cid && $order()[0] !== $cid, 'a pinned chat is first in its project, the archive unpins it');

    $ui = $as($A, static function () use ($cid): array {
        $q = AssistantChats::say(['id' => $cid], 'user', 'Первая версия');
        AssistantChats::say(['id' => $cid], 'assistant', 'Первый ответ');
        $q2 = AssistantChats::edit($cid, $q, 'Вторая версия');

        return [$q, $q2, AssistantChats::uiHistory($cid), AssistantChats::history($cid)];
    });
    $ok(array_column($ui[2], 'content') === ['Вторая версия'] && $ui[2][0]['versions'] === [$ui[0], $ui[1]] && count($ui[3]) === 1, 'an edited question continues from its place, the old version is offered');
    $as($A, static fn() => AssistantChats::store()->switchBranch($cid, $ui[0]));
    $ok(array_column($as($A, static fn() => AssistantChats::uiHistory($cid)), 'content') === ['Первая версия', 'Первый ответ'], 'the old version returns with its answer');
    $as($A, static function () use ($cid): void {
        for ($i = 1; $i <= 7; $i++) {
            AssistantChats::say(['id' => $cid], 'user', "Сообщение {$i} <i>");
        }
        AssistantBotChats::go($cid);
    });
    $h = $as($A, static fn() => AssistantBotChats::screen('gohist'));
    $h2 = $as($A, static fn() => AssistantBotChats::screen('hist:6'));
    $ok(strpos($h['text'], 'Сообщение 7 &lt;i&gt;') !== false && strpos($h['text'], 'Сообщение 1 ') === false && strpos($data($h), 'assistant:hist:6') !== false
        && strpos($h2['text'], 'Сообщение 1 ') !== false && strpos($h2['text'], 'Первый ответ') !== false && strpos($data($h2), 'assistant:hist:0') !== false, 'history is shown page by page, newest first');
    $ok(strpos($as($B, static fn() => AssistantBotChats::screen('hist'))['text'], 'Сообщение') === false, 'another user does not see the history');
    $here = $as($A, static fn() => AssistantBotChats::here());
    $ok(strpos($here['text'], '<b>Секретный чат</b>') !== false && strpos($data($here), 'assistant:hist') !== false && strpos($data($here), 'assistant:home') !== false, 'the entry screen names the chat and offers its history');
    $as($A, static fn() => AssistantBotChats::go((int)$new['id']));
    $ok(AssistantBotChats::html("# Итог **да**\n**a < b** и [сайт](https://x.ru/?a=1&b=2) `c`") === "<b>Итог да</b>\n<b>a &lt; b</b> и <a href=\"https://x.ru/?a=1&amp;b=2\">сайт</a> <code>c</code>", 'Markdown of an answer becomes safe markup');
    $card = AssistantBotChats::html("{@body const [g,setG]=useState(100)}\n<card>\n  <title>Выручка</title>\n  <row><label>Гостей</label>**{g}**</row>\n  <caption>допущение</caption>\n</card>\nСм. [сайт](https://x.ru/a).");
    $ok(strpos($card, '<card') === false && strpos($card, '{@body') === false && strpos($card, '****') === false
        && strpos($card, 'Выручка') !== false && strpos($card, 'Гостей') !== false && strpos($card, 'допущение') !== false
        && strpos($card, '<a href="https://x.ru/a">сайт</a>') !== false, 'a card in the bot keeps its words and drops the markup');
    $ok(AssistantBotChats::html("Обычный текст {не карточка} и 2 < 3") === 'Обычный текст {не карточка} и 2 &lt; 3', 'text that is not a card is left alone');
    $long = AssistantBotChats::html(str_repeat('**слово** ', 600));
    $ok(strpos($long, '<b>') === false, 'a text of several messages carries no tags to cut');

    BotEphemeral::saveKeptMessageId('staff', 'max', 'check-bot', 'mid.1');
    $kept = [BotEphemeral::takeKeptMessageIds('staff', 'max', 'check-bot'), BotEphemeral::takeKeptMessageIds('staff', 'max', 'check-bot')];
    @unlink(base_path('var/bots/ephemeral/staff_max_check-bot.json'));
    $ok($kept === [['mid.1'], []], 'buttons of a kept message are taken off once');

    // The queue table may be MyISAM, where a rollback does nothing: only functions that do not write are checked.
    $today = strtotime('today');
    $ok(MyTasksHabits::reminderIsStale('habit_r_999999_0_' . date('Y-m-d', $today - 3600) . '_0', $today)
        && !MyTasksHabits::reminderIsStale('habit_r_999999_0_' . date('Y-m-d', $today) . '_0', $today)
        && !MyTasksHabits::reminderIsStale('habit_other', $today), "yesterday's habit reminder loses its buttons, today's keeps them");
    $ok(BotSendsRepository::withoutButtons("Слот\n[[INLINE_JSON]]{\"a\":1}[[/INLINE_JSON]]") === 'Слот', 'a queued message without buttons keeps its text');

    $denied = false;
    try {
        $as($B, static fn() => AssistantChats::edit($foreign, $ui[0], 'x'));
    } catch (InvalidArgumentException $e) {
        $denied = true;
    }
    $ok($denied, 'a question of another user cannot be edited');
    $as($A, static fn() => AssistantChats::store()->deleteChat((int)$new['id']));
    $ok($place($A)['dialog'] === false && $place($A)['chat'] === null, 'a chat deleted on the site becomes a new one, not the shared dialog');
    $as($A, static fn() => AssistantBotChats::screen('dialog'));
    $ok($place($A)['dialog'] === true && $as($A, static fn() => AssistantBotChats::screen('nope:1')) === null, 'back to the shared dialog; unknown commands are not a menu');

    $tg = static fn(array $raw): array => ['platform' => 'telegram', 'bot' => 'staff', 'chat_id' => 'check-files', 'user' => ['id' => $A], 'raw' => $raw];
    $mx = static fn(array $list, string $text = ''): array => ['platform' => 'max', 'bot' => 'staff', 'chat_id' => 'check-files', 'text' => $text, 'user' => ['id' => $A], 'raw' => ['body' => ['attachments' => $list]]];
    $refs = static fn(array $c): string => implode(',', array_column(AssistantBotFiles::found($c), 'ref'));
    $ok($refs($tg(['photo' => [['file_id' => 's'], ['file_id' => 'big']], 'caption' => 'c'])) === 'big'
        && $refs($tg(['document' => ['file_id' => 'p', 'mime_type' => 'application/pdf']])) === 'p'
        && $refs($tg(['voice' => ['file_id' => 'v']])) === '' && $refs($tg(['document' => ['file_id' => 'z', 'mime_type' => 'application/zip']])) === '',
        'Telegram: the largest photo and PDF are taken, voice and archives are not');
    $ok($refs($mx([['type' => 'image', 'payload' => ['url' => 'u1']], ['type' => 'image', 'payload' => ['url' => 'u2']]])) === 'u1,u2'
        && $refs($mx([['type' => 'file', 'filename' => 'a.PDF', 'payload' => ['url' => 'u3']]])) === 'u3'
        && $refs($mx([['type' => 'file', 'filename' => 'a.mp3', 'payload' => ['url' => 'u4']], ['type' => 'audio', 'payload' => ['url' => 'u5']]])) === '',
        'Max: an album is one message, sound files stay with the voice module');
    $ok(AssistantBotFiles::caption($tg(['caption' => ' c '])) === 'c' && AssistantBotFiles::caption($mx([], 'x')) === 'x', 'a caption is the question');
    $c = $tg(['message_id' => 1]);
    $dir = (new ReflectionMethod('AssistantBotFiles', 'dir'))->invoke(null, $c);
    @mkdir($dir, 0700, true);
    file_put_contents($dir . '/2.bin', 'b');
    file_put_contents($dir . '/1.bin', 'a');
    file_put_contents($dir . '/1.name', 'one');
    $ok(AssistantBotFiles::waiting($c) && !AssistantBotFiles::waiting(['user' => ['id' => $B]] + $c), 'files wait for the one who sent them');
    $took = AssistantBotFiles::take($c, static fn(array $f): array => array_map(static fn(array $x): string => basename($x['path']) . $x['name'], $f));
    $ok($took === ['1.binone', '2.bin'] && !AssistantBotFiles::waiting($c) && glob($dir . '*') === [], 'one question takes them in order and leaves nothing');
    @mkdir($dir, 0700, true);
    file_put_contents($dir . '/caption', 'album');
    file_put_contents($dir . '/last', '12');
    $album = static fn(int $id): ?string => AssistantBotFiles::album($tg(['message_id' => $id, 'media_group_id' => 'g', 'fs_album_gathered' => 1]));
    $ok($album(11) === null && $album(12) === 'album' && $album(12) === null, 'an album is asked about once, after its last photo');
    AssistantBotFiles::drop($c);

    if (class_exists('VoiceTranscribeQueue', false)) {
        $job = static function (int $u, string $platform, string $consumer) use (&$jobs): string {
            $f = (string)tempnam(sys_get_temp_dir(), 'voice');
            file_put_contents($f, 'x');

            return $jobs[] = VoiceTranscribeQueue::enqueue($platform, '', $u, $f, 'webm', ['consumer_module' => $consumer])['job_id'];
        };
        $mine = $job($A, 'web', AssistantVoice::CONSUMER);
        $bot = $job($A, 'max', AssistantVoice::CONSUMER);
        $other = $job($A, 'web', 'wellness');
        $st = static fn(int $u, string $id): ?array => $as($u, static fn() => AssistantVoice::status($id));
        $ok(($st($A, $mine)['state'] ?? '') === 'pending' && $st($B, $mine) === null, 'a recording is visible to its author only');
        $ok($st($A, $bot) === null && $st($A, $other) === null && $st($A, '../x') === null, 'recordings of other channels and modules are not served');
        $r = AssistantBotPlugin::onVoice(['job' => ['consumer_module' => 'assistant', 'platform' => 'web', 'user_id' => $A], 'text' => 'x']);
        $r2 = AssistantBotPlugin::onVoice(['job' => ['consumer_module' => 'wellness'], 'text' => 'x']);
        $ok(!empty($r['handled']) && empty($r2['handled']), "only the assistant's own recordings are taken");
    }
} finally {
    $pdo->rollBack();
    if ($jobs !== []) {
        foreach ($jobs as $id) {
            VoiceTranscribeQueue::cleanupAudio((array)VoiceTranscribeQueue::load('pending', $id));
            VoiceTranscribeQueue::delete('pending', $id);
        }
    }
}
echo $failed === 0 ? "All checks passed\n" : "{$failed} failed\n";
exit($failed === 0 ? 0 : 1);
