<?php
declare(strict_types=1);

if (class_exists('Csrf', false) && !Csrf::verify()) {
    Csrf::deny('csrf');
    return;
}
if (!Auth::can('import.manage')) {
    AgentHttp::error('forbidden', 403);
}

$action = trim((string)($_POST['action'] ?? ''));
try {
    if ($action === 'job_start') {
        $payload = null;
        if (isset($_POST['payload_json']) && is_string($_POST['payload_json'])) {
            $decoded = json_decode($_POST['payload_json'], true);
            if (is_array($decoded)) {
                $payload = $decoded;
            }
        }
        if ($payload === null && is_array($_SESSION['import_tabular'] ?? null)) {
            $stash = $_SESSION['import_tabular'];
            $schema = (string)($stash['schema'] ?? 'clients');
            $headers = is_array($stash['headers'] ?? null) ? $stash['headers'] : [];
            $rows = is_array($stash['rows'] ?? null) ? $stash['rows'] : [];
            $mapping = is_array($stash['mapping'] ?? null) ? $stash['mapping'] : [];
            foreach (ImportTabular::fieldsForSchema($schema) as $field) {
                $col = trim((string)($_POST['map_' . $field] ?? ''));
                if ($col !== '') {
                    $mapping[$field] = $col;
                }
            }
            $items = ImportTabular::mapRows($schema, $headers, $rows, $mapping);
            $payload = ImportTabular::toPayload($schema, $items, [
                'dry_run' => false,
                'source' => 'tabular',
                'user_id' => Auth::userId(),
            ]);
        }
        if (!is_array($payload)) {
            AgentHttp::error('payload required', 400);
            return;
        }
        $payload['dry_run'] = false;
        $job = LongJob::start(ImportLongJob::TYPE_TABULAR, [
            'payload' => $payload,
        ], ['context' => 'ui']);
        AgentHttp::emit(['ok' => true, 'job' => LongJob::public($job)]);
    }
    if ($action === 'job_tick') {
        $id = (string)($_POST['job_id'] ?? '');
        $job = LongJob::tick($id, ImportLongJob::TYPE_TABULAR);
        AgentHttp::emit([
            'ok' => ($job['status'] ?? '') !== LongJob::STATUS_ERROR,
            'job' => LongJob::public($job),
        ]);
    }
    if ($action === 'job_cancel') {
        $id = (string)($_POST['job_id'] ?? '');
        $job = LongJob::cancel($id, ImportLongJob::TYPE_TABULAR);
        AgentHttp::emit(['ok' => true, 'job' => LongJob::public($job)]);
    }
    AgentHttp::error('Unknown action', 400);
} catch (Throwable $e) {
    AgentHttp::error($e->getMessage(), 400);
}
