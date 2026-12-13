<?php
declare(strict_types=1);

$id = (int)(Router::param('id') ?? 0);
$row = BotSendsRepository::find($id);
if ($row === null) {
    if (AgentHttp::wantsJson()) {
        AgentHttp::error(t('bots.sends.not_found'), 404);
    }
    http_response_code(404);
    View::render('error', [
        'title' => t('core.common.not_found'),
        'message' => t('bots.sends.not_found'),
    ]);
    return;
}

$source = (int)($row['BOT_SOURCE'] ?? 1);
$entityId = (int)($row['ID_USER'] ?? 0);
$recipient = BotSendsRepository::recipientMeta($source, $entityId);
$rawText = (string)($row['TEXT'] ?? '');
[$body, $markup] = BotSendsRepository::extractButtons($rawText);
[, $images] = BotSendsRepository::extractImages($rawText);
$st = (int)($row['STATUS'] ?? 0);
$error = trim((string)($row['ERROR'] ?? ''));
$descr = trim((string)($row['STATUS_DESCR'] ?? ''));
if ($error === '') {
    $error = $descr;
}

if (AgentHttp::wantsJson()) {
    AgentHttp::emit([
        'ok' => true,
        'item' => $row,
        'recipient' => [
            'kind' => $recipient['kind'],
            'id' => $recipient['id'],
            'label' => $recipient['label'],
            'href' => $recipient['href'],
        ],
        'text' => $body,
        'has_buttons' => $markup !== null,
        'images' => count($images),
    ]);
}

View::render('sends_view', [
    'title' => t('bots.sends.view_title', ['id' => (string)$id]),
    'row' => $row,
    'recipient' => $recipient,
    'statusLabel' => t('bots.sends.status.' . $st),
    'error' => $error,
    'body' => $body,
    'markup' => $markup,
    'images' => $images,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('bots.menu.settings'), 'href' => '/bots/settings'],
        ['label' => t('bots.menu.sends'), 'href' => '/bots/sends'],
        ['label' => '#' . $id, 'current' => true],
    ]),
], 'layout', 'bots');
