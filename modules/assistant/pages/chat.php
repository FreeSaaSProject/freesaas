<?php
declare(strict_types=1);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    AgentHttp::error('POST required', 405);
}

$raw = request_raw_body();
$bodyIn = [];
if ($raw !== '' && strpos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') !== false) {
    $decoded = json_decode($raw, true);
    if (is_array($decoded)) {
        $bodyIn = $decoded;
    }
}
if ($bodyIn === []) {
    $bodyIn = $_POST;
}

$userId = Auth::userId();
if ($userId < 1) {
    AssistantAccess::denyJson(401);
}

$message = trim((string)($bodyIn['message'] ?? ''));

// A separate chat (chat_id, 0 = new) keeps its own history; without it this is the shared dialog.
$chat = null;
$editId = 0;
$files = [];
if (isset($bodyIn['chat_id']) && AssistantChats::enabled()) {
    try {
        if (isset($_FILES['files'])) {
            // Refused files must not leave an empty chat behind: they are read before it is created.
            $profile = (string)($bodyIn['profile'] ?? '');
            $known = (int)$bodyIn['chat_id'];
            $files = AssistantChats::takeFiles(MemFileReader::uploaded($_FILES['files']), $profile !== '' || $known < 1 ? $profile : (string)AssistantChats::store()->requireChat($known)['profile']);
            $message = $message !== '' ? $message : MemFileReader::question($files);
        }
        $chat = AssistantChats::open($bodyIn, $message);
        if ($message !== '' && (int)($bodyIn['chat_id'] ?? 0) > 0 && (int)($bodyIn['edit_id'] ?? 0) > 0) {
            // A changed question: stored as a new version, everything after the old one leaves the conversation.
            $editId = AssistantChats::edit((int)$chat['id'], (int)$bodyIn['edit_id'], $message);
        }
    } catch (InvalidArgumentException $e) {
        AgentHttp::error($e->getMessage());
    }
}
$chatId = (int)($chat['id'] ?? 0);
$history = $chat !== null ? AssistantChats::history($chatId) : AssistantDialog::getHistory($userId);
$uiHistory = static fn (): array => $chat !== null ? AssistantChats::uiHistory($chatId) : AssistantDialog::uiHistory($userId);
$chatOut = $chat !== null ? ['chat_id' => $chatId, 'chat_title' => (string)$chat['title']] : [];

if ($editId > 0) {
    $chatOut['question_id'] = $editId;
} elseif ($message !== '') {
    $textConfirm = $files === [] ? AssistantHarness::tryResolveConfirmText($message, $userId) : null;
    if (is_array($textConfirm) && !empty($textConfirm['handled'])) {
        $blocks = [];
        if (!empty($textConfirm['ok']) || (int)($textConfirm['done'] ?? 0) > 0) {
            $reply = AssistantHarness::formatConfirmBatchDone($textConfirm, $blocks);
        } else {
            $reply = (string)($textConfirm['error'] ?? t('assistant.chat.error'));
        }
        AssistantChats::say($chat, 'user', $message);
        AssistantChats::say($chat, 'assistant', $reply, $blocks);
        AgentHttp::emit($chatOut + [
            'ok' => !empty($textConfirm['ok']),
            'text' => $reply,
            'pending_actions' => [],
            'tool_trace' => [],
            'profile' => null,
            'history' => $uiHistory(),
            'confirm_action' => (string)($textConfirm['action'] ?? ''),
            'confirm_result' => $textConfirm['result'] ?? null,
            'error' => !empty($textConfirm['ok']) ? '' : (string)($textConfirm['error'] ?? ''),
        ]);
        return;
    }
    $history[] = ['role' => 'user', 'content' => $message];
    if ($chat !== null) {
        $chatOut['question_id'] = AssistantChats::say($chat, 'user', $message, [], $files);
        $history = AssistantChats::history($chatId);
    }
} elseif ($chat !== null && $history !== [] && end($history)['role'] === 'user') {
    // Retry: the question is already stored, only the answer is missing.
} elseif ($chat === null && is_array($bodyIn['messages'] ?? null) && $bodyIn['messages'] !== []) {
    // Agent / legacy: treat provided messages as the full thread to run.
    $history = AssistantDialog::normalizeMessages($bodyIn['messages']);
} else {
    AgentHttp::error(t('assistant.chat.empty'));
}

if ($chat === null) {
    $history = AssistantDialog::trim($history);
}

$opts = [
    'user_id' => $userId,
    'timeout' => isset($bodyIn['timeout']) ? (int)$bodyIn['timeout'] : 90,
];
if (isset($bodyIn['profile'])) {
    $opts['profile'] = (string)$bodyIn['profile'];
}
if (isset($bodyIn['temperature'])) {
    $opts['temperature'] = (float)$bodyIn['temperature'];
}

// Page-chat (FAB): shrink tools to current module + help; inject screen JSON into prompt.
$mode = trim((string)($bodyIn['mode'] ?? ''));
$pageCtxRaw = $bodyIn['page_context'] ?? null;
if (($mode === 'page' || is_array($pageCtxRaw)) && class_exists('AssistantPageContext', false)) {
    $ctx = AssistantPageContext::fromClient(is_array($pageCtxRaw) ? $pageCtxRaw : []);
    if ($ctx !== []) {
        $opts['page_context'] = $ctx;
        $allOps = AssistantTools::availableOps();
        $filtered = AssistantPageContext::filterOpsForPage($ctx, $allOps);
        // Never leave the model with zero tools (e.g. module without agent.ops).
        $opts['ops'] = $filtered !== [] ? $filtered : $allOps;
        // Full catalog for assistant.tools.modules / list / unlock mid-run.
        $opts['full_ops'] = $allOps;
    }
}

if ($chat !== null && session_status() === PHP_SESSION_ACTIVE) {
    // Do not hold the session (and every other tab) while the model is thinking.
    session_write_close();
}

$opts['cards'] = true;
$result = AssistantChats::answer($chat, $history, $opts);
if (!$result['ok']) {
    $extra = ['tool_trace' => $result['tool_trace'], 'profile' => $result['profile']];
    if ($chat === null) {
        $extra += ['pending_actions' => $result['pending_actions'], 'history' => $uiHistory()];
    } elseif (!empty($result['need_egress'])) {
        $extra['need_egress'] = true;
    }
    AgentHttp::error($result['error'], !empty($result['need_egress']) ? 409 : 502, $chatOut + $extra);
}
$reply = $result['text'];
$pendingOut = $result['pending_actions'];

// Browser shadow UI (FAB / full chat). Bots never hit this page.
$uiActions = [];
if ($pendingOut !== [] && class_exists('AssistantUiActions', false)) {
    $opsForUi = [];
    if (isset($opts['full_ops']) && is_array($opts['full_ops'])) {
        $opsForUi = $opts['full_ops'];
    } elseif (isset($opts['ops']) && is_array($opts['ops'])) {
        $opsForUi = $opts['ops'];
    } elseif (class_exists('AssistantTools', false)) {
        $opsForUi = AssistantTools::availableOps();
    }
    $uiActions = AssistantUiActions::fromPending($pendingOut, $opsForUi);
}

AgentHttp::emit($chatOut + [
    'ok' => true,
    'text' => $reply,
    'pending_actions' => $pendingOut,
    'ui_actions' => $uiActions,
    'tool_trace' => $result['tool_trace'],
    'profile' => $result['profile'],
    'usage' => $result['usage'],
    'history' => $uiHistory(),
]);
