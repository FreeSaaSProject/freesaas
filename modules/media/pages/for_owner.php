<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$ownerTable = MediaOwners::normalizeTable((string)($_GET['owner_table'] ?? $_POST['owner_table'] ?? ''));
$ownerId = (int)($_GET['owner_id'] ?? $_POST['owner_id'] ?? 0);
$kind = MediaOwners::normalizeKind((string)($_GET['kind'] ?? $_POST['kind'] ?? ''));

if (!MediaOwners::isRegistered($ownerTable)) {
    AgentHttp::error(t('media.err.bad_owner'), 400);
    return;
}
if (MediaOwners::isLibrary($ownerTable)) {
    $ownerId = 0;
} elseif ($ownerId < 1) {
    AgentHttp::error(t('media.err.bad_owner'), 400);
    return;
}
if (!MediaAcl::canAccessOwner($ownerTable, $ownerId)) {
    AgentHttp::error(t('media.err.forbidden'), 403);
    return;
}

$opts = [
    'owner_table' => $ownerTable,
    'owner_id' => $ownerId,
    'limit' => 200,
    'offset' => 0,
    'owner_only' => true, // access is checked above
];
if ($kind !== '') {
    $opts['kind'] = $kind;
}
$res = MediaAttachmentsRepository::list($opts);
$items = [];
foreach ($res['items'] as $row) {
    $items[] = MediaPublic::enrich($row);
}

AgentHttp::emit([
    'ok' => true,
    'owner_table' => $ownerTable,
    'owner_id' => $ownerId,
    'items' => $items,
    'total' => $res['total'],
]);
unset($wantsJson);
