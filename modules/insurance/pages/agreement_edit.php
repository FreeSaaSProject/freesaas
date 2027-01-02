<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$id = (int)(Router::param('id') ?? 0);
$isNew = $id < 1;
$row = [];
if (!$isNew) {
    $found = InsuranceAgreementsRepository::find($id);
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
if (!$isNew && EntityDelete::tryHandle('insurance_agreements', $id, '/insurance/agreements', ['stay_path' => '/insurance/agreements/' . $id . '/edit'])) {
    return;
}
$message = '';
$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        $data = InsuranceAgreementsRepository::dataFromPost($_POST);
        if ($isNew) {
            $newId = InsuranceAgreementsRepository::create($data);
            if ($wantsJson) {
                AgentHttp::emit(['ok' => true, 'id' => $newId, 'saved' => true]);
                return;
            }
            redirect('/insurance/agreements/' . $newId . '/edit?saved=1');
            return;
        }
        InsuranceAgreementsRepository::update($id, $data);
        $row = InsuranceAgreementsRepository::find($id) ?: $row;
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
View::render('agreement_edit', [
    'title' => $isNew ? t('insurance.edit.agreement_new') : t('insurance.edit.agreement', ['name' => (string)($row['title'] ?? '')]),
    'isNew' => $isNew,
    'row' => $row,
    'message' => $message,
    'error' => $error,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('insurance.menu.agreements'), 'href' => '/insurance/agreements'],
        ['label' => $isNew ? t('insurance.edit.agreement_new') : (string)($row['title'] ?? ''), 'current' => true],
    ]),
], 'layout', 'insurance');
