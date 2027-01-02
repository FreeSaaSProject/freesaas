<?php
declare(strict_types=1);

$id = max(0, (int)($_GET['id'] ?? $_POST['id'] ?? 0));
$wantsJson = AgentHttp::wantsJson();
$errText = static function (string $code): string {
    $key = 'onec.err.' . $code;
    $t = t($key);

    return $t !== $key ? $t : t('onec.err.generic', ['code' => $code]);
};

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string)($_POST['action'] ?? 'save');
    if ($action === 'save') {
        $in = $_POST;
        $isForm = isset($_POST['form']); // an HTML form omits unchecked boxes; an agent sends only what it changes
        if ($isForm || array_key_exists('entities', $_POST)) {
            $in['entities'] = is_array($_POST['entities'] ?? null) ? $_POST['entities'] : [];
        }
        if ($isForm) {
            $in['allow_private'] = !empty($_POST['allow_private']);
            $in['enabled'] = !empty($_POST['enabled']);
            $in['pull_enabled'] = !empty($_POST['pull_enabled']);
            $in['push_enabled'] = !empty($_POST['push_enabled']);
        }
        $res = OnecConnectionsRepository::save($id, $in);
        if ($wantsJson) {
            $res['ok'] ? AgentHttp::emit(['ok' => true, 'id' => $res['id']]) : AgentHttp::error($res['error'], 400);

            return;
        }
        if (!$res['ok']) {
            flash_set('error', $errText($res['error']));
            redirect('/onec/connection' . ($id > 0 ? '?id=' . $id : ''));
        }
        flash_set('ok', t('onec.saved'));
        redirect('/onec/connection?id=' . $res['id']);
    }
    if ($action === 'test' && $id > 0) {
        $res = OnecSync::test($id);
        if ($wantsJson) {
            AgentHttp::emit(['ok' => $res['ok'], 'test' => $res], $res['ok'] ? 200 : 502);

            return;
        }
        if ($res['error'] !== '') {
            flash_set('error', t('onec.test.failed', ['code' => $res['error']]));
        } elseif ($res['missing'] !== []) {
            flash_set('error', t('onec.test.missing', ['n' => (string)count($res['missing']), 'entities' => implode(', ', array_keys($res['missing']))]));
        } else {
            flash_set('ok', t('onec.test.ok', ['sets' => (string)$res['sets'], 'detected' => implode(', ', $res['detected']) ?: '—']));
        }
        redirect('/onec/connection?id=' . $id);
    }
    if ($action === 'flush_outbox' && $id > 0) {
        $res = OnecOutboxPusher::flush($id, 50);
        if ($wantsJson) {
            AgentHttp::emit(['ok' => $res['ok'], 'flush' => $res], $res['ok'] ? 200 : 502);

            return;
        }
        if (!$res['ok']) {
            flash_set('error', t('onec.outbox.failed', ['code' => $res['message'] !== '' ? $res['message'] : 'error']));
        } else {
            flash_set('ok', t('onec.outbox.flushed', ['n' => (string)$res['processed']]));
        }
        redirect('/onec/connection?id=' . $id);
    }
    if ($action === 'reset_state' && $id > 0) {
        OnecStateRepository::reset($id);
        if ($wantsJson) {
            AgentHttp::emit(['ok' => true]);

            return;
        }
        flash_set('ok', t('onec.state_reset'));
        redirect('/onec/connection?id=' . $id);
    }
    if ($wantsJson) {
        AgentHttp::error('unknown_action', 400);

        return;
    }
    redirect('/onec/connection' . ($id > 0 ? '?id=' . $id : ''));
}

$conn = $id > 0 ? OnecConnectionsRepository::find($id) : null;
if ($id > 0 && $conn === null) {
    if ($wantsJson) {
        AgentHttp::error('not_found', 404);

        return;
    }
    redirect('/onec');
}
$conn = $conn ?? [
    'id' => 0, 'code' => '', 'name' => '', 'config_id' => '', 'transport' => 'odata', 'base_url' => '', 'username' => '',
    'has_password' => false, 'allow_private' => 0, 'page_size' => 200, 'entities' => null,
    'ledger_account_id' => 0, 'ledger_account_out_id' => 0, 'ledger_type_in' => 0, 'ledger_type_out' => 0, 'ledger_type_refund' => 0, 'enabled' => 1,
    'pull_enabled' => 1, 'push_enabled' => 0, 'appointment_sot' => 'onec', 'clinic_id' => '', 'http_base' => '', 'has_api_token' => false,
];

$cfg = OnecConfigurations::get((string)$conn['config_id']);
$entityRows = [];
if ($cfg !== null) {
    $enabled = OnecSync::enabledEntities($conn, $cfg);
    foreach (OnecConfigurations::entityDefs($cfg) as $eid => $def) {
        $entityRows[] = [
            'id' => $eid,
            'sink' => (string)$def['sink'],
            'set' => (string)$def['set'],
            'enabled' => in_array($eid, $enabled, true),
            'cash' => $def['ledger'] ?? null,
        ];
    }
}
$configs = [];
foreach (OnecConfigurations::ids() as $cid) {
    $c = OnecConfigurations::get($cid);
    if ($c !== null) {
        $configs[$cid] = t($c->labelKey()) . ($c->draft() ? ' · ' . t('onec.draft') : '');
    }
}

if ($wantsJson) {
    AgentHttp::emit(['ok' => true, 'connection' => $conn, 'entities' => $entityRows, 'configurations' => array_keys($configs), 'state' => OnecStateRepository::all($id)]);

    return;
}

View::render('connection', [
    'title' => $id > 0 ? t('onec.connection.edit') : t('onec.connection.new'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('onec.title'), 'href' => '/onec'],
        ['label' => $id > 0 ? (string)$conn['name'] : t('onec.connection.new'), 'current' => true],
    ]),
    'conn' => $conn,
    'configs' => $configs,
    'entityRows' => $entityRows,
    'draft' => $cfg !== null && $cfg->draft(),
    'lanBlocked' => !empty($conn['allow_private']) && !OnecSync::lanAllowed($conn),
    'state' => $id > 0 ? OnecStateRepository::all($id) : [],
    'dataMode' => ImportDataMode::mode(),
    'writable' => $cfg instanceof OnecWritable,
    'httpApi' => $cfg instanceof OnecWritable && $cfg->usesHttpApi(),
    'outboxPending' => $id > 0 ? OnecOutboxRepository::pendingCount($id) : 0,
], 'layout', 'onec');
