<?php
declare(strict_types=1);

$id = trim((string)Router::param('id'));
if ($id === '' || !preg_match('/^[a-z][a-z0-9_]*$/', $id)) {
    http_response_code(404);
    echo t('core.modules.err.no_module');
    return;
}

$report = UpdateEngine::exportLocalPackage('module', $id);
if (empty($report['ok'])) {
    http_response_code((int)($report['http'] ?? 400));
    echo (string)($report['error'] ?? t('core.modules.err.export'));
    return;
}

$path = (string)$report['path'];
$filename = (string)($report['filename'] ?? ('freesaas-module-' . $id . '.zip'));
EventBus::emit('security.event', ['type' => 'export.module_package', 'severity' => 'info', 'data' => ['module' => $id]]);
header('Content-Type: application/zip');
header('Content-Disposition: attachment; filename="' . str_replace('"', '', $filename) . '"');
header('Content-Length: ' . (string)filesize($path));
readfile($path);
@unlink($path);
