<?php
declare(strict_types=1);

/**
 * Local acceptance for the messages hub. Not part of CI.
 * php modules/messages/tests/acceptance.php
 */
require_once dirname(__DIR__, 3) . '/app/bootstrap.php';

$fail = static function (string $msg): void {
    fwrite(STDERR, "FAIL {$msg}\n");
    exit(1);
};
$ok = static function (string $msg): void {
    echo "OK {$msg}\n";
};

$users = Database::pdo()->query("SELECT id FROM base_users WHERE enabled = '1' ORDER BY id LIMIT 2")->fetchAll(PDO::FETCH_COLUMN);
if (count($users) < 1) {
    $fail('no users');
}
$owner = (int)$users[0];
$other = isset($users[1]) ? (int)$users[1] : 0;

Auth::runAs($owner, static function () use ($fail, $ok, $owner, $other): void {
    if (!MessagesRepository::ready()) {
        $fail('tables missing');
    }
    $providers = MessagesProviders::all();
    if (!isset($providers['max'], $providers['sim'])) {
        $fail('providers: ' . implode(',', array_keys($providers)));
    }
    $ok('two providers registered');

    $sim = MessagesRepository::ensureAccount($owner, 'sim', 'sim-owner', 'Owner sim');
    MessagesSimProvider::syncAccount($sim);
    $max = MessagesRepository::ensureAccount($owner, 'max', 'max-owner', 'Owner max');
    $now = time();
    MessagesIngest::applyChats($max, [[
        'ext_id' => 'max-anna',
        'kind' => 'direct',
        'title' => 'Анна',
        'history_gap' => 1,
        'participants' => [
            ['ext_id' => 'self', 'name' => 'Owner', 'is_self' => 1],
            ['ext_id' => 'anna', 'name' => 'Анна'],
        ],
        'messages' => [
            ['ext_id' => 'm1', 'sender_name' => 'Анна', 'text' => 'one', 'sent_at' => $now - 50, 'direction' => 'in'],
            ['ext_id' => 'm2', 'sender_name' => 'Owner', 'text' => 'two', 'sent_at' => $now - 40, 'direction' => 'out'],
        ],
    ], [
        'ext_id' => 'max-news',
        'kind' => 'channel',
        'title' => 'News',
        'caps' => ['readonly' => 1],
        'messages' => [
            ['ext_id' => 'n1', 'text' => 'post', 'sent_at' => $now - 30, 'direction' => 'in'],
        ],
    ]], true);

    $again = MessagesIngest::applyChats($max, [[
        'ext_id' => 'max-anna',
        'kind' => 'direct',
        'title' => 'Анна',
        'messages' => [
            ['ext_id' => 'm1', 'sender_name' => 'Анна', 'text' => 'one', 'sent_at' => $now - 50, 'direction' => 'in'],
        ],
    ]], true);
    if ((int)$again['duplicates'] < 1) {
        $fail('duplicate not detected');
    }
    $ok('history import and duplicates');

    $chats = MessagesRepository::chats($owner, ['q' => 'Анна']);
    if (count($chats) < 2) {
        $fail('same name should stay on two accounts, got ' . count($chats));
    }
    $ok('same display name on two accounts');

    $anna = null;
    $news = null;
    foreach (MessagesRepository::chats($owner) as $chat) {
        if ((string)$chat['EXT_ID'] === 'max-anna') {
            $anna = $chat;
        }
        if ((string)$chat['EXT_ID'] === 'max-news') {
            $news = $chat;
        }
    }
    if ($anna === null || $news === null) {
        $fail('expected chats missing');
    }
    if ((int)$anna['UNREAD'] !== 0) {
        $fail('historical import raised unread');
    }
    $ok('import did not raise unread');

    MessagesIngest::applyChats($max, [[
        'ext_id' => 'max-anna',
        'kind' => 'direct',
        'title' => 'Анна',
        'messages' => [[
            'ext_id' => 'm1',
            'text' => 'one edited',
            'edited' => 1,
            'sent_at' => $now - 50,
            'direction' => 'in',
            'reactions' => [['actor_ext' => 'anna', 'emoji' => '+']],
        ]],
    ]], false);
    $rows = MessagesRepository::messages($owner, (int)$anna['ID']);
    $edited = false;
    foreach ($rows as $row) {
        if ((string)$row['EXT_ID'] === 'm1' && (string)$row['TEXT'] === 'one edited') {
            $edited = MessagesRepository::reactions((int)$row['ID']) !== [];
        }
    }
    if (!$edited) {
        $fail('edit or reaction missing');
    }
    $ok('edit and reaction');

    try {
        MessagesOutbox::enqueue($owner, (int)$news['ID'], 'nope');
        $fail('channel accepted a reply');
    } catch (Throwable $e) {
        $ok('subscription rejects reply');
    }

    $simChat = null;
    foreach (MessagesRepository::chats($owner) as $chat) {
        if ((string)$chat['PROVIDER'] === 'sim' && (string)$chat['KIND'] === 'direct') {
            $simChat = $chat;
        }
    }
    if ($simChat === null) {
        $fail('sim chat missing');
    }
    $sent = MessagesOutbox::enqueue($owner, (int)$simChat['ID'], 'hello sim');
    if ((int)$sent['STATUS'] !== MessagesOutbox::SENT) {
        $fail('api send not confirmed: ' . $sent['STATUS']);
    }
    $ok('second provider send');

    $queued = MessagesOutbox::enqueue($owner, (int)$anna['ID'], 'from hub', 'm1');
    if ((int)$queued['STATUS'] === MessagesOutbox::PENDING || (int)$queued['STATUS'] === MessagesOutbox::LEASED) {
        $fail('max send waited for a poll: ' . $queued['STATUS']);
    }
    $device = MessagesDeviceAuth::create($owner, (int)$max['ID'], 'test-mac', 'Test Mac');
    $auth = MessagesDeviceAuth::authenticate($device['token']);
    if ($auth === null) {
        $fail('device auth');
    }
    $lease = MessagesOutbox::lease($auth, 5);
    foreach ($lease as $item) {
        if ((string)$item['OP_ID'] === (string)$queued['OP_ID']) {
            $fail('edge send was leased to the worker');
        }
    }
    $ok('max send is pushed without a worker poll');

    MessagesDeviceAuth::revoke($owner, (int)$device['id']);
    if (MessagesDeviceAuth::authenticate($device['token']) !== null) {
        $fail('revoked token still works');
    }
    $ok('device revoke');

    $page = MessagesRepository::messages($owner, (int)$anna['ID'], ['limit' => 1]);
    if (count($page) !== 1) {
        $fail('history page');
    }
    $ok('paged history');

    if ($other > 0) {
        $seen = MessagesRepository::chat($other, (int)$anna['ID']);
        if ($seen !== null) {
            $fail('other user can read owner chat');
        }
        $ok('owner isolation');
    }
});

echo "acceptance passed\n";
