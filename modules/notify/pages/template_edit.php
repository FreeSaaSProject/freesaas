<?php
declare(strict_types=1);

$id = (int)(Router::param('id') ?? 0);
$row = $id > 0 ? NotifyTemplatesRepository::find($id) : [
    'id' => 0, 'name' => '', 'descr' => '', 'enabled' => 1,
    'text_bot' => '', 'text_email' => '', 'text_sms' => '', 'subject' => '',
];
if ($row === null) {
    http_response_code(404);
    View::render('error', ['title' => t('core.common.not_found'), 'message' => t('notify.err.template_not_found')]);
    return;
}
$error = '';
$preview = null;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string)($_POST['action'] ?? 'save');
    try {
        if ($action === 'preview') {
            $preview = [
                'bot' => NotifyTemplate::render((string)($_POST['text_bot'] ?? ''), ['client_name' => 'Anna', 'services' => 'A: b, c', 'when' => '01.01 10:00'], ''),
                'sms' => NotifyTemplate::smsLength((string)($_POST['text_sms'] ?? $_POST['text_bot'] ?? '')),
            ];
            $row = array_merge($row, $_POST);
        } else {
            $saved = NotifyTemplatesRepository::save($id, $_POST);
            if (AgentHttp::wantsJson()) {
                AgentHttp::emit(['ok' => true, 'id' => $saved, 'item' => NotifyTemplatesRepository::find($saved)]);
            }
            redirect('/notify/templates');
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
        $row = array_merge($row, $_POST);
    }
}
if (AgentHttp::wantsJson()) {
    AgentHttp::emit(['ok' => true, 'item' => $row, 'preview' => $preview]);
}
View::render('template_edit', [
    'title' => $id > 0 ? t('notify.templates.edit') : t('notify.templates.new'),
    'row' => $row,
    'error' => $error,
    'preview' => $preview,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('notify.menu.templates'), 'href' => '/notify/templates'],
        ['label' => $id > 0 ? (string)$row['name'] : t('notify.templates.new'), 'current' => true],
    ]),
], 'layout', 'notify');
