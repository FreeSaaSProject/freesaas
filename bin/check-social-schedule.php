#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * social schedule regression: ONE outbox row per post, moved by every entry point
 * (schedulePost / updatePost = editor + social.posts.update / publishNow), cancel via unschedulePost,
 * explicit SocialScheduleException once delivery started (no half-applied date), no duplicates.
 * Uses a throwaway `manual` channel (no network); rows are removed even on failure.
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

if (!ModuleManager::isEnabled('social') || !class_exists('SocialWorkflow', false) || !Database::tableExists('base_social_outbox')) {
    echo "SKIP social disabled\n";
    exit(0);
}

$pdo = Database::pdo();
$channelId = 0;
$postIds = [];

$rows = static fn (int $postId): array => SocialOutboxRepository::list(['post_id' => $postId], 50);
$live = static fn (int $postId): array => array_values(array_filter(
    SocialOutboxRepository::list(['post_id' => $postId], 50),
    static fn (array $r): bool => (string)$r['delivery_status'] !== 'cancelled'
));
$setStatus = static function (int $outboxId, string $status) use ($pdo): void {
    $pdo->prepare('UPDATE base_social_outbox SET DELIVERY_STATUS=?, LOCKED_UNTIL=0 WHERE ID=?')->execute([$status, $outboxId]);
};
$mkPost = static function (string $title) use (&$channelId, &$postIds): int {
    $id = SocialPostsRepository::create([
        'channel_id' => $channelId,
        'locale' => 'ru',
        'format' => 'text',
        'title' => $title,
        'body' => 'zz schedule check',
        'content_status' => 'draft',
    ]);
    $postIds[] = $id;

    return $id;
};
$throws = static function (callable $fn): ?SocialScheduleException {
    try {
        $fn();
    } catch (SocialScheduleException $e) {
        return $e;
    }

    return null;
};

try {
    $channelId = SocialChannelsRepository::create([
        'driver' => 'manual', 'name' => 'zz schedule check', 'locale' => 'ru', 'enabled' => 1, 'approval_mode' => 'manual_place',
    ]);
    $t1 = time() + 3600;
    $t2 = time() + 7200;
    $t3 = time() + 10800;

    // --- schedule → re-schedule moves the same pending row -------------------------------------
    $p = $mkPost('zz sched A');
    $o1 = SocialWorkflow::schedulePost($p, $t1);
    $assert(count($live($p)) === 1 && (int)$live($p)[0]['publish_at'] === $t1, 'schedule: one pending row at T1');
    $o2 = SocialWorkflow::schedulePost($p, $t2);
    $r = SocialOutboxRepository::find($o2);
    $assert($o2 === $o1 && count($live($p)) === 1, 're-schedule: same outbox row, no duplicate');
    $assert($r !== null && (int)$r['publish_at'] === $t2 && (int)$r['next_attempt_at'] === 0, 're-schedule: outbox publish_at moved to T2, attempt gate reset');
    $assert((int)SocialPostsRepository::find($p)['publish_at'] === $t2, 're-schedule: post and outbox dates agree');

    // --- editor / social.posts.update (SocialWorkflow::updatePost) -----------------------------
    SocialWorkflow::updatePost($p, ['publish_at' => $t3]);
    $r = SocialOutboxRepository::find($o1);
    $assert($r !== null && (int)$r['publish_at'] === $t3 && count($live($p)) === 1, 'updatePost: publish_at change moves the pending row');
    $pdo->prepare('UPDATE base_social_outbox SET NEXT_ATTEMPT_AT=? WHERE ID=?')->execute([time() + 86400, $o1]);
    SocialWorkflow::updatePost($p, ['title' => 'zz sched A edited']);
    $r = SocialOutboxRepository::find($o1);
    $assert($r !== null && (int)$r['publish_at'] === $t3 && (int)$r['next_attempt_at'] > time(), 'updatePost: content-only edit leaves the row alone');
    $threw = null;
    try {
        SocialWorkflow::updatePost($p, ['publish_at' => 0]);
    } catch (InvalidArgumentException $e) {
        $threw = $e;
    }
    $assert($threw !== null && (int)SocialPostsRepository::find($p)['publish_at'] === $t3, 'updatePost: clearing the date of a scheduled post is refused');

    // --- failed_temp row is moved back to pending, not duplicated ------------------------------
    $setStatus($o1, 'failed_temp');
    SocialWorkflow::schedulePost($p, $t1);
    $r = SocialOutboxRepository::find($o1);
    $assert($r !== null && (string)$r['delivery_status'] === 'pending' && count($live($p)) === 1, 're-schedule: failed_temp row is re-armed, not duplicated');

    // --- publish now reuses the scheduled row ---------------------------------------------------
    $o3 = SocialWorkflow::publishNow($p);
    $assert($o3 === $o1 && count($live($p)) === 1, 'publish now after schedule: same row, no duplicate send');
    $o4 = SocialWorkflow::publishNow($p);
    $assert($o4 === $o1 && count($live($p)) === 1, 'publish now twice: still one row');

    // --- cancel ---------------------------------------------------------------------------------
    $p2 = $mkPost('zz sched B');
    $b1 = SocialWorkflow::schedulePost($p2, $t1);
    $n = SocialWorkflow::unschedulePost($p2);
    $r = SocialOutboxRepository::find($b1);
    $assert($n === 1 && $r !== null && (string)$r['delivery_status'] === 'cancelled', 'unschedule: outbox row cancelled');
    $assert((string)SocialPostsRepository::find($p2)['content_status'] === 'draft', 'unschedule: post back to draft');
    $assert(SocialWorkflow::unschedulePost($p2) === 0, 'unschedule: idempotent when nothing is scheduled');
    $b2 = SocialWorkflow::schedulePost($p2, $t2);
    $assert($b2 !== $b1 && (string)SocialOutboxRepository::find($b1)['delivery_status'] === 'cancelled'
        && count($live($p2)) === 1, 'schedule after cancel: new row, cancelled row stays cancelled');

    // --- delivery started: explicit error, nothing changes -------------------------------------
    $p3 = $mkPost('zz sched C');
    $c1 = SocialWorkflow::schedulePost($p3, $t1);
    foreach (['claiming', 'sending'] as $state) {
        $setStatus($c1, $state);
        $e = $throws(static fn () => SocialWorkflow::schedulePost($p3, $t3));
        $assert($e !== null && $e->reason() === SocialScheduleException::IN_FLIGHT, "$state: schedule → in_flight error");
        $e = $throws(static fn () => SocialWorkflow::updatePost($p3, ['publish_at' => $t3]));
        $assert($e !== null && $e->reason() === SocialScheduleException::IN_FLIGHT, "$state: updatePost(publish_at) → in_flight error");
        $assert((int)SocialPostsRepository::find($p3)['publish_at'] === $t1, "$state: post date NOT changed after refused move");
        $e = $throws(static fn () => SocialWorkflow::publishNow($p3));
        $assert($e !== null && count($live($p3)) === 1 && (int)SocialPostsRepository::find($p3)['publish_at'] === $t1, "$state: publish now refused, no second row");
        $e = $throws(static fn () => SocialWorkflow::unschedulePost($p3));
        $assert($e !== null && (string)SocialOutboxRepository::find($c1)['delivery_status'] === $state
            && (string)SocialPostsRepository::find($p3)['content_status'] === 'scheduled', "$state: unschedule refused, row and post untouched");
        // Content that would reach the channel is refused too (nothing written); a no-op re-save and
        // non-delivered fields (timezone) are fine.
        $titleBefore = (string)SocialPostsRepository::find($p3)['title'];
        $e = $throws(static fn () => SocialWorkflow::updatePost($p3, ['title' => 'zz sched C ' . $state]));
        $assert($e !== null && $e->reason() === SocialScheduleException::IN_FLIGHT
            && (string)SocialPostsRepository::find($p3)['title'] === $titleBefore, "$state: content edit → in_flight error, post text untouched");
        $e = $throws(static fn () => SocialWorkflow::updatePost($p3, ['media' => [['asset_id' => 0, 'media_attachment_id' => 987654321, 'sort' => 0]]]));
        $assert($e !== null && $e->reason() === SocialScheduleException::IN_FLIGHT, "$state: image change → in_flight error");
        $same = SocialPostsRepository::find($p3);
        $e = $throws(static fn () => SocialWorkflow::updatePost($p3, [
            'title' => $same['title'], 'body' => $same['body'], 'publish_at' => $same['publish_at'], 'timezone' => 'UTC',
        ]));
        $assert($e === null, "$state: no-op re-save is not an error");
    }

    // --- content sync: snapshot + revision follow edits, date is kept ---------------------------
    $p4 = $mkPost('zz sched D');
    $d1 = SocialWorkflow::schedulePost($p4, $t2);
    $rev0 = (int)SocialOutboxRepository::find($d1)['payload_revision'];
    $pdo->prepare('UPDATE base_social_outbox SET NEXT_ATTEMPT_AT=? WHERE ID=?')->execute([time() + 5000, $d1]);
    SocialWorkflow::updatePost($p4, [
        'title' => 'zz sched D new title',
        'body' => 'new body https://example.com/new-link',
        'utm_campaign' => 'zz_camp',
        'hashtag_ids' => [],
        'media' => [['asset_id' => 0, 'media_attachment_id' => 987654321, 'sort' => 0]],
    ]);
    $r = SocialOutboxRepository::find($d1);
    $snap = (array)($r['payload_snapshot']['post'] ?? []);
    $assert($r !== null && (int)$r['payload_revision'] > $rev0
        && (int)$r['payload_revision'] === (int)SocialPostsRepository::find($p4)['revision'], 'content edit: outbox revision follows the post');
    $assert(($snap['title'] ?? '') === 'zz sched D new title' && str_contains((string)($snap['body'] ?? ''), 'example.com/new-link')
        && ($snap['utm_campaign'] ?? '') === 'zz_camp', 'content edit: snapshot has new title, text/link and UTM');
    $assert((int)(($snap['media'][0]['media_attachment_id'] ?? 0)) === 987654321, 'content edit: snapshot has new image');
    $assert((int)$r['publish_at'] === $t2 && (int)$r['next_attempt_at'] > time() && count($live($p4)) === 1
        && $d1 === (int)$live($p4)[0]['id'], 'content edit: date and retry gate kept, same single row');
    $setStatus($d1, 'failed_temp');
    SocialWorkflow::updatePost($p4, ['body' => 'second edit']);
    $r = SocialOutboxRepository::find($d1);
    $assert($r !== null && (string)$r['delivery_status'] === 'failed_temp'
        && (string)($r['payload_snapshot']['post']['body'] ?? '') === 'second edit', 'content edit: failed_temp row refreshed, status kept');
    $revNow = (int)$r['payload_revision'];
    SocialWorkflow::updatePost($p4, ['body' => 'second edit', 'timezone' => 'UTC']);
    $assert((int)SocialOutboxRepository::find($d1)['payload_revision'] === $revNow, 'no-op re-save: snapshot not rewritten');

    // --- already sent: card editable, delivery history untouched -------------------------------
    $p5 = $mkPost('zz sched E');
    $s1 = SocialWorkflow::schedulePost($p5, $t1);
    $setStatus($s1, 'sent');
    $sentBefore = SocialOutboxRepository::find($s1);
    SocialWorkflow::updatePost($p5, ['title' => 'zz sched E edited', 'body' => 'edited after send', 'publish_at' => $t3]);
    $sentAfter = SocialOutboxRepository::find($s1);
    $assert((string)SocialPostsRepository::find($p5)['title'] === 'zz sched E edited', 'sent: card edit allowed');
    $assert($sentAfter === $sentBefore && count($rows($p5)) === 1, 'sent: outbox row (history) unchanged, no new row');

    // --- already sent --------------------------------------------------------------------------
    $setStatus($c1, 'sent');
    $e = $throws(static fn () => SocialWorkflow::schedulePost($p3, $t2));
    $assert($e !== null && $e->reason() === SocialScheduleException::ALREADY_SENT, 'sent: schedule → already_sent error');
    $e = $throws(static fn () => SocialWorkflow::unschedulePost($p3));
    $assert($e !== null && $e->reason() === SocialScheduleException::ALREADY_SENT, 'sent: unschedule → already_sent error');
    $assert(count($rows($p3)) === 1, 'sent: no extra rows created');
} catch (Throwable $e) {
    $assert(false, 'exception: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    try {
        if ($postIds !== []) {
            $ph = implode(',', array_fill(0, count($postIds), '?'));
            $pdo->prepare("DELETE FROM base_social_outbox WHERE POST_ID IN ($ph)")->execute($postIds);
            foreach ($postIds as $pid) {
                SocialPostsRepository::delete($pid);
            }
        }
        if ($channelId > 0) {
            SocialChannelsRepository::delete($channelId);
        }
    } catch (Throwable $e) {
        echo 'WARN cleanup: ' . $e->getMessage() . "\n";
    }
}

echo $failed === 0 ? "check-social-schedule: OK\n" : "check-social-schedule: FAILED ($failed)\n";
exit($failed === 0 ? 0 : 1);
