<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$message = '';
$error = '';
$revealSecret = ['id' => 0, 'secret' => ''];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        $action = (string)($_POST['action'] ?? '');
        $id = (int)($_POST['id'] ?? 0);
        $out = ['ok' => true, 'action' => $action];
        if ($action === 'create') {
            $res = IntakeSourcesRepository::create($_POST);
            $out['id'] = $res['id'];
            $out['secret'] = $res['secret'];
            $revealSecret = $res;
            $message = t('intake.flash.created');
        } elseif ($action === 'update') {
            IntakeSourcesRepository::update($id, $_POST);
            $out['id'] = $id;
            $message = t('intake.flash.saved');
        } elseif ($action === 'rotate') {
            $secret = IntakeSourcesRepository::rotateSecret($id);
            $out['id'] = $id;
            $out['secret'] = $secret;
            $revealSecret = ['id' => $id, 'secret' => $secret];
            $message = t('intake.flash.rotated');
        } elseif ($action === 'delete') {
            IntakeSourcesRepository::delete($id);
            $out['id'] = $id;
            $message = t('intake.flash.deleted');
        } else {
            throw new InvalidArgumentException(t('intake.err.unknown_action'));
        }
        if ($wantsJson) {
            if (isset($out['id']) && $action !== 'delete') {
                $src = IntakeSourcesRepository::find((int)$out['id']);
                $out['hook_url'] = $src !== null ? IntakeSourcesRepository::hookUrl((string)$src['code']) : '';
            }
            AgentHttp::emit($out);
            return;
        }
        if ($action !== 'create' && $action !== 'rotate') {
            flash_set('ok', $message);
            redirect('/intake/sources');
        }
    } catch (Throwable $e) {
        AgentHttp::rethrowIfCapture($e);
        $error = $e->getMessage();
        if ($wantsJson) {
            AgentHttp::error($error, 400);
            return;
        }
    }
}

$flash = flash_take();
if ($flash !== null && $message === '' && $error === '') {
    $message = (string)$flash['message'];
}

$sources = [];
foreach (IntakeSourcesRepository::list() as $s) {
    $sources[] = [
        'id' => (int)$s['id'],
        'code' => (string)$s['code'],
        'name' => (string)$s['name'],
        'enabled' => (int)$s['enabled'] === 1,
        'created_at' => (int)$s['created_at'],
        'requests_total' => (int)$s['requests_total'],
        'last_request_at' => (int)$s['last_request_at'],
        'hook_url' => IntakeSourcesRepository::hookUrl((string)$s['code']),
        'secret_set' => (string)$s['secret'] !== '',
        'secret' => (string)$s['secret'],
    ];
}

if ($wantsJson) {
    // Secrets are never listed over JSON (only returned once on create / rotate).
    AgentHttp::emit(['ok' => true, 'items' => array_map(static function (array $s): array {
        unset($s['secret']);

        return $s;
    }, $sources)]);
    return;
}

View::render('sources', [
    'title' => t('intake.menu.sources'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('intake.menu.journal'), 'href' => '/intake'],
        ['label' => t('intake.menu.sources'), 'current' => true],
    ]),
    'sources' => $sources,
    'revealSecret' => $revealSecret,
    'message' => $message,
    'error' => $error,
    'schemaReady' => IntakeSourcesRepository::ready(),
], 'layout', 'intake');
