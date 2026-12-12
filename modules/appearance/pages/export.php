<?php
declare(strict_types=1);

$id = AppearanceConfig::safeId((string)Router::param('id'));
if ($id === '' || AppearancePacks::get($id) === null) {
    http_response_code(404);
    echo t('appearance.err.unknown_pack');
    return;
}

if (!class_exists('UpdateLocalPackage', false)) {
    require_once base_path('app/Update/UpdateLocalPackage.php');
}

$report = UpdateLocalPackage::export('appearance_pack', $id);
if (empty($report['ok'])) {
    http_response_code(400);
    echo (string)($report['error'] ?? t('appearance.err.upload'));
    return;
}

$path = (string)$report['path'];
$filename = (string)($report['filename'] ?? ('appearance-pack-' . $id . '.zip'));
header('Content-Type: application/zip');
header('Content-Disposition: attachment; filename="' . str_replace('"', '', $filename) . '"');
header('Content-Length: ' . (string)filesize($path));
readfile($path);
@unlink($path);
