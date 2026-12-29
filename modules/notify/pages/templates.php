<?php
declare(strict_types=1);

$message = '';
$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $id = (int)($_POST['id'] ?? 0);
    try {
        if ($action === 'delete') {
            if (!NotifyTemplatesRepository::delete($id)) {
                throw new InvalidArgumentException(t('notify.err.template_not_found'));
            }
            $message = t('notify.templates.deleted');
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}
$items = NotifyTemplatesRepository::listAll();
if (AgentHttp::wantsJson()) {
    if ($error !== '') {
        AgentHttp::error($error, 400);
    }
    AgentHttp::emit(['ok' => true, 'items' => $items, 'total' => count($items), 'message' => $message]);
}
View::render('templates', [
    'title' => t('notify.templates.title'),
    'items' => $items,
    'message' => $message,
    'error' => $error,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('notify.menu.templates'), 'current' => true],
    ]),
], 'layout', 'notify');
