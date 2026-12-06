<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$message = '';
$error = '';
$headers = [];
$rows = [];
$mapping = [];
$schema = trim((string)($_POST['schema'] ?? $_GET['schema'] ?? 'clients'));
if (!in_array($schema, ImportTabular::SCHEMAS, true)) {
    $schema = 'clients';
}
$dryReport = null;
$previewMeta = null;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string)($_POST['action'] ?? 'upload');
    try {
        if ($action === 'upload') {
            $file = $_FILES['file'] ?? null;
            if (!is_array($file) || (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                throw new InvalidArgumentException(t('import.tabular.err.parse', ['error' => 'upload']));
            }
            $parsed = ImportTabular::parseFile((string)$file['tmp_name'], (string)($file['name'] ?? ''));
            if (empty($parsed['ok'])) {
                throw new InvalidArgumentException(t('import.tabular.err.parse', [
                    'error' => (string)($parsed['error'] ?? ''),
                ]));
            }
            $headers = $parsed['headers'] ?? [];
            $rows = array_slice($parsed['rows'] ?? [], 0, 5000);
            $cached = ImportMappingCacheRepository::find($schema, $headers);
            $mapping = is_array($cached) && $cached !== []
                ? $cached
                : ImportTabular::autoMap($schema, $headers);
            $previewMeta = [
                'rows' => count($rows),
                'headers' => count($headers),
                'format' => (string)($parsed['format'] ?? ''),
            ];
            $message = t('import.tabular.preview_ok', [
                'rows' => (string)count($rows),
                'headers' => (string)count($headers),
            ]);
            // Stash in session for apply step.
            $_SESSION['import_tabular'] = [
                'schema' => $schema,
                'headers' => $headers,
                'rows' => $rows,
                'mapping' => $mapping,
            ];
        } elseif ($action === 'dry_run' || $action === 'apply') {
            $stash = is_array($_SESSION['import_tabular'] ?? null) ? $_SESSION['import_tabular'] : null;
            if ($stash === null) {
                throw new InvalidArgumentException(t('import.tabular.err.parse', ['error' => 'no preview']));
            }
            $schema = (string)($stash['schema'] ?? $schema);
            $headers = is_array($stash['headers'] ?? null) ? $stash['headers'] : [];
            $rows = is_array($stash['rows'] ?? null) ? $stash['rows'] : [];
            $mapping = [];
            foreach (ImportTabular::fieldsForSchema($schema) as $field) {
                $col = trim((string)($_POST['map_' . $field] ?? ''));
                if ($col !== '') {
                    $mapping[$field] = $col;
                }
            }
            if ($mapping === []) {
                $mapping = is_array($stash['mapping'] ?? null) ? $stash['mapping'] : [];
            }
            if ($mapping === []) {
                throw new InvalidArgumentException(t('import.tabular.err.mapping'));
            }
            ImportMappingCacheRepository::save($schema, $headers, $mapping);
            $_SESSION['import_tabular']['mapping'] = $mapping;
            $items = ImportTabular::mapRows($schema, $headers, $rows, $mapping);
            $payload = ImportTabular::toPayload($schema, $items, [
                'dry_run' => $action === 'dry_run',
                'source' => 'tabular',
                'user_id' => Auth::userId(),
            ]);
            if ($action === 'dry_run') {
                $dryReport = ImportApply::apply($payload);
                $message = t('import.longjob.tabular_done', [
                    'created' => (string)(int)($dryReport['created'] ?? 0),
                    'updated' => (string)(int)($dryReport['updated'] ?? 0),
                    'errors' => (string)(int)($dryReport['errors'] ?? 0),
                ]);
            } else {
                // Apply is started via LongJob from the form JS; sync fallback:
                if ($wantsJson && empty($_POST['via_job'])) {
                    $dryReport = ImportApply::apply(array_merge($payload, ['dry_run' => false]));
                    AgentHttp::emit(['ok' => true, 'report' => $dryReport, 'payload_ready' => true]);
                    return;
                }
                AgentHttp::emit([
                    'ok' => true,
                    'payload' => $payload,
                    'start' => [
                        'type' => ImportLongJob::TYPE_TABULAR,
                        'payload' => $payload,
                    ],
                ]);
                return;
            }
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
        if ($wantsJson) {
            AgentHttp::error($error, 400);
            return;
        }
    }

    if ($wantsJson) {
        if ($error !== '') {
            AgentHttp::error($error, 400);
            return;
        }
        AgentHttp::emit([
            'ok' => true,
            'message' => $message,
            'schema' => $schema,
            'headers' => $headers,
            'mapping' => $mapping,
            'preview' => $previewMeta,
            'report' => $dryReport,
            'row_sample' => array_slice($rows, 0, 5),
        ]);
        return;
    }
}

if ($headers === [] && is_array($_SESSION['import_tabular'] ?? null)) {
    $stash = $_SESSION['import_tabular'];
    $schema = (string)($stash['schema'] ?? $schema);
    $headers = is_array($stash['headers'] ?? null) ? $stash['headers'] : [];
    $rows = is_array($stash['rows'] ?? null) ? $stash['rows'] : [];
    $mapping = is_array($stash['mapping'] ?? null) ? $stash['mapping'] : [];
}

if ($wantsJson && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    AgentHttp::emit([
        'ok' => true,
        'schemas' => ImportTabular::SCHEMAS,
        'schema' => $schema,
        'fields' => ImportTabular::fieldsForSchema($schema),
        'headers' => $headers,
        'mapping' => $mapping,
        'row_count' => count($rows),
    ]);
    return;
}

View::render('tabular', [
    'title' => t('import.tabular.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('import.menu.list'), 'href' => '/import'],
        ['label' => t('import.tabular.title'), 'current' => true],
    ]),
    'message' => $message,
    'error' => $error,
    'schema' => $schema,
    'schemas' => ImportTabular::SCHEMAS,
    'fields' => ImportTabular::fieldsForSchema($schema),
    'headers' => $headers,
    'mapping' => $mapping,
    'row_count' => count($rows),
    'row_sample' => array_slice($rows, 0, 5),
    'report' => $dryReport,
], 'layout', 'import');
