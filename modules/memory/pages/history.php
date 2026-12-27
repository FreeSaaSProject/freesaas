<?php
declare(strict_types=1);

// Tools of an outside assistant (MCP): GET = which chat this conversation is, POST = add its messages,
// GET /memory/history/news = what was said here since then.
$news = request_path() === '/memory/history/news';
$post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$in = $post ? json_decode(request_raw_body(), true) : $_GET;
$in = is_array($in) ? $in : $_POST;
$str = static fn (string $k): string => is_scalar($in[$k] ?? null) ? trim((string)$in[$k]) : '';
$sync = new MemSync(MemScope::current());
$url = static fn (int $id): string => (class_exists('AssistantLinks', false) ? AssistantLinks::base() : '') . '/assistant?chat=' . $id;

try {
    $chatId = (int)$str('chat_id');
    $messages = $post ? MemSync::messages($in['messages'] ?? null) : [];
    $phrases = is_array($in['phrases'] ?? null) ? $in['phrases'] : explode("\n", $str('phrases'));
    $phrases = array_map('strval', array_filter($phrases, 'is_scalar'));
    if ($chatId < 1 && (!$post || !in_array($str('create'), ['1', 'true'], true))) {
        foreach ($messages as $m) {
            if ($m['role'] === 'user') {
                $phrases[] = $m['text'];
            }
        }
        if ($str('title') === '' && $phrases === []) {
            throw new InvalidArgumentException(t('memory.sync.err.nothing'));
        }
        $found = $sync->find($str('title'), $str('project'), $phrases);
        $chatId = $found['chat_id'];
        if ($chatId < 1) {
            AgentHttp::emit([
                'ok' => true,
                'status' => $found['candidates'] === [] ? 'not_found' : 'choose',
                'candidates' => $found['candidates'],
                'next' => t($found['candidates'] === [] ? 'memory.sync.next.not_found' : 'memory.sync.next.choose'),
            ]);
        }
    }
    if (!$post) {
        $chat = (new MemStore(MemScope::current()))->requireChat($chatId);
        $out = ['ok' => true, 'status' => 'found', 'chat_id' => $chatId, 'title' => (string)$chat['title'], 'url' => $url($chatId)];
        if ($news) {
            $r = $sync->news($chatId, $phrases, (int)$str('after'));
            AgentHttp::emit(['status' => $r['messages'] === [] ? 'no_news' : 'news'] + $out + $r + [
                'next' => t($r['messages'] === [] ? 'memory.sync.next.no_news' : ($r['left'] > 0 ? 'memory.sync.next.more' : 'memory.sync.next.news')),
            ]);
        }
        $unseen = $sync->newsCount($chatId);
        AgentHttp::emit($out + ['last_saved' => $sync->tail($chatId), 'news' => $unseen, 'next' => t($unseen > 0 ? 'memory.sync.next.found_news' : 'memory.sync.next.found')]);
    }
    $created = $chatId < 1;
    $r = MemStore::tx(static function () use ($sync, &$chatId, $str, $messages): array {
        $chatId = $chatId > 0 ? $chatId : $sync->create($str('title'), $str('project'));

        return $sync->append($chatId, $messages);
    });
    $chat = (new MemStore(MemScope::current()))->requireChat($chatId);
    AgentHttp::emit([
        'ok' => true,
        'status' => 'saved',
        'chat_id' => $chatId,
        'title' => (string)$chat['title'],
        'created' => $created,
        'added' => $r['added'],
        'already_saved' => $r['known'],
        'url' => $url($chatId),
        'last_saved' => $sync->tail($chatId),
        'next' => t('memory.sync.next.saved'),
    ]);
} catch (InvalidArgumentException $e) {
    AgentHttp::error($e->getMessage());
}
