#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * The 1C hub through its HTTP surface, in-process as a superadmin (same handlers as the UI and `agent.ops`):
 * overview / connection save / test / reset_state / runs / LongJob start+tick (a dry run on the simulator), the
 * pages render, no credential ever appears in a JSON or HTML response, a staff user without the permission is
 * refused, and every declared op resolves to a registered route. Creates one throwaway simulator connection and
 * removes it. SKIP when `onec` is off, not migrated, or there is no superadmin.
 *
 * Exit: 0 ok, 1 fail
 */
require_once dirname(__DIR__) . '/app/bootstrap.php';

$failed = 0;
$assert = static function (bool $ok, string $msg) use (&$failed): void {
    echo ($ok ? 'OK  ' : 'FAIL ') . $msg . "\n";
    if (!$ok) {
        $failed++;
    }
};

if (!ModuleManager::isEnabled('onec') || !class_exists('OnecConnectionsRepository', false) || !OnecConnectionsRepository::tableReady()
    || !ModuleManager::isEnabled('onec_bit_umc') || !Database::tableExists('base_onec_runs')) {
    echo "SKIP onec / onec_bit_umc are off or not migrated\n";
    exit(0);
}
$pdo = Database::pdo();
$uid = (int)$pdo->query(
    "SELECT u.id FROM base_users u JOIN base_admin_statuses s ON s.ID = u.ID_STATUS
     WHERE s.SUPERADMIN_ACCESS > 0 AND u.enabled = '1' ORDER BY u.id LIMIT 1"
)->fetchColumn();
if ($uid < 1) {
    echo "SKIP no enabled superadmin\n";
    exit(0);
}
$root = dirname(__DIR__);

/**
 * @param array<string,scalar> $args
 * @return array{ok:bool,http:int,payload:?array,error:string,html:string}
 */
$call = static function (string $method, string $pattern, array $args = [], bool $json = true): array {
    $resolved = Router::resolvePattern($pattern, []);
    if ($resolved === null) {
        return ['ok' => false, 'http' => 404, 'payload' => null, 'error' => 'route not registered: ' . $pattern, 'html' => ''];
    }
    $route = $resolved['route'];
    $perm = $route['permission'] ?? null;
    if (is_string($perm) && $perm !== '' && !Auth::can($perm)) {
        return ['ok' => false, 'http' => 403, 'payload' => null, 'error' => 'missing permission ' . $perm, 'html' => ''];
    }
    $cap = $route['capability'] ?? null;
    if (is_string($cap) && $cap !== '' && !Auth::capability($cap)) {
        return ['ok' => false, 'http' => 403, 'payload' => null, 'error' => 'missing capability ' . $cap, 'html' => ''];
    }
    $bag = [];
    foreach ($args as $k => $v) {
        $bag[(string)$k] = (string)$v;
    }
    $prev = [$_GET, $_POST, $_REQUEST, $_SERVER];
    $_GET = $method === 'GET' ? $bag + ($json ? ['format' => 'json'] : []) : ($json ? ['format' => 'json'] : []);
    $_POST = $method === 'GET' ? [] : $bag + ($json ? ['format' => 'json'] : []) + [Csrf::FIELD => Csrf::token()];
    $_REQUEST = array_merge($_GET, $_POST);
    $_SERVER['REQUEST_METHOD'] = $method;
    $_SERVER['HTTP_ACCEPT'] = $json ? 'application/json' : 'text/html';
    $html = '';
    if ($json) {
        $res = AgentHttp::capture(static function () use ($route, $resolved): void {
            Router::invokeHandler($route['handler'], $resolved['params'], $route);
        });
        $out = ['ok' => $res['ok'], 'http' => (int)$res['http'], 'payload' => $res['payload'], 'error' => (string)$res['error'], 'html' => ''];
    } else {
        ob_start();
        try {
            Router::invokeHandler($route['handler'], $resolved['params'], $route);
        } catch (Throwable $e) {
            echo '[[exception ' . get_class($e) . ']]';
        }
        $html = (string)ob_get_clean();
        $out = ['ok' => $html !== '', 'http' => 200, 'payload' => null, 'error' => '', 'html' => $html];
    }
    [$_GET, $_POST, $_REQUEST, $_SERVER] = $prev;

    return $out;
};

$code = 'zzonecagent';
$secret = 'ZZ-AGENT-PW-' . bin2hex(random_bytes(3));
$cleanup = static function () use ($code): void {
    $c = OnecConnectionsRepository::findByCode($code);
    if ($c !== null) {
        OnecConnectionsRepository::delete((int)$c['id']);
    }
};
register_shutdown_function($cleanup);

try {
    $cleanup();
    Auth::runAs($uid, static function () use ($assert, $call, $code, $secret, $root, $pdo): void {
        // route wiring
        $mj = json_decode((string)file_get_contents($root . '/modules/onec/module.json'), true) ?: [];
        $missing = [];
        foreach ((array)($mj['agent']['ops'] ?? []) as $op) {
            if (Router::resolvePattern((string)$op['path'], []) === null) {
                $missing[] = (string)$op['id'];
            }
        }
        $assert($missing === [], 'every agent op resolves to a registered route' . ($missing ? ' (missing: ' . implode(',', $missing) . ')' : ''));

        $r = $call('GET', '/onec');
        $assert($r['ok'] && is_array($r['payload']) && isset($r['payload']['configurations']), 'overview: JSON with the registered plugins (' . $r['error'] . ')');
        $ids = array_column((array)($r['payload']['configurations'] ?? []), 'id');
        $assert(in_array('onec_bit_umc', $ids, true), 'overview: lists the BIT.UMC plugin');

        $r = $call('POST', '/onec/connection', ['action' => 'save', 'code' => 'Bad Code', 'transport' => 'mock']);
        $assert(!$r['ok'] && $r['http'] === 400, 'save: a bad code is a 400');
        $r = $call('POST', '/onec/connection', [
            'action' => 'save', 'code' => $code, 'name' => 'ZZ agent', 'transport' => 'mock', 'config_id' => 'onec_bit_umc',
            'username' => 'zzagent', 'password' => $secret, 'page_size' => 50,
        ]);
        $id = (int)($r['payload']['id'] ?? $r['payload']['connection']['id'] ?? 0);
        $assert($r['ok'] && $id > 0, 'save: a simulator connection is created (' . $r['error'] . ')');
        $assert(stripos((string)json_encode($r['payload']), $secret) === false, 'save: the response never carries the password');

        $r = $call('GET', '/onec/connection', ['id' => $id]);
        $assert($r['ok'] && stripos((string)json_encode($r['payload']), $secret) === false && stripos((string)json_encode($r['payload']), 'zzagent') !== false, 'get: shows the user, never the password');

        $r = $call('POST', '/onec/connection', ['action' => 'save', 'id' => $id, 'name' => 'ZZ agent 2']);
        $kept = OnecConnectionsRepository::find($id) ?? [];
        $assert($r['ok'] && $kept['has_password'] === true && OnecConnectionsRepository::password($id) === $secret, 'partial save by an agent keeps the stored password');

        $r = $call('POST', '/onec/connection', ['action' => 'test', 'id' => $id]);
        $assert($r['ok'] && stripos((string)json_encode($r['payload']), 'onec_bit_umc') !== false, 'test: reaches the simulator and recognises the plugin (' . $r['error'] . ')');

        $r = $call('POST', '/onec/longjob', ['action' => 'job_start', 'connection_id' => $id, 'dry_run' => 1]);
        $jobId = (string)($r['payload']['job']['id'] ?? '');
        $assert($r['ok'] && $jobId !== '', 'longjob: a dry run starts (' . $r['error'] . ')');
        $done = false;
        for ($i = 0; $i < 12 && $jobId !== ''; $i++) {
            $t = $call('POST', '/onec/longjob', ['action' => 'job_tick', 'job_id' => $jobId]);
            $st = (string)($t['payload']['job']['status'] ?? '');
            if (in_array($st, ['done', 'finished', 'completed', 'ok'], true) || !empty($t['payload']['job']['finished'])) {
                $done = true;
                break;
            }
            if (!$t['ok']) {
                break;
            }
        }
        $assert($done, 'longjob: the dry run completes within its ticks');
        $r = $call('GET', '/onec/runs', ['connection_id' => $id]);
        $kinds = array_column((array)($r['payload']['runs'] ?? []), 'kind');
        $assert($r['ok'] && in_array('dry_run', $kinds, true), 'runs: the dry run is journaled');
        $assert(stripos((string)json_encode($r['payload']), $secret) === false, 'runs: no password');
        $assert((int)$pdo->query("SELECT COUNT(*) FROM base_import_id_map WHERE SOURCE = 'onec' AND TENANT = " . $pdo->quote($code))->fetchColumn() === 0, 'a dry run wrote nothing to the id map');

        $r = $call('POST', '/onec/connection', ['action' => 'reset_state', 'id' => $id]);
        $assert($r['ok'] && OnecStateRepository::all($id) === [], 'reset_state clears the cursors');

        // pages
        foreach (['/onec' => $code, '/onec/runs' => '', '/onec/connection' => 'onec_bit_umc'] as $path => $needle) {
            $h = $call('GET', $path, $path === '/onec/connection' ? ['id' => $id] : [], false);
            $bad = (bool)preg_match('/\[\[exception|Warning:|Notice:|Fatal error|Deprecated:/', $h['html']);
            $assert($h['html'] !== '' && !$bad, "page {$path} renders without PHP errors");
            $assert($needle === '' || str_contains($h['html'], $needle), "page {$path} shows its content");
            $assert(stripos($h['html'], $secret) === false, "page {$path} never contains the password");
        }
        $h = $call('GET', '/onec/connection', ['id' => 0], false);
        $assert(!preg_match('/\[\[exception|Warning:|Notice:|Fatal error/', $h['html']) && $h['html'] !== '', 'the new-connection form renders');
    });

    // a staff user without the permission is refused
    $plain = (int)$pdo->query(
        "SELECT u.id FROM base_users u JOIN base_admin_statuses s ON s.ID = u.ID_STATUS
         WHERE s.SUPERADMIN_ACCESS = 0 AND u.enabled = '1' ORDER BY u.id LIMIT 1"
    )->fetchColumn();
    if ($plain > 0) {
        Auth::runAs($plain, static function () use ($assert, $call): void {
            $r = $call('GET', '/onec');
            $assert(!$r['ok'] && $r['http'] === 403, 'a staff user without onec.view is refused');
            $r = $call('POST', '/onec/connection', ['action' => 'save', 'code' => 'zzonecdeny', 'transport' => 'mock']);
            $assert(!$r['ok'] && $r['http'] === 403, 'a staff user cannot save a connection');
        });
        $assert(OnecConnectionsRepository::findByCode('zzonecdeny') === null, 'the refused save created nothing');
    } else {
        echo "SKIP no ordinary staff user for the refusal check\n";
    }
} finally {
    $cleanup();
}

echo $failed === 0 ? "\nAll onec-agent checks passed\n" : "\n{$failed} check(s) FAILED\n";
exit($failed === 0 ? 0 : 1);
