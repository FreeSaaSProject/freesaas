<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$message = '';
$error = '';
$action = (string)($_POST['action'] ?? ($_GET['action'] ?? ''));

if ($action === 'inn_lookup' && (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' || $wantsJson)) {
    $inn = (string)($_POST['inn'] ?? ($_GET['inn'] ?? ''));
    $res = DocsInnLookup::lookup($inn);
    $ajax = $wantsJson
        || (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower((string)$_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest');
    if ($ajax) {
        if ($wantsJson) {
            if (!$res['ok']) {
                AgentHttp::error((string)($res['error'] ?? t('docs.settings.inn.err_not_found')), 400);
                return;
            }
            AgentHttp::emit($res);
            return;
        }
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($res, JSON_UNESCAPED_UNICODE);
        return;
    }
    if ($res['ok'] && is_array($res['org'] ?? null)) {
        DocsConfig::setOrg(array_merge(DocsConfig::org(), $res['org']));
        $message = t('docs.settings.inn.ok', ['source' => (string)($res['source'] ?? '')]);
    } else {
        $error = (string)($res['error'] ?? t('docs.settings.inn.err_not_found'));
    }
} elseif (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        // Agents send only the keys they change; the HTML form posts everything (checkbox absent = off).
        if (!$wantsJson || array_key_exists('qr_archive', $_POST)) {
            DocsConfig::setQrArchive(!empty($_POST['qr_archive']));
        }
        if (!$wantsJson || array_key_exists('fill_templates', $_POST)) {
            DocsConfig::setFillTemplatesEnabled(!empty($_POST['fill_templates']));
        }
        if (array_key_exists('dadata_api_key_clear', $_POST) && !empty($_POST['dadata_api_key_clear'])) {
            DocsConfig::setDadataApiKey('');
        } elseif (array_key_exists('dadata_api_key', $_POST)) {
            $key = trim((string)$_POST['dadata_api_key']);
            if ($key !== '') {
                DocsConfig::setDadataApiKey($key);
            }
        }

        $org = isset($_POST['org']) && is_array($_POST['org']) ? $_POST['org'] : [];
        if ($wantsJson && $org !== []) {
            $org = array_merge(DocsConfig::org(), $org);
        } elseif (!$wantsJson) {
            $org = array_merge(DocsConfig::org(), $org);
        }

        if (!empty($_POST['signature_remove'])) {
            DocsOrgAssets::remove(DocsOrgAssets::KIND_SIGNATURE);
            $org['signature'] = '';
        }
        if (!empty($_POST['stamp_remove'])) {
            DocsOrgAssets::remove(DocsOrgAssets::KIND_STAMP);
            $org['stamp'] = '';
        }
        if (!$wantsJson && isset($_FILES['signature_file']) && is_array($_FILES['signature_file'])) {
            $url = DocsOrgAssets::saveFromUpload(DocsOrgAssets::KIND_SIGNATURE, $_FILES['signature_file']);
            if ($url !== '') {
                $org['signature'] = $url;
            }
        }
        if (!$wantsJson && isset($_FILES['stamp_file']) && is_array($_FILES['stamp_file'])) {
            $url = DocsOrgAssets::saveFromUpload(DocsOrgAssets::KIND_STAMP, $_FILES['stamp_file']);
            if ($url !== '') {
                $org['stamp'] = $url;
            }
        }

        if ($org !== []) {
            DocsConfig::setOrg($org);
        }
        $message = t('core.common.saved');
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$qrLib = class_exists('StickerQr', false) || is_file(base_path('modules/stickers/lib/phpqrcode/phpqrcode.php'));
if ($wantsJson && $action !== 'inn_lookup') {
    AgentHttp::emit([
        'ok' => $error === '',
        'message' => $message !== '' ? $message : null,
        'error' => $error !== '' ? $error : null,
        'qr_archive' => DocsConfig::qrArchive(),
        'fill_templates' => DocsConfig::fillTemplatesEnabled(),
        'qr_library' => $qrLib,
        'dadata_configured' => DocsConfig::dadataApiKey() !== '',
        'org' => DocsConfig::org(),
        'vat_nds_kinds' => DocsConfig::VAT_NDS_KINDS,
    ]);
    return;
}

View::render('settings', [
    'title' => t('docs.menu.settings'),
    'qrArchive' => DocsConfig::qrArchive(),
    'fillTemplates' => DocsConfig::fillTemplatesEnabled(),
    'qrLib' => $qrLib,
    'org' => DocsConfig::org(),
    'dadataKey' => DocsConfig::dadataApiKey(),
    'message' => $message,
    'error' => $error,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('docs.menu.list'), 'href' => '/documents'],
        ['label' => t('docs.menu.settings'), 'current' => true],
    ]),
], 'layout', 'docs');
