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
// Staff sign their own rows; managers (CAN_SEE_SUM_OTHERS) sign any. Scoping is enforced in the repository.
$done = ((int)$row['user_id'] === Auth::userId() || Auth::can('vacations.edit'))
    && VacationsRepository::signByIds([$id]) > 0;
if ($wantsJson) {
    if (!$done) {
        AgentHttp::error(t('vacations.err.sign'), 403);
        return;
    }
    AgentHttp::emit(['ok' => true, 'id' => $id, 'signed' => true]);
    return;
}
redirect(VacationsRepository::returnUrl($returnRaw, $done ? ['signed' => 1] : ['denied' => 1]));
