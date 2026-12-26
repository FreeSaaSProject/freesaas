<?php
declare(strict_types=1);

$error = '';
$text = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $text = trim((string)($_POST['text'] ?? ''));
    try {
        if (($_POST['action'] ?? '') === 'delete') {
            FactCheck::delete((int)($_POST['id'] ?? 0));
            $id = 0;
        } else {
            $id = FactCheck::check(['text' => $text])['id'];
        }
        if (!AgentHttp::wantsJson()) {
            redirect('/factcheck' . ($id > 0 ? '?id=' . $id : ''));
        }
        AgentHttp::emit(['ok' => true] + ($id > 0 ? ['check' => FactCheck::mine($id)[0] ?? null] : []));

        return;
    } catch (InvalidArgumentException | RuntimeException $e) {
        if (AgentHttp::wantsJson()) {
            AgentHttp::error($e->getMessage(), $e instanceof InvalidArgumentException ? 422 : 502);
        }
        $error = $e->getMessage();
    }
}
$id = (int)($_GET['id'] ?? 0);
$rows = FactCheck::mine($id, $id > 0 ? 1 : 50);
if (AgentHttp::wantsJson()) {
    AgentHttp::emit(['ok' => true, 'checks' => $rows]);

    return;
}
View::render('index', ['title' => t('factcheck.title'), 'rows' => $rows, 'one' => $id > 0, 'text' => $text, 'error' => $error], 'layout', 'factcheck');
