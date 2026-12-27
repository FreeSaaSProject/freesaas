<?php
declare(strict_types=1);

$tools = [];
if (class_exists('AssistantTools', false)) {
    foreach (AssistantTools::availableOps() as $op) {
        $tools[] = [
            'id' => $op['id'],
            'side_effect' => $op['side_effect'],
            'description' => $op['description'],
        ];
    }
}

$history = [];
if (class_exists('AssistantDialog', false) && Auth::userId() > 0) {
    $history = AssistantDialog::uiHistory(Auth::userId());
}

// Separate chats (module memory): /assistant = new chat, ?chat=, ?project=, ?dialog=1 = the shared dialog.
$chats = null;
if (AssistantChats::enabled()) {
    $store = AssistantChats::store();
    $chatId = (int)($_GET['chat'] ?? 0);
    $projectId = (int)($_GET['project'] ?? 0);
    $chat = $chatId > 0 ? $store->chat($chatId) : null;
    $project = $chat === null && $projectId > 0 ? $store->project($projectId) : null;
    if (($chatId > 0 && $chat === null) || ($chatId < 1 && $projectId > 0 && $project === null)) {
        // A foreign chat and a missing one look the same.
        http_response_code(404);
        View::render('error', ['title' => t('core.common.not_found'), 'message' => t('assistant.chats.err.not_found')], 'layout');
        return;
    }
    $inProject = (int)($chat['project_id'] ?? $project['id'] ?? 0);
    $js = [];
    foreach (['retry', 'allow', 'allow_all', 'error', 'nothing', 'edit', 'version', 'version_prev', 'version_next', 'delete_chat', 'delete_project', 'new_project', 'rename', 'pin', 'unpin', 'move', 'move_out', 'egress_on', 'egress_off', 'archive', 'unarchived', 'delete', 'back'] as $k) {
        $js[$k] = t('assistant.chats.js.' . $k);
    }
    $js += ['send' => t('assistant.chat.send'), 'cancel' => t('assistant.chats.form.cancel'), 'edit_project' => t('assistant.chats.project.edit')];
    $chats = [
        'side' => AssistantChats::side($inProject, !empty($_GET['archived']), !empty($_GET['all'])),
        'chat' => $chat,
        'project' => $project,
        'chat_id' => $chat !== null ? $chatId : 0,
        'project_id' => $inProject,
        'dialog' => $chat === null && $project === null && !empty($_GET['dialog']),
        'profiles' => AssistantChats::profiles(),
        'files' => $project !== null ? (new MemFiles(MemScope::current()))->of(MemFiles::PROJECT, $projectId) : [],
        'attach' => MemFileReader::ready() ? [
            'max' => MemFileReader::MAX_FILES,
            'remove' => t('assistant.chats.attach_remove'),
            'many' => t('assistant.chats.attach_many', ['n' => (string)MemFileReader::MAX_FILES]),
            'type' => t('assistant.chats.attach_type'),
        ] : [],
        'collapsed' => ($_COOKIE['achats_side'] ?? '') === '0',
        'width' => max(0, min(900, (int)($_COOKIE['achats_width'] ?? 0))),
        'js' => $js,
    ];
    if (!$chats['dialog']) {
        $history = $chat !== null ? AssistantChats::uiHistory($chatId) : [];
    }
}

$voice = null;
if (AssistantVoice::enabled()) {
    // The whole admin denies the microphone; this page needs it for voice questions.
    header('Permissions-Policy: camera=(), microphone=(self), geolocation=(), payment=()');
    foreach (['record', 'stop', 'recording', 'allow_mic', 'recognizing', 'denied', 'slow', 'failed'] as $k) {
        $voice[$k] = t('assistant.voice.js.' . $k);
    }
}

$seedQ = isset($_GET['q']) ? trim((string)$_GET['q']) : '';
if (function_exists('mb_substr')) {
    $seedQ = mb_substr($seedQ, 0, 2000);
} else {
    $seedQ = substr($seedQ, 0, 2000);
}

$menuLabels = [];
foreach (ModuleManager::menuItems() as $item) {
    $path = parse_url((string)($item['path'] ?? ''), PHP_URL_PATH);
    $path = is_string($path) && $path !== '' ? $path : (string)($item['path'] ?? '');
    $path = rtrim($path, '/') ?: '/';
    $title = trim((string)($item['title'] ?? ''));
    if ($path === '' || $title === '') {
        continue;
    }
    // Prefer shortest path wins only if empty — keep first (usually best menu match).
    if (!isset($menuLabels[$path])) {
        $menuLabels[$path] = $title;
    }
}

$an = static function (string $key, array $replace = []): string {
    return class_exists('AssistantConfig', false)
        ? AssistantConfig::t($key, $replace)
        : t($key, $replace);
};

View::render('chat', [
    'title' => $an('assistant.chat.title'),
    'tools' => $tools,
    'history' => $history,
    'chats' => $chats,
    'voice' => $voice,
    'seed_q' => $seedQ,
    'admin_base' => class_exists('AssistantLinks', false) ? AssistantLinks::base() : '',
    'menu_labels' => $menuLabels,
    'main_flush' => true,
    'i18n' => AssistantDialog::usageLabels() + [
        'send' => t('assistant.chat.send'),
        'copy' => t('assistant.chats.js.copy'),
        'copied' => t('assistant.chats.js.copied'),
        'sources' => t('assistant.chats.js.sources'),
        'thoughts' => t('assistant.chats.js.thoughts'),
        'no_file' => t('assistant.chats.js.no_file'),
        'thinking' => t('assistant.chat.thinking'),
        'you' => t('assistant.chat.you'),
        'assistant' => $an('assistant.chat.assistant'),
        'error' => t('assistant.chat.error'),
        'empty' => t('assistant.chat.empty'),
        'confirm' => t('assistant.confirm.btn'),
        'cancel' => t('assistant.confirm.cancel'),
        'confirm_all' => t('assistant.confirm.btn_all'),
        'cancel_all' => t('assistant.confirm.cancel_all'),
        'pending' => t('assistant.confirm.pending', ['summary' => '{summary}']),
        'pending_n' => t('assistant.confirm.pending_n', ['n' => '{n}']),
        'confirm_done' => t('assistant.confirm.done'),
        'confirm_cancelled' => t('assistant.confirm.cancelled'),
        'show_on_screen' => t('assistant.ui.show_on_screen'),
        'mirror_hint' => t('assistant.ui.mirror_hint'),
        'clear' => t('assistant.chat.clear'),
        'cleared' => t('assistant.chat.cleared'),
        'tools' => t('assistant.tool.trace'),
        'tool_pending' => t('assistant.tool.pending'),
        'tool_forbidden' => t('assistant.tool.forbidden'),
        'fb_rate' => t('assistant.feedback.rate'),
        'fb_good' => t('assistant.feedback.good'),
        'check_facts' => class_exists('FactCheck', false) && Auth::can('factcheck.use') ? t('assistant.chat.check_facts') : '',
        'check_facts_ask' => t('assistant.chat.check_facts_ask'),
        'check_facts_title' => t('assistant.chat.check_facts_title'),
        'check_facts_hint' => t('assistant.chat.check_facts_hint'),
        'check_facts_go' => t('assistant.chat.check_facts_go'),
        'check_facts_cancel' => t('assistant.chat.check_facts_cancel'),
        'fb_bad' => t('assistant.feedback.bad'),
        'fb_thanks' => t('assistant.feedback.thanks'),
        'fb_need_reason' => t('assistant.feedback.err.need_reason'),
        'fb_err' => t('assistant.feedback.err.save'),
        'fb_reasons' => [
            'inaccurate' => t('assistant.feedback.reason.inaccurate'),
            'ignored_instructions' => t('assistant.feedback.reason.ignored_instructions'),
            'off_topic' => t('assistant.feedback.reason.off_topic'),
            'lost_context' => t('assistant.feedback.reason.lost_context'),
            'slow_or_errors' => t('assistant.feedback.reason.slow_or_errors'),
            'safety_legal' => t('assistant.feedback.reason.safety_legal'),
            'other' => t('assistant.feedback.reason.other'),
        ],
    ],
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => class_exists('AssistantConfig', false)
            ? AssistantConfig::displayName()
            : $an('assistant.menu.chat'), 'current' => true],
    ]),
], 'layout', 'assistant');
