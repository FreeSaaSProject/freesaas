<?php
declare(strict_types=1);

// What the assistant knows about the owner: proposals, confirmed facts, sources of new ones. Rules live in MemFacts / MemFactsJob.
if (!AssistantChats::enabled()) {
    AgentHttp::error(t('assistant.chats.off'), 404);
}
$scope = MemScope::current();
$facts = new MemFacts($scope);
// Lists of ids travel as one field: a thousand chats would not fit into max_input_vars.
$ids = static fn(string $k): array => array_values(array_unique(array_filter(array_map('intval', explode(',', (string)($_POST[$k] ?? ''))))));

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        $profile = (string)($_POST['profile'] ?? '');
        switch ((string)($_POST['action'] ?? '')) {
            case 'decide':
                $out = ['changed' => $facts->decide($ids('ids'), (string)($_POST['status'] ?? ''))];
                break;
            case 'both':
                $facts->acceptBoth((int)($_POST['id'] ?? 0));
                $out = [];
                break;
            case 'save':
                $out = ['id' => $facts->save((int)($_POST['id'] ?? 0), (string)($_POST['statement'] ?? ''), (string)($_POST['topic'] ?? ''))];
                break;
            case 'delete':
                $facts->delete($ids('ids'));
                $out = [];
                break;
            case 'egress':
                $facts->setEgress(!empty($_POST['allowed']));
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
                $chats = !empty($_POST['notes']) ? MemFactsJob::notes($scope) : $ids('chats');
                if (!empty($_POST['trial']) && count($chats) > MemFactsJob::TRIAL) {
                    // Spread over the whole choice: old and new chats, not only the first ones.
                    $step = count($chats) / MemFactsJob::TRIAL;
                    $chats = array_map(static fn(int $i): int => $chats[(int)($i * $step)], range(0, MemFactsJob::TRIAL - 1));
                }
                $out = ['job' => LongJob::public(MemFactsJob::start($scope, $chats, $profile))];
                break;
            case 'job_tick':
                $job = LongJob::tick((string)($_POST['job_id'] ?? ''), MemFactsJob::TYPE);
                AgentHttp::emit(['ok' => ($job['status'] ?? '') !== LongJob::STATUS_ERROR, 'job' => LongJob::public($job), 'error' => (string)($job['error'] ?? '')]);
                // no break: emit ends the request
            case 'job_cancel':
                $out = ['job' => LongJob::public(LongJob::cancel((string)($_POST['job_id'] ?? ''), MemFactsJob::TYPE))];
                break;
            default:
                throw new InvalidArgumentException('Unknown action');
        }
        AgentHttp::emit(['ok' => true] + $out);
    } catch (InvalidArgumentException | RuntimeException $e) {
        AgentHttp::error($e->getMessage(), 400);
    }
}

$counts = $facts->counts();
$tab = (string)($_GET['tab'] ?? '');
if (!in_array($tab, ['proposed', 'active', 'old'], true)) {
    $tab = $counts['proposed'] > 0 ? 'proposed' : 'active';
}
$list = $facts->list($tab === 'old' ? ['superseded', 'rejected'] : [$tab]);
if (AgentHttp::wantsJson()) {
    AgentHttp::emit(['ok' => true, 'counts' => $counts, 'egress' => $facts->egress(), 'facts' => $list]);
}

View::render('memory', [
    'title' => t('assistant.memory.title'),
    'tab' => $tab,
    'counts' => $counts,
    'facts' => $list,
    'others' => array_column($facts->list(MemFacts::STATUSES), 'statement', 'id'),
    'egress' => $facts->egress(),
    'notes' => count(MemFactsJob::notes($scope)),
    'chats' => MemFactsJob::chats($scope),
    'projects' => array_column(AssistantChats::store()->projects(), 'name', 'id'),
    'profiles' => AssistantChats::profiles(),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => AssistantConfig::displayName(), 'href' => '/assistant'],
        ['label' => t('assistant.memory.title'), 'current' => true],
    ]),
], 'layout', 'assistant');
