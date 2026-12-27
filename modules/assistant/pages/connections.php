<?php
declare(strict_types=1);

// Other FreeSaaS installations of this person: connect, name, projects, refresh, disconnect. Rules live in AssistantConnections.
if (!AssistantConnections::enabled()) {
    AgentHttp::error(t('assistant.connections.off'), 404);
}
$error = '';
$address = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $id = (int)($_POST['id'] ?? 0);
    $done = 'saved';
    try {
        switch ((string)($_POST['action'] ?? '')) {
            case 'connect':
                $address = trim((string)($_POST['address'] ?? ''));
                $url = AssistantConnections::start($address);
                if (AgentHttp::wantsJson()) {
                    AgentHttp::emit(['ok' => true, 'open' => $url]);
                }
                redirect($url);
                break;
            case 'save':
                AssistantConnections::save($id, (string)($_POST['title'] ?? ''), array_map('intval', (array)($_POST['projects'] ?? [])));
                break;
            case 'refresh':
                AssistantConnections::refresh($id);
                $done = 'refreshed';
                break;
            case 'delete':
                AssistantConnections::delete($id);
                $done = 'deleted';
                break;
            default:
                throw new InvalidArgumentException('action');
        }
        if (!AgentHttp::wantsJson()) {
            redirect('/assistant/connections?done=' . $done);
        }
    } catch (InvalidArgumentException $e) {
        $error = $e->getMessage();
        if (AgentHttp::wantsJson()) {
            AgentHttp::error($error, 400);
        }
    }
}
$list = AssistantConnections::all();
if (AgentHttp::wantsJson()) {
    AgentHttp::emit(['ok' => true, 'connections' => $list]);
}
$done = (string)($_GET['done'] ?? '');
$failed = $_SESSION['assistant_connect_error'] ?? '';
unset($_SESSION['assistant_connect_error']);

View::render('connections', [
    'title' => t('assistant.connections.title'),
    'list' => $list,
    'projects' => AssistantChats::enabled() ? AssistantChats::store()->projects() : [],
    'error' => $error !== '' ? $error : (string)$failed,
    'message' => in_array($done, ['connected', 'saved', 'refreshed', 'deleted'], true) ? t('assistant.connections.done.' . $done) : '',
    'address' => $address,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => AssistantConfig::displayName(), 'href' => '/assistant'],
        ['label' => t('assistant.connections.title'), 'current' => true],
    ]),
], 'layout', 'assistant');
