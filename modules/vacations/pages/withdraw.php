<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$id = (int)(Router::param('id') ?? 0);

$row = VacationsRepository::find($id);
if (!$row) {
    if ($wantsJson) {
        AgentHttp::error(t('vacations.err.not_found', ['id' => $id]), 404);
        return;
    }
    redirect('/vacations');
    return;
}
if (!VacationsRepository::canWithdraw($row) || !VacationsRepository::withdraw($id)) {
    if ($wantsJson) {
        AgentHttp::error(t('vacations.err.withdraw'), 403);
        return;
    }
    redirect('/vacations?denied=1');
    return;
}
if ($wantsJson) {
    AgentHttp::emit(['ok' => true, 'id' => $id, 'withdrawn' => true]);
    return;
}
redirect('/vacations?withdrawn=1');
