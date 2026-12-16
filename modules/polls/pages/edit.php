<?php
declare(strict_types=1);

$id = (int)(Router::param('id') ?? 0);
$isNew = $id < 1;

$presetPid = (int)($_GET['pid'] ?? ($_POST['pid'] ?? 0));
$presetEl = (int)($_GET['el_type'] ?? ($_POST['el_type'] ?? PollsRepository::EL_POLL));

$row = [];
if (!$isNew) {
    $found = PollsRepository::find($id);
    if (!$found) {
        http_response_code(404);
        if (AgentHttp::wantsJson()) {
            AgentHttp::error(t('polls.err.not_found', ['id' => $id]), 404);
            return;
        }
        View::render('error', [
            'title' => t('core.common.not_found'),
            'message' => t('polls.err.not_found', ['id' => $id]),
        ]);
        return;
    }
    $row = $found;
} else {
    $row = [
        'pid' => $presetPid,
        'el_type' => $presetEl,
        'enabled' => 1,
        'num' => 0,
        'name' => '',
    ];
    if ($presetPid > 0) {
        $parent = PollsRepository::find($presetPid);
        if ($parent) {
            if ((int)$parent['el_type'] === PollsRepository::EL_POLL) {
                $row['el_type'] = PollsRepository::EL_QUESTION;
            } elseif ((int)$parent['el_type'] === PollsRepository::EL_QUESTION) {
                $row['el_type'] = PollsRepository::EL_ANSWER;
            }
        }
    }
}

$message = '';
$error = '';
$children = !$isNew ? PollsRepository::children($id) : [];


if (!$isNew && EntityDelete::tryHandle('polls', $id, '/polls', [
    'stay_path' => '/polls/' . $id . '/edit',
])) {
    return;
}

$wantsJson = AgentHttp::wantsJson();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        $scopeAction = (string)($_POST['scope_action'] ?? '');
        if (!$isNew && $scopeAction !== '' && (int)($row['el_type'] ?? 0) === PollsRepository::EL_POLL) {
            if (!Auth::can('polls.edit')) {
                throw new RuntimeException(t('core.common.forbidden'));
            }
            if ($scopeAction === 'attach') {
                PollScopesRepository::attach(
                    $id,
                    (string)($_POST['scope_type'] ?? ''),
                    (int)($_POST['scope_id'] ?? 0),
                    (int)Auth::userId()
                );
                $message = t('polls.scopes.flash.attached');
            } elseif ($scopeAction === 'detach') {
                PollScopesRepository::detach($id, (int)($_POST['scope_link_id'] ?? 0));
                $message = t('polls.scopes.flash.detached');
            } else {
                throw new InvalidArgumentException(t('polls.scopes.err.invalid'));
            }
            if ($wantsJson) {
                AgentHttp::emit([
                    'ok' => true,
                    'scopes' => PollScopesRepository::forPollLabeled($id),
                    'message' => $message,
                ]);
                return;
            }
            flash_set('ok', $message);
            redirect('/polls/' . $id . '/edit');
            return;
        }

        // JSON = PATCH (agents send only changed keys); HTML form posts every field (unchecked boxes absent).
        $input = $_POST;
        if ($wantsJson) {
            $input = $isNew ? array_merge(['enabled' => 1], $_POST) : array_merge($row, $_POST);
        }
        $data = PollsRepository::dataFromPost($input, $isNew ? null : $row);
        if ($isNew) {
            $newId = PollsRepository::create($data);
            if ($wantsJson) {
                AgentHttp::emit(['ok' => true, 'id' => $newId, 'item' => PollsRepository::find($newId)]);
                return;
            }
            redirect('/polls/' . $newId . '/edit?saved=1');
            return;
        }
        PollsRepository::update($id, $data);
        $message = t('core.common.saved');
        $row = PollsRepository::find($id) ?: $row;
        $children = PollsRepository::children($id);
    } catch (Throwable $e) {
        $error = $e->getMessage();
        if ($wantsJson) {
            AgentHttp::error($error, 400);
            return;
        }
        $row = array_merge($row, [
            'name' => (string)($_POST['name'] ?? $row['name'] ?? ''),
            'descr_admin' => (string)($_POST['descr_admin'] ?? ''),
            'descr_site' => (string)($_POST['descr_site'] ?? ''),
        ]);
    }
}

if (isset($_GET['saved']) && $message === '') {
    $message = t('core.common.saved');
}

$elType = (int)($row['el_type'] ?? 0);
$parentCrumb = null;
if ((int)($row['pid'] ?? 0) > 0) {
    $p = PollsRepository::find((int)$row['pid']);
    if ($p) {
        $parentCrumb = $p;
    }
}

$crumbs = [
    ['label' => t('polls.menu.list'), 'href' => '/polls'],
];
if ($parentCrumb) {
    $crumbs[] = [
        'label' => (string)$parentCrumb['name'],
        'href' => '/polls/' . (int)$parentCrumb['id'] . '/edit',
    ];
}
$crumbs[] = [
    'label' => $isNew ? t('polls.edit.heading_new') : (string)($row['name'] ?? ('#' . $id)),
    'current' => true,
];

$canEdit = Auth::can('polls.edit');
$canCreateInvite = !$isNew
    && $elType === PollsRepository::EL_POLL
    && !empty($row['enabled'])
    && ModuleManager::isEnabled('poll_invites')
    && Auth::can('poll_invites.edit');

$scopes = [];
$companyScopeOptions = [];
$projectScopeOptions = [];
$scopesReady = false;
if (!$isNew && (int)($row['el_type'] ?? 0) === PollsRepository::EL_POLL) {
    $scopesReady = PollScopesRepository::tableReady();
    if ($scopesReady) {
        $scopes = PollScopesRepository::forPollLabeled($id);
        $companyScopeOptions = PollScopesRepository::companyOptions();
        $projectScopeOptions = PollScopesRepository::projectOptions();
    }
}

if ($wantsJson) {
    if ((int)($row['el_type'] ?? 0) === PollsRepository::EL_QUESTION) {
        $row['free_text'] = (int)($row['req_text_len'] ?? 0) > 0 ? 1 : 0;
    }
    $payload = [
        'ok' => true,
        'item' => $row,
        'children' => $children,
    ];
    if ((int)($row['el_type'] ?? 0) === PollsRepository::EL_POLL) {
        $payload['scopes'] = $scopes;
        $payload['scopes_ready'] = $scopesReady;
    }
    AgentHttp::emit($payload);
    return;
}

$extraHtml = '';
if (!$isNew && $id > 0) {
    $ep = EventBus::emit('polls.edit.sections', [
        'poll' => $row,
        'id' => $id,
        'html' => '',
    ]);
    $extraHtml = is_array($ep) ? (string)($ep['html'] ?? '') : '';
}

View::render('edit', [
    'title' => $isNew
        ? t('polls.edit.title_new')
        : t('polls.edit.title', ['name' => (string)($row['name'] ?? ('#' . $id))]),
    'isNew' => $isNew,
    'row' => $row,
    'children' => $children,
    'elType' => $elType,
    'canEdit' => $canEdit,
    'canCreateInvite' => $canCreateInvite,
    'hasProcedures' => ModuleManager::isEnabled('procedures'),
    'extraHtml' => $extraHtml,
    'scopes' => $scopes,
    'scopesReady' => $scopesReady,
    'companyScopeOptions' => $companyScopeOptions,
    'projectScopeOptions' => $projectScopeOptions,
    'message' => $message,
    'error' => $error,
    'breadcrumbs' => Breadcrumbs::withHome($crumbs),
], 'layout', 'polls');
