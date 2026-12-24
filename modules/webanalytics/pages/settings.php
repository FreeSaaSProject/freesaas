<?php
declare(strict_types=1);

$json = AgentHttp::wantsJson();
$error = '';
$message = '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && isset($_GET['download_geoip'])) {
    $path = WebAnalyticsConfig::geoipPath();
    if (!is_file($path)) {
        http_response_code(404);
        echo t('webanalytics.geoip.missing');
        exit;
    }
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="country.mmdb"');
    header('Content-Length: ' . (string)filesize($path));
    readfile($path);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $in = $_POST;
    if ($json) {
        $decoded = json_decode(request_raw_body(), true);
        if (is_array($decoded)) {
            $in = array_merge($in, $decoded);
        }
    }
    $action = (string)($in['action'] ?? 'save');
    try {
        if ($action === 'save' || $action === '') {
            WebAnalyticsConfig::save(is_array($in) ? $in : []);
        } elseif ($action === 'upload_geoip') {
            $tmp = (string)($_FILES['geoip']['tmp_name'] ?? '');
            if ($tmp === '' || !is_uploaded_file($tmp)) {
                throw new InvalidArgumentException(t('webanalytics.geoip.err.invalid'));
            }
            WebAnalyticsGeoip::installFromUpload($tmp);
        } elseif ($action === 'install_geoip_path') {
            $path = (string)($in['path'] ?? '');
            if ($path === '' || !is_file($path)) {
                throw new InvalidArgumentException(t('webanalytics.geoip.err.invalid'));
            }
            WebAnalyticsGeoip::installFromPath($path);
        } elseif ($action === 'save_acl') {
            $uid = (int)($in['user_id'] ?? 0);
            $ids = $in['host_ids'] ?? [];
            if (!is_array($ids)) {
                $ids = [];
            }
            WebAnalyticsRepository::saveAcl($uid, array_map('intval', $ids));
        } elseif ($action === 'save_host') {
            $hid = (int)($in['host_id'] ?? 0);
            if ($hid < 1) {
                throw new InvalidArgumentException(t('webanalytics.err.forbidden_host'));
            }
            WebAnalyticsRepository::saveBinding($hid, [
                'timezone' => (string)($in['timezone'] ?? ''),
                'tracking_enabled' => !empty($in['tracking_enabled']),
                'uniques_enabled' => !empty($in['uniques_enabled']),
                'uniques_confirm' => !empty($in['uniques_confirm']),
                'purge_uniques' => !empty($in['purge_uniques']),
            ]);
        } else {
            throw new InvalidArgumentException('unknown_action');
        }
        if ($json) {
            AgentHttp::emit(['ok' => true, 'config' => WebAnalyticsConfig::summary()]);
        }
        flash_set('ok', t('core.common.saved'));
        redirect('/webanalytics/settings');
    } catch (Throwable $e) {
        $error = $e->getMessage();
        if ($json) {
            AgentHttp::error($error, 400);
        }
    }
}

$staff = [];
if (class_exists('UsersRepository', false)) {
    foreach (UsersRepository::listEnabledStaff() as $u) {
        $staff[(int)$u['id']] = (string)($u['name'] !== '' ? $u['name'] : $u['login']);
    }
}

if ($json) {
    AgentHttp::emit([
        'ok' => true,
        'config' => WebAnalyticsConfig::summary(),
        'hosts' => WebAnalyticsRepository::listTrackedHosts(),
    ]);
}

View::render('settings', [
    'title' => t('webanalytics.menu.settings'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('webanalytics.menu.dashboard'), 'href' => '/webanalytics'],
        ['label' => t('webanalytics.menu.settings'), 'current' => true],
    ]),
    'cfg' => WebAnalyticsConfig::summary(),
    'error' => $error,
    'message' => $message,
    'hosts' => WebAnalyticsRepository::listTrackedHosts(),
    'staff' => $staff,
    'uniquesOn' => WebAnalyticsRepository::uniquesEnabledCount() > 0,
], 'layout', 'webanalytics');
