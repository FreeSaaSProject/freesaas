<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$canManage = Auth::can('bi.manage');
$canDirector = Auth::capability('SUPERADMIN_ACCESS');

// Superadmin: import JSON family / delete custom (or reset shipped override) from the list.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $canManage) {
    $action = trim((string)($_POST['action'] ?? ''));
    if (!$canDirector) {
        if ($wantsJson) {
            AgentHttp::error(t('bi.family.err.superadmin'), 403);
            return;
        }
        http_response_code(403);
        echo e(t('bi.family.err.superadmin'));
        return;
    }

    if ($action === 'import') {
        $recipeText = '';
        if (!empty($_FILES['recipe_file']['tmp_name']) && is_uploaded_file((string)$_FILES['recipe_file']['tmp_name'])) {
            $raw = file_get_contents((string)$_FILES['recipe_file']['tmp_name']);
            $recipeText = is_string($raw) ? $raw : '';
        } elseif (isset($_POST['recipe_json'])) {
            $recipeText = is_array($_POST['recipe_json'])
                ? (json_encode($_POST['recipe_json'], JSON_UNESCAPED_UNICODE) ?: '')
                : (string)$_POST['recipe_json'];
        }
        $decoded = json_decode($recipeText, true);
        if (!is_array($decoded)) {
            if ($wantsJson) {
                AgentHttp::error(t('bi.family.err.import_json'), 400);
                return;
            }
            redirect('/bi?flash=import_bad_json');
        }
        $familyId = BiFamilyDefsRepository::safeId((string)($_POST['family_id'] ?? ($decoded['id'] ?? '')));
        if ($familyId === '') {
            $familyId = BiFamilyDefsRepository::safeId((string)($decoded['id'] ?? ''));
        }
        if ($familyId === '') {
            if ($wantsJson) {
                AgentHttp::error(t('bi.family.err.import_id'), 400);
                return;
            }
            redirect('/bi?flash=import_bad_id');
        }
        $name = trim((string)($_POST['name'] ?? ''));
        if ($name === '') {
            $name = trim((string)($decoded['title'] ?? $familyId));
            if (strpos($name, '.') !== false && strpos($name, ' ') === false) {
                $name = ReportRegistry::displayTitle($name);
            }
        }
        $decoded['id'] = $familyId;
        if ($name !== '') {
            $decoded['title'] = $name;
        }
        $recipeText = json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) ?: $recipeText;
        $validateResult = FamilyValidator::validateRecipe($recipeText, $familyId, true);
        if (empty($validateResult['ok']) || !is_array($validateResult['recipe'] ?? null)) {
            if ($wantsJson) {
                AgentHttp::error(t('bi.family.err.validate'), 400, ['result' => $validateResult]);
                return;
            }
            redirect('/bi?flash=import_validate');
        }
        $toSave = $validateResult['recipe'];
        $toSave['id'] = $familyId;
        $toSave['title'] = $name !== '' ? $name : $familyId;
        $existing = BiFamilyDefsRepository::findByFamilyId($familyId);
        $defId = $existing !== null ? (int)$existing['ID'] : 0;
        try {
            $savedId = BiFamilyDefsRepository::save([
                'FAMILY_ID' => $familyId,
                'NAME' => $name !== '' ? $name : $familyId,
                'RECIPE_JSON' => $toSave,
                'ENABLED' => 1,
                'BUILTIN_FORK' => '',
                'LAST_VALIDATE_OK' => 1,
                'LAST_VALIDATE_MSG' => 'import',
            ], $defId);
            if ($wantsJson) {
                AgentHttp::emit([
                    'ok' => true,
                    'action' => 'import',
                    'id' => $savedId,
                    'family_id' => $familyId,
                    'result' => $validateResult,
                ]);
                return;
            }
            redirect('/bi?flash=imported&family=' . rawurlencode($familyId));
        } catch (Throwable $e) {
            if ($wantsJson) {
                AgentHttp::error(t('bi.family.err.save'), 500, ['detail' => $e->getMessage()]);
                return;
            }
            redirect('/bi?flash=import_save');
        }
    }

    if ($action === 'delete') {
        $defId = (int)($_POST['def_id'] ?? 0);
        $familyId = BiFamilyDefsRepository::safeId((string)($_POST['family_id'] ?? ''));
        if ($defId < 1 && $familyId !== '') {
            $def = BiFamilyDefsRepository::findByFamilyId($familyId);
            $defId = $def !== null ? (int)$def['ID'] : 0;
        }
        if ($defId < 1) {
            if ($wantsJson) {
                AgentHttp::error(t('bi.family.err.delete_none'), 400);
                return;
            }
            redirect('/bi?flash=delete_none');
        }
        $row = BiFamilyDefsRepository::find($defId);
        $wasShipped = $row !== null && BiShippedRecipes::isShipped((string)$row['FAMILY_ID']);
        BiFamilyDefsRepository::delete($defId);
        if ($wantsJson) {
            AgentHttp::emit([
                'ok' => true,
                'action' => 'delete',
                'id' => $defId,
                'reset_shipped' => $wasShipped,
            ]);
            return;
        }
        redirect('/bi?flash=' . ($wasShipped ? 'family_reset' : 'family_deleted'));
    }

    if ($wantsJson) {
        AgentHttp::error('unknown_action', 400);
        return;
    }
    redirect('/bi');
}

$showDisabled = $canManage && isset($_GET['disabled']) && (string)$_GET['disabled'] !== '0';
$disabledFamilies = [];
if ($canManage) {
    $disabledFamilies = ReportRegistry::catalogDisabled();
    $catalog = $showDisabled ? $disabledFamilies : ReportRegistry::catalog();
    $mode = $showDisabled ? 'disabled' : 'manage';
} else {
    $catalog = [];
    $seen = [];
    foreach (BiSharesRepository::listUsableForCurrentStaff() as $share) {
        $familyId = (string)($share['FAMILY'] ?? '');
        if ($familyId === '' || isset($seen[$familyId])) {
            continue;
        }
        $family = ReportRegistry::get($familyId);
        if ($family === null) {
            continue;
        }
        $seen[$familyId] = true;
        $noteKey = $family->readyNoteKey();
        $catalog[] = [
            'id' => $familyId,
            'title' => ReportRegistry::displayTitle((string)$family->titleKey()),
            'ready' => $family->isReady(),
            'ready_note' => $noteKey !== '' ? t($noteKey) : '',
            'custom' => false,
            'shipped' => ReportRegistry::isShippedId($familyId),
            'def_id' => 0,
            'shared' => true,
            'share_token' => (string)($share['TOKEN'] ?? ''),
            'share_label' => (string)($share['LABEL'] ?? ''),
            'share_expires' => (int)($share['DT_EXPIRE'] ?? 0),
        ];
    }
    $mode = 'shared';
}

if ($wantsJson) {
    foreach ($catalog as $i => $f) {
        if (!is_array($f)) {
            continue;
        }
        $fid = (string)($f['id'] ?? '');
        if ($fid === '') {
            continue;
        }
        $shareToken = trim((string)($f['share_token'] ?? ''));
        $open = '/bi/run?family=' . rawurlencode($fid);
        if ($shareToken !== '') {
            $open .= '&share=' . rawurlencode($shareToken);
        }
        $catalog[$i]['open_url'] = $open;
    }
    $payload = [
        'ok' => true,
        'mode' => $mode,
        'families' => $catalog,
        'can_director' => $canDirector,
        'link_note' => 'Use each family open_url for staff links. /bi/shares is the director share-admin page, not a report.',
    ];
    if ($canManage) {
        $payload['hint'] = [
            'legend' => 'GET /bi/legend?format=json',
            'get' => 'GET /bi/families/{id}?format=json',
            'run' => 'POST /bi/work?format=json action=run&family=&year=&month=',
            'validate' => 'POST /bi/families/new?format=json action=validate',
            'save' => 'POST /bi/families/new?format=json action=save',
            'import' => $canDirector
                ? 'POST /bi?format=json action=import (multipart recipe_file or recipe_json) — SUPERADMIN_ACCESS'
                : null,
            'delete' => $canDirector
                ? 'POST /bi?format=json action=delete&def_id= — SUPERADMIN_ACCESS; shipped override → reset to file'
                : null,
            'docs' => 'modules/bi/docs/agent.md',
        ];
    } else {
        $payload['hint'] = [
            'run' => 'POST /bi/work?format=json action=run&family=&share=&year=&month=',
            'docs' => 'modules/bi/docs/agent.md',
        ];
    }
    AgentHttp::emit($payload);
    return;
}

$flash = '';
$flashKind = 'ok';
if (isset($_GET['flash'])) {
    $code = (string)$_GET['flash'];
    if ($code === 'family_deleted') {
        $flash = t('bi.family.deleted');
    } elseif ($code === 'family_disabled') {
        $flash = t('bi.family.disabled');
    } elseif ($code === 'family_reset') {
        $flash = t('bi.family.reset_done');
    } elseif ($code === 'imported') {
        $fid = BiFamilyDefsRepository::safeId((string)($_GET['family'] ?? ''));
        $flash = t('bi.family.imported') . ($fid !== '' ? ' (' . $fid . ')' : '');
    } elseif ($code === 'import_bad_json') {
        $flash = t('bi.family.err.import_json');
        $flashKind = 'err';
    } elseif ($code === 'import_bad_id') {
        $flash = t('bi.family.err.import_id');
        $flashKind = 'err';
    } elseif ($code === 'import_validate') {
        $flash = t('bi.family.err.validate');
        $flashKind = 'err';
    } elseif ($code === 'import_save' || $code === 'delete_none') {
        $flash = $code === 'delete_none' ? t('bi.family.err.delete_none') : t('bi.family.err.save');
        $flashKind = 'err';
    }
}

View::render('index', [
    'title' => $showDisabled ? t('bi.index.disabled_title') : t('bi.menu.list'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('bi.menu.group'), 'href' => '/bi'],
        ['label' => $showDisabled ? t('bi.index.disabled_title') : t('bi.menu.list'), 'current' => true],
    ]),
    'families' => $catalog,
    'canManage' => $canManage,
    'canDirector' => $canDirector,
    'showDisabled' => $showDisabled,
    'disabledCount' => count($disabledFamilies),
    'importOpen' => in_array((string)($_GET['flash'] ?? ''), [
        'import_bad_json', 'import_bad_id', 'import_validate', 'import_save',
    ], true),
    'flash' => $flash,
    'flashKind' => $flashKind,
], 'layout', 'bi');
