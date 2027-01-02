<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/NewsRepository.php';
require_once __DIR__ . '/lib/NewsStatusesRepository.php';
require_once __DIR__ . '/lib/NewsChecklistRepository.php';
require_once __DIR__ . '/lib/NewsLogsRepository.php';
require_once __DIR__ . '/lib/LikesRepository.php';
require_once __DIR__ . '/lib/NoticesRepository.php';
require_once __DIR__ . '/lib/NewsFavoritesRepository.php';
require_once __DIR__ . '/lib/MyTasksHabits.php';
require_once __DIR__ . '/lib/MyTasksHabitsBot.php';
require_once __DIR__ . '/lib/NewsBotPlugin.php';
require_once __DIR__ . '/lib/NewsCli.php';

StatusesRepository::registerFieldGroup([
    'title' => 'news.statuses.group',
    'when' => 'news',
    'fields' => [
        ['key' => 'SHOW_NEWS', 'label' => 'news.statuses.field.SHOW_NEWS', 'type' => 'checkbox'],
    ],
]);

Assets::register('news', [
    'css' => ['news.css'],
]);

$pages = [
    '/news' => ['permission' => 'core.news', 'methods' => ['GET'], 'file' => 'news.php'],
    '/news/new' => ['permission' => 'core.news', 'methods' => ['GET', 'POST'], 'file' => 'news_edit.php'],
    '/news-statuses' => ['permission' => 'core.news_statuses', 'methods' => ['GET'], 'file' => 'news_statuses.php'],
    '/news-statuses/new' => ['permission' => 'core.news_statuses', 'methods' => ['GET', 'POST'], 'file' => 'news_status_edit.php'],
    '/news-statuses/{id}/edit' => ['permission' => 'core.news_statuses', 'methods' => ['GET', 'POST'], 'file' => 'news_status_edit.php'],
    '/news/{id}' => ['permission' => 'core.news', 'methods' => ['GET', 'POST'], 'file' => 'news_item.php'],
    '/news/{id}/edit' => ['permission' => 'core.news', 'methods' => ['GET', 'POST'], 'file' => 'news_edit.php'],
    '/likes/mark-viewed' => ['permission' => 'core.home', 'methods' => ['POST'], 'file' => 'likes_mark_viewed.php'],
    '/ops/access-extend' => ['capability' => 'SUPERADMIN_ACCESS', 'methods' => ['GET', 'POST'], 'file' => 'access_extend.php'],
    '/core/jobs/habits-reminders' => ['public' => true, 'csrf' => false, 'methods' => ['POST', 'GET'], 'file' => 'jobs_habits_reminders.php'],
];

foreach ($pages as $path => $def) {
    $file = $def['file'];
    $route = [
        'module' => 'news',
        'methods' => $def['methods'],
    ];
    if (!empty($def['public'])) {
        $route['public'] = true;
    }
    if (array_key_exists('csrf', $def)) {
        $route['csrf'] = $def['csrf'];
    }
    if (!empty($def['permission'])) {
        $route['permission'] = $def['permission'];
    }
    if (!empty($def['capability'])) {
        $route['capability'] = $def['capability'];
    }
    $route['handler'] = static function () use ($file): void {
        require base_path('modules/news/pages/' . $file);
    };
    ModuleManager::registerRoute($path, $route);
}

NewsCli::register();

Cron::register('habits.reminders', [
    'module' => 'news',
    'label' => 'core.cron.job.habits_reminders',
    'every' => 5,
    'handler' => static function (): array {
        $r = MyTasksHabits::cronSendDueReminders(false);
        return [
            'ok' => true,
            'processed' => (int)($r['sent'] ?? 0),
            'message' => (string)($r['log'] ?? ''),
            'ymd' => (string)($r['ymd'] ?? ''),
            'checked' => (int)($r['checked'] ?? 0),
            'sent' => (int)($r['sent'] ?? 0),
        ];
    },
]);

EventBus::on('core.dashboard.catalog', static function ($catalog) {
    if (!is_array($catalog)) {
        $catalog = [];
    }
    $catalog[] = [
        'id' => 'core.likes',
        'title' => t('core.widget.likes.title'),
        'module' => 'news',
        'default_order' => 15,
        'default_on' => true,
    ];
    $catalog[] = [
        'id' => 'core.tickets',
        'title' => t('core.widget.tickets.title'),
        'module' => 'news',
        'default_order' => 30,
        'default_on' => true,
    ];
    if (Auth::can('core.news') && Database::tableExists('base_news')) {
        $feedOrder = 40;
        foreach (NewsRepository::typeTabs() as $tab) {
            $tid = (int)$tab['id'];
            $catalog[] = [
                'id' => 'core.feed.' . $tid,
                'title' => (string)$tab['label'],
                'module' => 'news',
                'default_order' => $feedOrder,
                'default_on' => true,
                'settings' => DashboardWidgets::limitSettingSchema(8, 1, 40),
            ];
            $feedOrder += 5;
        }
    }
    return $catalog;
});

EventBus::on('core.dashboard.widgets', static function ($widgets) {
    if (!is_array($widgets)) {
        $widgets = [];
    }

    if (DashboardWidgets::isEnabled('core.likes') && Database::tableExists('base_likes')) {
        $likeUid = Auth::userId();
        $likeGroups = $likeUid > 0 ? LikesRepository::groupedUnviewedForAuthor($likeUid, 30) : [];
        if ($likeGroups !== []) {
            $widgets[] = [
                'id' => 'core.likes',
                'title' => t('core.widget.likes.title'),
                'html' => View::capture('_widget_likes', [
                    'groups' => $likeGroups,
                    'beforeTs' => time() + 1,
                ], 'news'),
                'tone' => 'neutral',
                'size' => 'lg',
            ];
        }
    }

    $newsOpen = 0;
    if (Database::tableExists('base_news')) {
        try {
            $newsOpen = (int)Database::pdo()->query(
                'SELECT COUNT(*) FROM base_news WHERE DISABLED=0 AND HAS_CHILDREN=0 AND TYPE=2 AND STATUS=1'
            )->fetchColumn();
        } catch (Throwable $e) {
            $newsOpen = 0;
        }
    }
    if (DashboardWidgets::isEnabled('core.tickets')) {
        $widgets[] = [
            'id' => 'core.tickets',
            'title' => t('core.widget.tickets.title'),
            'body' => t('core.widget.tickets.body', ['n' => $newsOpen]),
            'tone' => $newsOpen > 0 ? 'warn' : 'ok',
            'href' => '/news?type=2&status=1',
            'size' => 'sm',
        ];
    }

    if (Auth::can('core.news') && Database::tableExists('base_news')) {
        $uid = Auth::userId();
        $statuses = NewsRepository::statuses();
        foreach (NewsRepository::typeTabs() as $tab) {
            $tid = (int)$tab['id'];
            $wid = 'core.feed.' . $tid;
            if (!DashboardWidgets::isEnabled($wid)) {
                continue;
            }
            $limit = (int)DashboardWidgets::setting($wid, 'limit', 8);
            if ($limit < 1) {
                $limit = 8;
            }
            if (class_exists('StageTiming', false)) {
                StageTiming::mark('Home: feed type ' . $tid);
            }
            $showingUnread = false;
            $folders = [];
            $result = ['items' => []];
            if ($tid >= 1 && $tid <= 3) {
                $unreadResult = NewsRepository::list([
                    'type' => $tid,
                    'unread' => true,
                    'limit' => $limit,
                    'user_id' => $uid,
                ]);
                if (!empty($unreadResult['items'])) {
                    $result = $unreadResult;
                    $showingUnread = true;
                }
            }
            if (!$showingUnread) {
                $result = NewsRepository::list([
                    'type' => $tid,
                    'limit' => $limit,
                    'user_id' => $uid,
                ]);
                $folders = is_array($result['folders'] ?? null) ? $result['folders'] : [];
            }
            $ids = [];
            foreach ($result['items'] as $n) {
                $ids[] = (int)$n['ID'];
            }
            $feedChipsPayload = EventBus::emit('core.news.feed_chips', [
                'ids' => $ids,
                'chips' => [],
            ]);
            $feedChips = is_array($feedChipsPayload) && is_array($feedChipsPayload['chips'] ?? null)
                ? $feedChipsPayload['chips']
                : [];
            $listHref = '/news?type=' . $tid . ($showingUnread ? '&unread=1' : '');
            $html = View::capture('_widget_feed', [
                'type' => $tid,
                'label' => (string)$tab['label'],
                'listHref' => $listHref,
                'add' => $tab['add'] ?? null,
                'addType' => $tab['addType'] ?? null,
                'items' => $result['items'],
                'folders' => $folders,
                'statuses' => $statuses,
                'commentCounts' => NewsRepository::commentCounts($ids),
                'viewerCounts' => NewsRepository::viewerCounts($ids),
                'checklistProgress' => class_exists('NewsChecklistRepository', false)
                    ? NewsChecklistRepository::progressBatch($ids)
                    : [],
                'feedChips' => $feedChips,
            ], 'news');
            $widgets[] = [
                'id' => $wid,
                'title' => '',
                'html' => $html,
                'tone' => 'neutral',
                'size' => 'md',
            ];
        }
    }
    return $widgets;
});

EventBus::on('core.notices.collect', static function ($notices) {
    if (!is_array($notices)) {
        $notices = [];
    }
    if (!Auth::check() || !Auth::can('core.news')) {
        return $notices;
    }
    foreach (NoticesRepository::newsNotices(Auth::userId()) as $n) {
        $notices[] = $n;
    }
    return $notices;
});

EventBus::on('comments.form.ticket_controls', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    if (empty($payload['is_ticket']) || empty($payload['can_manage'])) {
        return $payload;
    }
    $row = $payload['row'] ?? [];
    if (!is_array($row)) {
        $row = [];
    }
    $statuses = is_array($payload['statuses'] ?? null) ? $payload['statuses'] : [];
    $status = is_array($payload['status'] ?? null) ? $payload['status'] : null;
    $respIds = is_array($payload['resp_ids'] ?? null) ? $payload['resp_ids'] : [];
    $staff = is_array($payload['staff'] ?? null) ? $payload['staff'] : [];
    $contractLocked = !empty($payload['contract_locked']);
    $hasDeadline = !empty($payload['has_deadline']);
    $deadlineVal = $hasDeadline ? e(date('Y-m-d', (int)$row['DT_DEADLINE'])) : '';
    $curatorSelected = (int)($row['ID_CURATOR'] ?? 0);

    $statusOpts = '<option value="-1">' . te('core.ticket.no_change', ['status' => (string)($status['NAME'] ?? (string)($row['STATUS'] ?? ''))]) . '</option>';
    foreach ($statuses as $sid => $st) {
        $statusOpts .= '<option value="' . (int)$sid . '">' . e((string)$st['NAME']) . '</option>';
    }

    $curatorOpts = '<option value="0">—</option>';
    foreach ($staff as $u) {
        $sel = $curatorSelected === (int)$u['id'] ? ' selected' : '';
        $curatorOpts .= '<option value="' . (int)$u['id'] . '"' . $sel . '>'
            . e(UsersRepository::staffOptionLabel($u)) . '</option>';
    }

    $respChecks = '';
    $respChips = '';
    foreach ($staff as $u) {
        $uidStaff = (int)$u['id'];
        $isOn = in_array($uidStaff, $respIds, true);
        $checked = $isOn ? ' checked' : '';
        $disabled = $contractLocked ? ' disabled' : '';
        $badge = UsersRepository::badgeHtml($uidStaff, false);
        $label = e(UsersRepository::staffOptionLabel($u));
        $badgeAttr = htmlspecialchars($badge, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $respChecks .= '<label class="check ticket-resp-option">'
            . '<input type="checkbox" name="users_resp[]" value="' . $uidStaff . '"'
            . $checked . $disabled
            . ' data-ticket-resp-cb'
            . ' data-resp-badge="' . $badgeAttr . '">'
            . $badge
            . '<span>' . $label . '</span>'
            . '</label>';
        if ($isOn) {
            $respChips .= '<span class="ticket-resp-chip" data-resp-id="' . $uidStaff . '">'
                . $badge
                . '</span>';
        }
    }
    $respNone = te('core.ticket.resp_none');
    if ($respChips === '') {
        $respChips = '<span class="muted ticket-resp-empty">' . e($respNone) . '</span>';
    }

    $lockNote = $contractLocked
        ? '<p class="flash flash-warn ticket-lock-note">' . te('core.ticket.contract_locked') . '</p>'
        : '';
    $lblStatus = te('core.ticket.status');
    $lblDeadline = te('core.ticket.deadline');
    $lblCurator = te('core.ticket.curator');
    $lblResp = te('core.ticket.responsible');
    $lblChange = te('core.ticket.resp_change');
    $lblDone = te('core.ticket.resp_done');
    $lblDlg = te('core.ticket.resp_dialog');
    $respNoneAttr = e($respNone);
    $selectDisabled = $contractLocked ? ' disabled' : '';
    $respPresent = $contractLocked ? '0' : '1';
    $changeBtn = $contractLocked
        ? ''
        : '<button type="button" class="btn-secondary btn-sm" data-ticket-resp-open>'
            . $lblChange . '</button>';

    $execHtml = '';
    $uidEditor = (int)($payload['uid'] ?? 0);
    $respForGate = is_array($payload['resp_ids'] ?? null) ? $payload['resp_ids'] : $respIds;
    $showTaskTime = !empty($payload['show_task_time']);
    if (!$showTaskTime && class_exists('GcalConfig', false)) {
        $showTaskTime = GcalConfig::showTaskTimeFields($uidEditor, array_map('intval', $respForGate));
    }
    if ($showTaskTime && !$contractLocked) {
        $startline = (int)($row['DT_STARTLINE'] ?? 0);
        $timeSec = (int)($row['TIME_SEC'] ?? 0);
        $allowParallel = (int)($row['ALLOW_PARALLEL'] ?? ($timeSec > 0 ? 0 : 1));
        $execDayTs = $startline > 0 ? $startline : 0;
        $includeDate = true;
        $disabled = false;
        $showParallel = true;
        $dateFieldName = 'TASK_EXEC_DATE';
        $compactLabels = true;
        ob_start();
        require base_path('modules/news/views/_task_time_fields.php');
        $fields = (string)ob_get_clean();
        $execHtml = '<div class="ticket-controls-row ticket-exec-row">' . $fields . '</div>';
    }

    // Checkboxes stay in the comment form (dialog is a child of ticket-controls → form)
    // so users_resp[] always posts with the submit. Locked: present=0 → prepare_add skips.
    $payload['html'] = <<<HTML
<div class="ticket-controls" data-ticket-controls>
  {$lockNote}
  <div class="ticket-controls-row">
    <label class="ticket-field">
      <span class="ticket-field-label">{$lblStatus}</span>
      <select name="new_status" class="ticket-select">{$statusOpts}</select>
    </label>
    <label class="ticket-field">
      <span class="ticket-field-label">{$lblDeadline}</span>
      <input type="date" name="ticket_deadline" value="{$deadlineVal}">
    </label>
    <label class="ticket-field">
      <span class="ticket-field-label">{$lblCurator}</span>
      <select name="id_curator" class="ticket-select"{$selectDisabled}>{$curatorOpts}</select>
    </label>
  </div>
  {$execHtml}
  <div class="ticket-resp" data-ticket-resp>
    <input type="hidden" name="users_resp_present" value="{$respPresent}">
    <div class="ticket-resp-summary">
      <span class="ticket-field-label">{$lblResp}</span>
      <div class="ticket-resp-chips" data-ticket-resp-chips data-empty="{$respNoneAttr}">{$respChips}</div>
      {$changeBtn}
    </div>
    <dialog class="ticket-resp-dialog" data-ticket-resp-dialog>
      <div class="ticket-resp-dialog-bar">
        <strong>{$lblDlg}</strong>
        <button type="button" class="btn-secondary btn-sm" data-ticket-resp-close>{$lblDone}</button>
      </div>
      <div class="ticket-resp-checks" data-ticket-resp-list>{$respChecks}</div>
    </dialog>
  </div>
</div>
HTML;
    return $payload;
});

EventBus::on('comments.prepare_add', static function ($payload) {
    if (!is_array($payload) || !empty($payload['error'])) {
        return $payload;
    }
    $row = $payload['row'] ?? null;
    $post = $payload['post'] ?? null;
    $uid = (int)($payload['uid'] ?? 0);
    $id = (int)($payload['id'] ?? 0);
    if (!is_array($row) || !is_array($post) || $uid < 1 || $id < 1) {
        return $payload;
    }
    if ((int)$row['TYPE'] !== 2) {
        return $payload;
    }

    $text = (string)($payload['text'] ?? '');
    $statusUp = !empty($payload['status_up']);
    $updates = [];
    $changeParts = [];
    $userText = trim($text);

    if (NewsRepository::canManageTicket($row, $uid)) {
        $newStatus = isset($post['new_status']) ? (int)$post['new_status'] : -1;
        if ($newStatus >= 0 && $newStatus !== (int)$row['STATUS']) {
            $updates['STATUS'] = $newStatus;
            $statusUp = true;
            $label = NewsRepository::statuses()[$newStatus]['NAME'] ?? ('#' . $newStatus);
            $changeParts[] = 'Статус → ' . $label;
        }
        $dl = trim((string)($post['ticket_deadline'] ?? ''));
        if ($dl !== '') {
            $ts = NewsRepository::deadlineFromDate($dl, (int)$row['DT_DEADLINE']);
            if ($ts && $ts !== (int)$row['DT_DEADLINE']) {
                $updates['DT_DEADLINE'] = $ts;
                $statusUp = true;
                $changeParts[] = 'ДЛ → ' . date('d.m.Y', $ts);
            }
        }
        if (!empty($post['users_resp_present'])) {
            $respIdsPost = [];
            if (isset($post['users_resp']) && is_array($post['users_resp'])) {
                $respIdsPost = array_values(array_filter(array_map('intval', $post['users_resp'])));
            }
            $respStr = $respIdsPost ? '#' . implode('#,#', $respIdsPost) . '#' : '';
            if ($respStr !== (string)$row['USERS_RESP']) {
                $updates['USERS_RESP'] = $respStr;
                $statusUp = true;
                $olLabel = $respIdsPost ? UsersRepository::acronymsList($respIdsPost) : 'откл.';
                $changeParts[] = 'ОЛ → ' . $olLabel;
            }
        }
        $curator = isset($post['id_curator']) ? (int)$post['id_curator'] : -1;
        if ($curator >= 0 && $curator !== (int)$row['ID_CURATOR']) {
            $updates['ID_CURATOR'] = $curator;
            $statusUp = true;
            $curLabel = $curator > 0 ? UsersRepository::acronymsList([$curator]) : 'откл.';
            if ($curLabel === '') {
                $curLabel = 'откл.';
            }
            $changeParts[] = 'Куратор → ' . $curLabel;
        }

        $respGate = NewsRepository::parseUserList((string)(
            array_key_exists('USERS_RESP', $updates)
                ? (string)$updates['USERS_RESP']
                : (string)($row['USERS_RESP'] ?? '')
        ));
        $canTaskTime = class_exists('GcalConfig', false)
            && GcalConfig::showTaskTimeFields($uid, $respGate);
        if ($canTaskTime) {
            $timeChange = NewsRepository::taskTimeChangeFromPost($post, $row);
            if (!empty($timeChange['changed']) && is_array($timeChange['patch'] ?? null)) {
                foreach ($timeChange['patch'] as $k => $v) {
                    $updates[$k] = $v;
                }
                $statusUp = true;
                if ((string)($timeChange['summary'] ?? '') !== '') {
                    $changeParts[] = (string)$timeChange['summary'];
                }
            }
        }
    }

    if ($changeParts) {
        $summary = implode('; ', $changeParts);
        $text = $userText === '' ? $summary : ($summary . "\n" . $userText);
    }
    if ($updates) {
        NewsRepository::update($id, $updates, $uid);
        $payload['row'] = NewsRepository::find($id) ?: $row;
    }
    $payload['text'] = $text;
    $payload['status_up'] = $statusUp;
    return $payload;
});


NewsBotPlugin::register();

EventBus::on('core.entity_link', static function ($p) {
    if (!is_array($p) || !empty($p['path'])) {
        return $p;
    }
    $id = (int)($p['entity_id'] ?? 0);
    $mod = (string)($p['module'] ?? '');
    if ($id < 1 || ($mod !== 'core' && $mod !== 'news')) {
        return $p;
    }
    $entity = (string)($p['entity'] ?? '');
    if ($entity === 'ticket' || $entity === 'news') {
        $p['path'] = '/news/' . $id;
    }
    return $p;
});

EventBus::on('core.user_edit.sections', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    $user = is_array($payload['user'] ?? null) ? $payload['user'] : [];
    $id = (int)($payload['id'] ?? ($user['id'] ?? 0));
    $favCount = $id > 0 ? count(NewsFavoritesRepository::favoriteIds($id)) : 0;
    $newsAfterVal = '';
    $newsAfterTs = (int)($user['showNewsAfter'] ?? 0);
    if ($newsAfterTs > 0) {
        $newsAfterVal = date('Y-m-d\TH:i', $newsAfterTs);
    }
    $html = '<h2 class="form-section-title">' . e(t('news.user_edit.sec')) . '</h2>'
        . '<label>' . e(t('news.user_edit.news_after'))
        . '<input type="datetime-local" name="showNewsAfter" value="' . e($newsAfterVal) . '">'
        . '</label>'
        . '<label class="check"><input type="checkbox" name="clear_favorites" value="1"> '
        . e(t('news.user_edit.clear_favorites'))
        . ($favCount > 0 ? ' (' . $favCount . ')' : '')
        . '</label>';
    $payload['html'] = (string)($payload['html'] ?? '') . $html;
    return $payload;
});

EventBus::on('core.user_edit.save', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
    $post = is_array($payload['post'] ?? null) ? $payload['post'] : [];
    $newsAfterRaw = trim((string)($post['showNewsAfter'] ?? ''));
    if ($newsAfterRaw === '') {
        $data['showNewsAfter'] = 0;
    } else {
        $ts = strtotime($newsAfterRaw);
        $data['showNewsAfter'] = $ts !== false ? $ts : 0;
    }
    if (!empty($post['clear_favorites'])) {
        $data['favorites'] = '';
    }
    $payload['data'] = $data;
    return $payload;
});

EventBus::on('core.user_edit.profile', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    if (empty($payload['can_see_sensitive'])) {
        return $payload;
    }
    $user = is_array($payload['user'] ?? null) ? $payload['user'] : [];
    $id = (int)($payload['id'] ?? ($user['id'] ?? 0));
    $favCount = $id > 0 ? count(NewsFavoritesRepository::favoriteIds($id)) : 0;
    $afterTs = (int)($user['showNewsAfter'] ?? 0);
    $afterText = $afterTs > 0 ? I18n::formatDate($afterTs, 'datetime') : '—';
    $html = '<dt>' . e(t('news.user.favorites')) . '</dt><dd>' . $favCount . '</dd>'
        . '<dt>' . e(t('news.user.news_after')) . '</dt><dd>' . e($afterText) . '</dd>';
    $payload['html_flags'] = (string)($payload['html_flags'] ?? '') . $html;
    return $payload;
});

EventBus::on('core.bulk.check_item', static function (array $payload): array {
    if (!empty($payload['blocked'])) {
        return $payload;
    }
    if ((string)($payload['list_id'] ?? '') !== 'core_users' || (string)($payload['action'] ?? '') !== 'delete') {
        return $payload;
    }
    $id = (int)($payload['id'] ?? 0);
    if ($id < 1 || !Database::tableExists('base_news') || !Database::columnExists('base_news', 'ID_AUTHOR')) {
        return $payload;
    }
    $st = Database::pdo()->prepare('SELECT COUNT(*) FROM base_news WHERE ID_AUTHOR = ?');
    $st->execute([$id]);
    $n = (int)$st->fetchColumn();
    if ($n > 0) {
        $payload['blocked'] = true;
        $payload['reason'] = t('news.users.err.in_use', ['n' => $n]);
    }
    return $payload;
});

EventBus::on('activity.infer_target', static function ($p) {
    if (!is_array($p)) {
        return $p;
    }
    $mod = (string)($p['module'] ?? '');
    if ($mod !== 'core' && $mod !== 'news') {
        return $p;
    }
    $pattern = (string)($p['pattern'] ?? '');
    if (strpos($pattern, '/news-statuses') === 0) {
        return $p;
    }
    if (strpos($pattern, '/news') === 0) {
        $p['entity'] = 'ticket';
    }
    return $p;
});
