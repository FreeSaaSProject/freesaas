#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * social preview regression: a preview is READ-ONLY (no post/outbox/journal/status/date writes, no channel
 * calls), reflects unsaved editor values, and its Telegram plan is the SAME computation the real send uses
 * (BotClient caption / album / chunk rules, TelegramPublisher::compose). Blog preview renders through the
 * real storefront (SocialFront + theme), hardened with noindex and without canonical.
 * Uses throwaway channels/posts (no network); rows are removed even on failure.
 * Exit: 0 ok, 1 fail; SKIP if social is off.
 */
require_once dirname(__DIR__) . '/app/bootstrap.php';

$failed = 0;
$assert = static function (bool $ok, string $msg) use (&$failed): void {
    echo ($ok ? 'OK  ' : 'FAIL ') . $msg . "\n";
    if (!$ok) {
        $failed++;
    }
};

if (!ModuleManager::isEnabled('social') || !class_exists('SocialPreview', false) || !Database::tableExists('base_social_outbox')) {
    echo "SKIP social disabled\n";
    exit(0);
}

$pdo = Database::pdo();
$count = static function (string $table) use ($pdo): int {
    return (int)$pdo->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
};
$tables = ['base_social_posts', 'base_social_outbox'];
if (Database::tableExists('base_social_journal')) {
    $tables[] = 'base_social_journal';
}
$snapshotDb = static function () use ($count, $tables): array {
    $out = [];
    foreach ($tables as $t) {
        $out[$t] = $count($t);
    }

    return $out;
};

$channelIds = [];
$postIds = [];
try {
    $tgChannel = SocialChannelsRepository::create([
        'driver' => 'telegram', 'name' => 'zz preview tg', 'locale' => 'ru', 'enabled' => 1,
        'settings' => ['chat_id' => '@zz_preview'],
    ]);
    $manualChannel = SocialChannelsRepository::create([
        'driver' => 'manual', 'name' => 'zz preview manual', 'locale' => 'ru', 'enabled' => 1,
    ]);
    $channelIds = [$tgChannel, $manualChannel];
    $siteChannel = 0;
    if (class_exists('SitesFront', false) && class_exists('SitesHostContext', false) && Database::tableExists('base_site_hosts')) {
        $siteChannel = SocialChannelsRepository::create([
            'driver' => 'sites', 'name' => 'zz preview sites', 'locale' => 'ru', 'enabled' => 1,
            'settings' => ['mode' => 'mount', 'path_prefix' => '/blog'],
        ]);
        $channelIds[] = $siteChannel;
    }

    $postId = SocialPostsRepository::create([
        'channel_id' => $tgChannel, 'locale' => 'ru', 'format' => 'text',
        'title' => 'zz Title <x>', 'body' => 'Hello <b>world</b> <a href="https://example.com/a">link</a>',
        'content_status' => 'draft',
    ]);
    $postIds[] = $postId;
    $rowBefore = SocialPostsRepository::find($postId);
    $dbBefore = $snapshotDb();

    // --- saved draft: read-only, Telegram message ----------------------------------------------
    $p = SocialPreview::forPost($postId);
    $assert(!empty($p['supported']) && $p['driver'] === 'telegram' && $p['mode'] === 'inline', 'telegram draft: supported inline preview');
    $steps = $p['plan']['steps'] ?? [];
    $assert(count($steps) === 1 && $steps[0]['type'] === 'message', 'telegram text-only: one message');
    $assert(str_contains((string)$p['html'], '<b>zz Title &lt;x&gt;</b>') && str_contains((string)$p['html'], '<b>world</b>'), 'telegram: title escaped, body formatting kept');
    $assert(str_contains((string)$p['html'], 'href="https://example.com/a"'), 'telegram: link rendered');
    $publisher = SocialPublisherRegistry::get('telegram');
    $composed = $publisher->compose(SocialPostsRepository::find($postId) ?? [], [], ['chat_id' => '@zz_preview']);
    $assert($steps[0]['text'] === $composed['text'], 'telegram: preview text is exactly what publish() composes');

    // --- unsaved candidate is reflected, never persisted ----------------------------------------
    $u = SocialPreview::forPost($postId, ['title' => 'zz Unsaved title', 'body' => 'zz new body']);
    $assert(str_contains((string)$u['html'], 'zz Unsaved title') && str_contains((string)$u['html'], 'zz new body'), 'unsaved: edits appear in the preview');
    $assert(SocialPostsRepository::find($postId) === $rowBefore, 'unsaved: saved post row is untouched');

    // --- another channel for the same content -----------------------------------------------------
    $m = SocialPreview::forPost($postId, ['channel_id' => $manualChannel]);
    $assert(empty($m['supported']) && (string)$m['warnings'][0] !== '', 'driver without preview: graceful warning, supported=false');

    // --- new post (id 0) ---------------------------------------------------------------------------
    $n = SocialPreview::forPost(0, ['channel_id' => $tgChannel, 'title' => 'zz brand new', 'body' => 'x']);
    $assert(!empty($n['supported']) && str_contains((string)$n['html'], 'zz brand new'), 'new post (id 0): previews without saving');
    $missing = false;
    try {
        SocialPreview::forPost(999999999);
    } catch (InvalidArgumentException $e) {
        $missing = $e->getMessage() === 'post not found';
    }
    $assert($missing, 'unknown post id: not found');

    // --- long text: real chunking rule (4000) -----------------------------------------------------
    $long = SocialPreview::forPost($postId, ['body' => str_repeat('word ', 1700)]);
    $lsteps = $long['plan']['steps'];
    $okLen = count($lsteps) >= 2;
    foreach ($lsteps as $st) {
        $okLen = $okLen && $st['type'] === 'message' && mb_strlen((string)$st['text']) <= BotClient::MESSAGE_MAX;
    }
    $assert($okLen, 'long text: split into <=' . BotClient::MESSAGE_MAX . ' char messages like BotClient');

    // --- markup warnings ---------------------------------------------------------------------------
    $bad = SocialPreview::forPost($postId, ['body' => '<div>no</div> <b>open']);
    $assert(count($bad['warnings']) >= 2, 'invalid telegram markup: warns (unsupported tag, unclosed tag)');

    // --- BotClient planner = real caption rules -----------------------------------------------------
    $short = BotClient::planTelegram(str_repeat('a', 1024), 1, 'HTML', true);
    $assert($short['steps'][0]['type'] === 'photo' && $short['steps'][0]['caption'] === true && count($short['steps']) === 1, 'planner: 1024 chars fit the photo caption');
    $over = BotClient::planTelegram(str_repeat('a', 1025), 1, 'HTML', true);
    $assert($over['steps'][0]['caption'] === false && $over['steps'][1]['type'] === 'message', 'planner: 1025 chars → photo without caption + message');
    $withMarkup = BotClient::planTelegram('short', 1, 'HTML', true, ['inline_keyboard' => []]);
    $assert($withMarkup['steps'][0]['caption'] === false, 'planner: reply markup disables the caption');
    $album = BotClient::planTelegram('x', 12, 'HTML', true);
    $assert($album['steps'][0]['type'] === 'album' && $album['steps'][0]['count'] === BotClient::ALBUM_MAX && $album['images_dropped'] === 2, 'planner: album capped at 10');
    $video = BotClient::planTelegram(str_repeat('a', 1500), 0, 'HTML', true, null, true);
    $assert($video['steps'][0]['type'] === 'video' && $video['steps'][0]['truncated'] === true && mb_strlen((string)$video['steps'][0]['text']) === BotClient::CAPTION_MAX, 'planner: video caption truncated like sendTelegramVideo');
    $assert(BotClient::telegramCaption('abc', null, false) === '' && BotClient::telegramCaption('abc', null, true) === 'abc', 'telegramCaption: attach flag');

    // --- blog (sites) preview through the real storefront ------------------------------------------
    if ($siteChannel > 0) {
        $b = SocialPreview::forPost(0, [
            'channel_id' => $siteChannel, 'format' => 'article', 'title' => 'zz Blog preview title',
            'html_body' => '<h2>zz heading</h2><p>zz paragraph</p>', 'body' => 'zz paragraph',
        ]);
        $html = (string)($b['html'] ?? '');
        $assert(($b['mode'] ?? '') === 'frame' && str_contains($html, 'zz Blog preview title'), 'blog: rendered through the storefront with the draft title');
        $assert(str_contains($html, 'noindex') && !preg_match('/<link[^>]+rel=["\']canonical/i', $html), 'blog: noindex and no canonical');
        $assert(!str_contains($html, '</body></html></body>') && substr_count(strtolower($html), '<html') === 1, 'blog: one well-formed document');
        $drift = SocialPreview::forPost(0, ['channel_id' => $siteChannel, 'format' => 'article', 'title' => 'zz Other title', 'html_body' => '<p>zz</p>']);
        $assert(str_contains((string)$drift['html'], 'zz Other title') && !str_contains((string)$drift['html'], 'zz Blog preview title'), 'blog: text edits are reflected (no cache between previews)');
    } else {
        echo "SKIP blog preview (sites disabled)\n";
    }

    // --- nothing was written ------------------------------------------------------------------------
    $after = $snapshotDb();
    $assert($after === $dbBefore, 'previews created no post / outbox / journal rows');
    $assert(SocialPostsRepository::find($postId) === $rowBefore, 'previews left the post row (status, date, content) untouched');

    // --- share links: signed, stateless, scoped to one post, expiring -----------------------------
    $otherPost = SocialPostsRepository::create([
        'channel_id' => $tgChannel, 'locale' => 'ru', 'format' => 'text', 'title' => 'zz other post', 'body' => 'secret other', 'content_status' => 'draft',
    ]);
    $postIds[] = $otherPost;
    $outboxBefore = $count('base_social_outbox');
    $tokenOf = static fn (array $link): string => (string)substr((string)parse_url($link['url'], PHP_URL_PATH), strlen('/social/preview/'));
    $l1 = SocialPreviewTokens::create($postId);
    $token = $tokenOf($l1);
    $assert(preg_match('/^\d+-0-\d+-[a-f0-9]{64}$/', $token) === 1 && str_ends_with($l1['url'], '/social/preview/' . $token), 'link: absolute url carries a signed token');
    $assert(abs($l1['expires_at'] - (time() + 86400)) < 5 && $l1['ttl_hours'] === 24, 'link: default lifetime is 24h');
    $res = SocialPreviewTokens::resolve($token);
    $assert($res !== null && $res['post_id'] === $postId && $res['channel_id'] === 0, 'link: resolves to its one post');
    $assert(SocialPreviewTokens::resolve('zz') === null && SocialPreviewTokens::resolve(str_repeat('0', 64)) === null && SocialPreviewTokens::resolve('') === null, 'link: malformed tokens resolve to nothing');

    // forgery: the signature must not transfer to another post / channel / expiry
    [$pid, $cid, $exp, $sig] = explode('-', $token);
    $assert(SocialPreviewTokens::resolve($otherPost . "-$cid-$exp-$sig") === null, 'link: signature does not transfer to another post');
    $assert(SocialPreviewTokens::resolve("$pid-$tgChannel-$exp-$sig") === null, 'link: signature does not transfer to another channel');
    $assert(SocialPreviewTokens::resolve("$pid-$cid-" . ($exp + 3600) . "-$sig") === null, 'link: expiry cannot be extended');
    $assert(SocialPreviewTokens::resolve("$pid-$cid-$exp-" . strrev($sig)) === null, 'link: tampered signature rejected');
    $viaLink = SocialPreview::forPost($res['post_id']);
    $assert(!str_contains((string)$viaLink['html'], 'secret other'), 'link: page content never includes another post');

    // latest saved revision, not a snapshot taken at link creation
    SocialPostsRepository::update($postId, ['title' => 'zz Title v2']);
    $viaLink = SocialPreview::forPost(SocialPreviewTokens::resolve($token)['post_id']);
    $assert(str_contains((string)$viaLink['html'], 'zz Title v2'), 'link: shows the latest saved revision after an edit');

    // expiry: correctly signed tokens that are already expired / live longer than allowed
    $sign = new ReflectionMethod(SocialPreviewTokens::class, 'sign');
    $sign->setAccessible(true);
    $past = time() - 5;
    $expired = $postId . '-0-' . $past . '-' . $sign->invoke(null, $postId, 0, $past);
    $assert(SocialPreviewTokens::resolve($expired) === null, 'link: expired token no longer resolves');
    $far = time() + 100 * 3600;
    $tooLong = $postId . '-0-' . $far . '-' . $sign->invoke(null, $postId, 0, $far);
    $assert(SocialPreviewTokens::resolve($tooLong) === null, 'link: lifetime beyond the maximum is refused');
    $l3 = SocialPreviewTokens::create($postId, 720, $tgChannel);
    $assert($l3['ttl_hours'] === SocialPreviewTokens::MAX_TTL_HOURS && $l3['channel_id'] === $tgChannel, 'link: lifetime capped, channel pinned');
    $assert((SocialPreviewTokens::resolve($tokenOf($l3))['channel_id'] ?? 0) === $tgChannel, 'link: pinned channel is part of the signed token');

    // unknown posts are rejected; links never touch publication state
    $threw = false;
    try {
        SocialPreviewTokens::create(999999999);
    } catch (InvalidArgumentException $e) {
        $threw = true;
    }
    $assert($threw, 'link: cannot be created for an unknown post');
    $assert($count('base_social_outbox') === $outboxBefore, 'links: no outbox rows created');
    $rowNow = SocialPostsRepository::find($postId);
    $assert($rowNow['content_status'] === $rowBefore['content_status'] && (int)$rowNow['publish_at'] === (int)$rowBefore['publish_at'], 'links: post status and date unchanged');

    // deleting the post kills its links (nothing left to show)
    $t4 = $tokenOf(SocialPreviewTokens::create($otherPost, 1));
    SocialPostsRepository::delete($otherPost);
    $gone = false;
    try {
        SocialPreview::forPost((int)SocialPreviewTokens::resolve($t4)['post_id']);
    } catch (InvalidArgumentException $e) {
        $gone = $e->getMessage() === 'post not found';
    }
    $assert($gone, 'delete post: its link no longer shows anything');
} catch (Throwable $e) {
    $assert(false, 'exception: ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    try {
        foreach ($postIds as $id) {
            $pdo->prepare('DELETE FROM base_social_outbox WHERE POST_ID=?')->execute([$id]);
            SocialPostsRepository::delete($id);
        }
        foreach ($channelIds as $id) {
            SocialChannelsRepository::delete($id);
        }
    } catch (Throwable $e) {
        echo 'WARN cleanup: ' . $e->getMessage() . "\n";
    }
}

echo $failed === 0 ? "social preview: all ok\n" : "social preview: {$failed} FAILED\n";
exit($failed === 0 ? 0 : 1);
