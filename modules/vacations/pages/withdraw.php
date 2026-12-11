<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$id = (int)(Router::param('id') ?? 0);

$returnRaw = (string)($_POST['return'] ?? '');
$row = VacationsRepository::find($id);
if (!$row) {
    if ($wantsJson) {
        AgentHttp::error(t('vacations.err.not_found', ['id' => $id]), 404);
        return;
    }
    redirect(VacationsRepository::returnUrl($returnRaw));
    return;
}
if (!VacationsRepository::canWithdraw($row) || !VacationsRepository::withdraw($id)) {
    if ($wantsJson) {
        AgentHttp::error(t('vacations.err.withdraw'), 403);
        return;
    }
    redirect(VacationsRepository::returnUrl($returnRaw, ['denied' => 1]));
    return;
}
if ($wantsJson) {
    AgentHttp::emit(['ok' => true, 'id' => $id, 'withdrawn' => true]);
    return;
}
redirect(VacationsRepository::returnUrl($returnRaw, ['withdrawn' => 1]));
