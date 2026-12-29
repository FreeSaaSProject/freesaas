<?php
declare(strict_types=1);

$message = '';
$error = '';
$editId = (int)($_GET['edit'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = trim((string)($_POST['action'] ?? 'save'));
    if ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id > 0 && BotChatsRepository::delete($id)) {
            $message = t('bots.chats.flash.deleted');
        } else {
            $error = t('bots.chats.err.delete');
        }
    } elseif ($action === 'toggle') {
        $id = (int)($_POST['id'] ?? 0);
        $enabled = !empty($_POST['enabled']);
        if ($id > 0 && BotChatsRepository::setEnabled($id, $enabled)) {
            $message = t('bots.chats.flash.saved');
        } else {
            $error = t('bots.chats.err.save');
        }
    } elseif ($action === 'resolve') {
        $r = BotChatsRepository::resolveMissing();
        if ($r['filled'] > 0) {
            $message = t('bots.chats.flash.resolved', ['n' => (string)$r['filled']]);
        }
        if ($r['failed'] > 0) {
            $tokenBad = false;
            foreach ($r['errors'] as $one) {
                if ($one === 'no token' || str_contains($one, '401') || str_contains($one, 'access_token')) {
                    $tokenBad = true;
                }
            }
            $error = t($tokenBad ? 'bots.chats.err.no_token' : 'bots.chats.err.resolve');
        } elseif ($r['filled'] === 0 && $message === '') {
            $message = t('bots.chats.flash.nothing');
        }
    } elseif ($action === 'update') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id > 0 && BotChatsRepository::updateMeta($id, [
            'title' => (string)($_POST['title'] ?? ''),
            'purpose' => (string)($_POST['purpose'] ?? ''),
            'description' => (string)($_POST['description'] ?? ''),
        ])) {
            $message = t('bots.chats.flash.saved');
            $editId = 0;
        } else {
            $error = t('bots.chats.err.save');
            $editId = $id;
        }
    } else {
        $chatId = trim((string)($_POST['chat_id'] ?? ''));
        $platform = BotChatsRepository::normalizePlatform((string)($_POST['platform'] ?? 'max'));
        $title = trim((string)($_POST['title'] ?? ''));
        $purpose = trim((string)($_POST['purpose'] ?? ''));
        $description = trim((string)($_POST['description'] ?? ''));
        $enabled = !empty($_POST['enabled']);
        if ($chatId === '') {
            $error = t('bots.chats.err.chat_id');
        } else {
            $saved = BotChatsRepository::upsert([
                'platform' => $platform,
                'chat_id' => $chatId,
                'title' => $title,
                'purpose' => $purpose,
                'description' => $description,
                'enabled' => $enabled,
            ]);
            if ($saved > 0) {
                if ($title === '') {
                    BotChatsRepository::fillTitle($platform, $chatId);
                }
                $message = t('bots.chats.flash.saved');
            } else {
                $error = t('bots.chats.err.save');
            }
        }
    }
}

$q = trim((string)($_GET['q'] ?? ''));
$list = BotChatsRepository::list(['q' => $q, 'limit' => 200]);
$untitled = 0;
foreach ($list['items'] as $row) {
    if ($row['title'] === '') {
        $untitled++;
    }
}

if (AgentHttp::wantsJson()) {
    AgentHttp::emit([
        'ok' => $error === '',
        'message' => $message,
        'error' => $error,
        'items' => $list['items'],
        'total' => $list['total'],
        'untitled' => $untitled,
        'q' => $q,
    ]);
}

View::render('chats', [
    'title' => t('bots.chats.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('bots.menu.chats'), 'current' => true],
    ]),
    'items' => $list['items'],
    'total' => $list['total'],
    'untitled' => $untitled,
    'edit_id' => $editId,
    'q' => $q,
    'message' => $message,
    'error' => $error,
], 'layout', 'bots');
