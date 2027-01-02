<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$id = (int)(Router::param('id') ?? 0);
$isNew = $id < 1;
$row = [];
if (!$isNew) {
    $found = InsurancePoliciesRepository::find($id);
    if (!$found) {
        if ($wantsJson) {
            AgentHttp::error(t('insurance.err.not_found', ['id' => $id]), 404);
            return;
        }
        http_response_code(404);
        View::render('error', ['title' => t('core.common.not_found'), 'message' => t('insurance.err.not_found', ['id' => $id])]);
        return;
    }
    $row = $found;
}
if (!$isNew && EntityDelete::tryHandle('insurance', $id, '/insurance', ['stay_path' => '/insurance/' . $id . '/edit'])) {
    return;
}
$message = '';
$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        $data = InsurancePoliciesRepository::dataFromPost($_POST);
        if ($isNew) {
            $newId = InsurancePoliciesRepository::create($data);
            if ($wantsJson) {
                AgentHttp::emit(['ok' => true, 'id' => $newId, 'saved' => true]);
                return;
            }
            redirect('/insurance/' . $newId . '/edit?saved=1');
            return;
        }
        InsurancePoliciesRepository::update($id, $data);
        $row = InsurancePoliciesRepository::find($id) ?: $row;
        if ($wantsJson) {
            AgentHttp::emit(['ok' => true, 'id' => $id, 'saved' => true]);
            return;
        }
        $message = t('core.common.saved');
    } catch (Throwable $e) {
        if ($wantsJson) {
            AgentHttp::error($e->getMessage(), 400);
            return;
        }
        $error = $e->getMessage();
        $row = array_merge($row, $_POST);
    }
}
if ($wantsJson) {
    AgentHttp::emit(['ok' => true, 'item' => $row, 'is_new' => $isNew]);
    return;
}
if (isset($_GET['saved']) && $message === '') {
    $message = t('core.common.saved');
}
View::render('policy_edit', [
    'title' => $isNew ? t('insurance.edit.policy_new') : t('insurance.edit.policy', ['id' => $id]),
    'isNew' => $isNew,
    'row' => $row,
    'kinds' => InsuranceKindsRepository::names(),
    'message' => $message,
    'error' => $error,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('insurance.menu.policies'), 'href' => '/insurance'],
        ['label' => $isNew ? t('insurance.edit.policy_new') : t('insurance.edit.policy', ['id' => $id]), 'current' => true],
    ]),
], 'layout', 'insurance');
