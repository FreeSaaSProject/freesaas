<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$action = trim((string)($_POST['action'] ?? ''));
$itemId = trim((string)($_POST['item_id'] ?? ''));
$userId = (int)Auth::userId();
$msg = '';
$err = '';

try {
    if ($itemId === '' || strlen($itemId) > 120) {
        throw new InvalidArgumentException(t('advisor.err.no_item'));
    }
    if ($action === 'snooze') {
        AdvisorStateRepository::snooze($itemId, $userId);
        $msg = t('advisor.msg.snoozed', ['days' => (string)AdvisorStateRepository::SNOOZE_DAYS]);
    } elseif ($action === 'unsnooze') {
        AdvisorStateRepository::unsnooze($itemId, $userId);
        $msg = t('advisor.msg.unsnoozed');
    } elseif ($action === 'hide' || $action === 'unhide') {
        if (!Auth::can('advisor.manage')) {
            throw new RuntimeException(t('advisor.err.forbidden'));
        }
        if ($action === 'unhide') {
            AdvisorStateRepository::unhide($itemId);
            $msg = t('advisor.msg.unhidden');
        } else {
            if (empty($_POST['confirm']) || (string)$_POST['confirm'] === '0') {
                throw new RuntimeException(t('advisor.err.confirm_required'));
            }
            $item = AdvisorCollector::find($itemId);
            if ($item === null) {
                throw new RuntimeException(t('advisor.err.unknown_item'));
            }
            if (empty($item['hideable']) || $item['severity'] === 'danger') {
                throw new RuntimeException(t('advisor.err.not_hideable'));
            }
            AdvisorStateRepository::hide($itemId, $userId, (string)($_POST['note'] ?? ''));
            $msg = t('advisor.msg.hidden');
        }
    } else {
        throw new InvalidArgumentException('Unknown action');
    }
} catch (Throwable $e) {
    AgentHttp::rethrowIfCapture($e);
    $err = $e->getMessage();
}

if ($wantsJson) {
    if ($err !== '') {
        AgentHttp::error($err, 400);
    }
    AgentHttp::emit(['ok' => true, 'action' => $action, 'item_id' => $itemId, 'message' => $msg]);
}

$q = $err !== '' ? 'err=' . rawurlencode($err) : 'msg=' . rawurlencode($msg);
redirect('/advisor?' . $q);
