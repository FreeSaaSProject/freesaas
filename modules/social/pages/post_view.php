<?php
declare(strict_types=1);

$id = (int)(Router::param('id') ?? 0);
$row = SocialPostsRepository::find($id);
if ($row === null) {
    http_response_code(404);
    echo t('social.err.not_found');
    return;
}

$wantsJson = AgentHttp::wantsJson();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'approve' && Auth::can('social.approve')) {
            SocialPostsRepository::approve($id);
            if ($wantsJson) {
                AgentHttp::emit(['ok' => true, 'post' => SocialPostsRepository::find($id)]);
            }
            flash('ok', t('social.flash.approved'));
        } elseif ($action === 'schedule' && Auth::can('social.publish')) {
            $outboxId = SocialWorkflow::schedulePost($id);
            if ($wantsJson) {
                AgentHttp::emit(['ok' => true, 'outbox_id' => $outboxId]);
            }
            flash('ok', t('social.flash.scheduled'));
        } elseif ($action === 'publish_now' && Auth::can('social.publish')) {
            $outboxId = SocialWorkflow::publishNow($id);
            if ($wantsJson) {
                AgentHttp::emit(['ok' => true, 'outbox_id' => $outboxId, 'outbox' => SocialOutboxRepository::find($outboxId)]);
            }
            flash('ok', t('social.flash.scheduled'));
        } elseif ($action === 'unschedule' && Auth::can('social.publish')) {
            $cancelled = SocialWorkflow::unschedulePost($id);
            if ($wantsJson) {
                AgentHttp::emit(['ok' => true, 'cancelled' => $cancelled, 'post' => SocialPostsRepository::find($id)]);
            }
            flash('ok', t('social.flash.unscheduled'));
        } elseif ($action === 'adapt' && Auth::can('social.edit')) {
            $newId = SocialWorkflow::adapt($id, [
                'locale' => (string)($_POST['locale'] ?? $row['locale']),
                'channel_id' => (int)($_POST['channel_id'] ?? $row['channel_id']),
            ]);
            if ($wantsJson) {
                AgentHttp::emit(['ok' => true, 'id' => $newId, 'post' => SocialPostsRepository::find($newId)]);
            }
            flash('ok', t('social.flash.created'));
            redirect('/social/posts/' . $newId . '/edit');
        }
    } catch (SocialScheduleException $e) {
        if ($wantsJson) {
            AgentHttp::error($e->getMessage(), 409, ['code' => $e->reason(), 'outbox_id' => $e->outboxId()]);
        }
        flash('error', $e->getMessage());
    } catch (Throwable $e) {
        if ($wantsJson) {
            AgentHttp::error($e->getMessage(), 400);
        }
        flash('error', $e->getMessage());
    }
    redirect('/social/posts/' . $id);
}

$outbox = SocialOutboxRepository::list(['post_id' => $id], 20);
$channels = SocialChannelsRepository::listAll(true);

if ($wantsJson) {
    AgentHttp::emit(['ok' => true, 'post' => $row, 'outbox' => $outbox]);
}

View::render('post_view', [
    'title' => (string)($row['title'] !== '' ? $row['title'] : ('#' . $id)),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('social.menu.calendar'), 'href' => '/social/calendar'],
        ['label' => (string)($row['title'] !== '' ? $row['title'] : ('#' . $id)), 'current' => true],
    ]),
    'row' => $row,
    'outbox' => $outbox,
    'channels' => $channels,
], 'layout', 'social');
