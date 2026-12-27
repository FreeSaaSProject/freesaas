<?php
declare(strict_types=1);

// ChatGPT export: upload in parts, overview, names of projects, import, result. Data and rules live in the memory module.
if (!AssistantChats::enabled()) {
    AgentHttp::error(t('assistant.chats.off'), 404);
}
$scope = MemScope::current();
$store = AssistantChats::store();
$runs = new MemImportRuns($scope);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        // A part of the file travels as the raw body, everything else as form fields.
        $action = (string)($_POST['action'] ?? $_GET['action'] ?? '');
        $id = (int)($_POST['import_id'] ?? $_GET['import_id'] ?? 0);
        switch ($action) {
            case 'upload':
                $out = $runs->begin(basename((string)($_POST['name'] ?? '')), (int)($_POST['size'] ?? 0), (int)($_POST['modified'] ?? 0));
                break;
            case 'part':
                $out = $runs->part($id, (int)($_GET['offset'] ?? 0), request_raw_body());
                break;
            case 'save':
            case 'job_start':
                $run = $runs->require($id);
                if (is_array($_POST['names'] ?? null)) {
                    $runs->setNames($id, $_POST['names']);
                }
                if (is_array($_POST['profile'] ?? null)) {
                    $runs->applyProfile($id, array_map('strval', $_POST['profile']));
                }
                if ($action === 'save') {
                    (new MemImporter($scope))->nameProjects($runs->require($id)['state']);
                    $out = [];
                    break;
                }
                $out = ['job' => LongJob::public(LongJob::start(MemImportJob::TYPE, ['import_id' => $run['id']], ['context' => 'ui']))];
                break;
            case 'job_tick':
                $job = LongJob::tick((string)($_POST['job_id'] ?? ''), MemImportJob::TYPE);
                AgentHttp::emit(['ok' => ($job['status'] ?? '') !== LongJob::STATUS_ERROR, 'job' => LongJob::public($job), 'error' => (string)($job['error'] ?? '')]);
                // no break: emit ends the request
            case 'job_cancel':
                $out = ['job' => LongJob::public(LongJob::cancel((string)($_POST['job_id'] ?? ''), MemImportJob::TYPE))];
                break;
            case 'discard':
                $runs->discard($id);
                $out = [];
                break;
            case 'egress':
                $out = ['changed' => $store->allowEgressImported(!empty($_POST['allowed']), (int)($_POST['project_id'] ?? 0))];
                break;
            default:
                throw new InvalidArgumentException('Unknown action');
        }
        AgentHttp::emit(['ok' => true] + $out);
    } catch (InvalidArgumentException | RuntimeException $e) {
        AgentHttp::error($e->getMessage(), 400);
    }
}

$list = $runs->all();
$active = null;
$history = [];
foreach ($list as $r) {
    if ($active === null && in_array($r['status'], ['upload', 'scan', 'ready', 'running'], true)) {
        $active = $r;
    } elseif (in_array($r['status'], ['done', 'cancelled'], true)) {
        $history[] = $r;
    }
}
if (AgentHttp::wantsJson()) {
    AgentHttp::emit(['ok' => true, 'active' => $active, 'history' => $history, 'imported' => $store->importedByProject()]);
}

// The import is done, the index of search by meaning is not: shown as a separate, optional step.
$search = $active === null && ($history[0]['status'] ?? '') === 'done' && ($history[0]['state']['stage'] ?? '') === 'vectors' ? $store->stats() : null;

View::render('import', [
    'title' => t('assistant.import.title'),
    'search' => $search,
    'active' => $active,
    'history' => $history,
    'profile' => ($active['status'] ?? 'ready') === 'ready' && ($active ?? $history[0] ?? null) !== null ? $runs->profileDiff($active ?? $history[0]) : [],
    'imported' => $store->importedByProject(),
    'projects' => array_column($store->projects(), 'name', 'id'),
    'media' => MemFiles::ready(),
    'loose' => $history !== [] ? (new MemFiles($scope))->of(MemFiles::IMPORT, $history[0]['id']) : [],
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => AssistantConfig::displayName(), 'href' => '/assistant'],
        ['label' => t('assistant.import.title'), 'current' => true],
    ]),
], 'layout', 'assistant');
