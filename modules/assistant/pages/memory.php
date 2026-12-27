<?php
declare(strict_types=1);

// What the assistant remembers: overviews and the facts behind them. The page itself carries one overview and counters only;
// facts, quotes, earlier versions and chats are asked for when they are opened. Rules live in MemOverview / MemFacts / MemRefresh.
if (!AssistantChats::enabled()) {
    AgentHttp::error(t('assistant.chats.off'), 404);
}
$scope = MemScope::current();
$facts = new MemFacts($scope);
$overview = new MemOverview($scope);
// Lists of ids travel as one field: a thousand chats would not fit into max_input_vars.
$ids = static fn(string $k): array => array_values(array_unique(array_filter(array_map('intval', explode(',', (string)($_REQUEST[$k] ?? ''))))));
$project = static fn(array $from, string $k): ?int => trim((string)($from[$k] ?? '')) === '' ? null : max(0, (int)$from[$k]);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        $profile = (string)($_POST['profile'] ?? '');
        switch ((string)($_POST['action'] ?? '')) {
            case 'save':
                $out = ['id' => $facts->save((int)($_POST['id'] ?? 0), (string)($_POST['statement'] ?? ''), (string)($_POST['topic'] ?? ''), $project($_POST, 'project'))];
                break;
            case 'exclude':
                $out = ['changed' => $facts->exclude($ids('ids'))];
                break;
            case 'restore':
                $out = ['changed' => $facts->restore($ids('ids'))];
                break;
            case 'delete':
                $facts->delete($ids('ids'));
                $out = [];
                break;
            case 'egress':
                $facts->setEgress(!empty($_POST['allowed']));
                $out = [];
                break;
            case 'night':
                MemRefresh::setNight($scope, !empty($_POST['on']) ? $profile : '');
                $out = [];
                break;
            case 'paste':
                $out = ['chat_id' => $facts->paste((string)($_POST['text'] ?? ''), (int)strtotime((string)($_POST['date'] ?? '') . ' 12:00'))];
                break;
            case 'estimate':
                $pick = array_flip($ids('chats'));
                $out = ['estimate' => MemFactsJob::estimate(array_values(array_filter(MemFactsJob::chats($scope), static fn(array $c): bool => isset($pick[$c['id']]))), $profile)];
                break;
            case 'job_start':
                $out = ['job' => LongJob::public(MemRefresh::start($scope, $ids('chats'), $profile))];
                break;
            case 'job_tick':
                $job = LongJob::tick((string)($_POST['job_id'] ?? ''), MemRefresh::TYPE);
                AgentHttp::emit(['ok' => ($job['status'] ?? '') !== LongJob::STATUS_ERROR, 'job' => LongJob::public($job), 'error' => (string)($job['error'] ?? '')]);
                // no break: emit ends the request
            case 'job_cancel':
                $out = ['job' => LongJob::public(LongJob::cancel((string)($_POST['job_id'] ?? ''), MemRefresh::TYPE))];
                break;
            default:
                throw new InvalidArgumentException('Unknown action');
        }
        AgentHttp::emit(['ok' => true] + $out);
    } catch (InvalidArgumentException | RuntimeException $e) {
        AgentHttp::error($e->getMessage(), 400);
    }
}

$pid = $project($_GET, 'p') ?? 0;
$projects = array_column(AssistantChats::store()->projects(), null, 'id');
if ($pid > 0 && !isset($projects[$pid])) {
    AgentHttp::error(t('memory.err.not_found'), 404);
}
$part = (string)($_GET['part'] ?? '');
if ($part !== '') {
    try {
        switch ($part) {
            case 'facts':
                $page = $facts->find((isset($_GET['ids']) ? ['ids' => $ids('ids')] : [
                    'project' => $project($_GET, 'project'), 'old' => !empty($_GET['old']), 'q' => (string)($_GET['q'] ?? ''), 'offset' => (int)($_GET['offset'] ?? 0),
                ]));
                $out = ['more' => $page['more'], 'facts' => array_map(static fn(array $f): array => [
                    'id' => (int)$f['id'], 'text' => (string)$f['statement'], 'topic' => (string)$f['topic'], 'date' => (int)$f['dt'] > 0 ? date('m.Y', (int)$f['dt']) : '',
                    'status' => (string)$f['status'], 'own' => (int)$f['owner_dt'] > 0 && $f['status'] === 'active', 'project' => $f['place'] === MemFacts::GENERAL ? 0 : (int)$f['project_id'],
                    'place' => $f['place'] === MemFacts::PROJECT ? (string)($projects[(int)$f['project_id']]['name'] ?? '') : ($f['place'] !== '' ? t('assistant.memory.place.' . $f['place']) : ''),
                ], $page['facts'])];
                break;
            case 'quotes':
                $out = ['quotes' => array_map(static fn(array $q): array => ['text' => (string)$q['quote'], 'title' => (string)$q['title'], 'date' => (int)$q['dt'] > 0 ? date('d.m.Y', (int)$q['dt']) : '', 'href' => AssistantChats::url((int)$q['chat_id'])], $facts->quotes((int)($_GET['id'] ?? 0)))];
                break;
            case 'version':
                $v = $overview->version((int)($_GET['id'] ?? 0));
                $out = ['lines' => array_map(static fn(array $l): array => ['section' => t('memory.section.' . $l['s']), 'text' => (string)$l['text']], $v['lines'])];
                break;
            case 'chats':
                $out = ['groups' => []];
                $by = [];
                foreach (MemFactsJob::chats($scope) as $c) {
                    $by[isset($projects[$c['project_id']]) ? $c['project_id'] : 0][] = ['id' => $c['id'], 'title' => $c['title'], 'date' => date('d.m.Y', $c['dt']), 'unread' => $c['unread']];
                }
                foreach ([0 => t('assistant.memory.no_project')] + array_column($projects, 'name', 'id') as $id => $name) {
                    if (isset($by[$id])) {
                        $out['groups'][] = ['name' => $name, 'chats' => $by[$id]];
                    }
                }
                break;
            default:
                throw new InvalidArgumentException('Unknown part');
        }
        AgentHttp::emit(['ok' => true] + $out);
    } catch (InvalidArgumentException $e) {
        AgentHttp::error($e->getMessage(), 400);
    }
}

$current = $overview->current($pid);
$counts = $facts->counts();
$last = MemRefresh::lastRun($scope);
if (AgentHttp::wantsJson()) {
    AgentHttp::emit(['ok' => true, 'project_id' => $pid, 'overview' => $current, 'counts' => $counts, 'night' => MemRefresh::night($scope) !== '', 'last_run' => $last, 'egress' => $facts->egress()]);
}
$shares = $overview->shares();
$have = $facts->byProject();
$list = [];
foreach ($projects as $id => $p) {
    if ($id === $pid || isset($have[$id]) || ($shares[$id]['share'] ?? 0) >= 0.01) {
        $list[] = ['id' => $id, 'name' => $p['name'], 'share' => (float)($shares[$id]['share'] ?? 0), 'asleep' => ($shares[$id]['last'] ?? 0) < time() - MemOverview::SLEEP, 'isolated' => !empty($p['isolated'])];
    }
}
usort($list, static fn(array $a, array $b): int => $b['share'] <=> $a['share']);

View::render('memory', [
    'title' => t('assistant.memory.title'),
    'project_id' => $pid,
    'project' => $projects[$pid] ?? null,
    'list' => $list,
    'names' => array_column($projects, 'name', 'id'),
    'overview' => $current,
    'versions' => $overview->versions($pid),
    'facts_here' => $have[$pid] ?? 0,
    'facts_all' => $counts['proposed'] + $counts['active'],
    'egress' => $facts->egress(),
    'night' => MemRefresh::night($scope),
    'last' => $last,
    'profiles' => AssistantChats::profiles(),
    'breadcrumbs' => Breadcrumbs::withHome(array_merge([
        ['label' => AssistantConfig::displayName(), 'href' => '/assistant'],
        ['label' => t('assistant.memory.title'), 'href' => '/assistant/memory', 'current' => $pid === 0],
    ], $pid > 0 ? [['label' => (string)$projects[$pid]['name'], 'current' => true]] : [])),
], 'layout', 'assistant');
