<?php
declare(strict_types=1);

if (!Auth::can('messages.view')) {
    AgentHttp::error(t('messages.err.forbidden'), 403);
}

$action = trim((string)($_POST['action'] ?? ''));
try {
    if ($action === 'job_start') {
        $kind = trim((string)($_POST['job'] ?? ''));
        if ($kind === 'find') {
            $job = LongJob::start(MessagesSearch::TYPE, [
                'query' => trim((string)($_POST['q'] ?? '')),
                'queries' => MessagesSearch::stringList($_POST['queries'] ?? []),
                'account_id' => (int)($_POST['account_id'] ?? 0),
                'account_ids' => MessagesSearch::intList($_POST['account_ids'] ?? []),
                'contact_id' => (int)($_POST['contact_id'] ?? 0),
                'scoped' => !empty($_POST['scoped']),
            ], ['context' => 'ui']);
        } elseif ($kind === 'connect') {
            $job = LongJob::start(MessagesConnect::TYPE, [
                'items' => (string)($_POST['items'] ?? ''),
                'query' => trim((string)($_POST['q'] ?? '')),
            ], ['context' => 'ui']);
        } elseif ($kind === 'photos') {
            $job = LongJob::start(MessagesHistory::TYPE_PHOTOS, [
                'chat_id' => (int)($_POST['chat_id'] ?? 0),
            ], ['context' => 'ui']);
        } else {
            $job = LongJob::start(MessagesHistory::TYPE, [
                'chat_id' => (int)($_POST['chat_id'] ?? 0),
            ], ['context' => 'ui']);
        }
        messagesLongJobOwned($job);
        AgentHttp::emit(['ok' => true, 'action' => 'job_start', 'job' => LongJob::public($job)]);
    }
    if ($action === 'job_tick') {
        $job = messagesLongJobOwned(LongJob::get((string)($_POST['job_id'] ?? '')));
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $job = LongJob::tick((string)$job['id'], (string)($job['type'] ?? ''));
        AgentHttp::emit(['ok' => true, 'action' => 'job_tick', 'job' => LongJob::public($job)]);
    }
    if ($action === 'job_cancel') {
        $job = messagesLongJobOwned(LongJob::get((string)($_POST['job_id'] ?? '')));
        $job = LongJob::cancel((string)$job['id'], (string)($job['type'] ?? ''));
        AgentHttp::emit(['ok' => true, 'action' => 'job_cancel', 'job' => LongJob::public($job)]);
    }
    if ($action === 'job_found') {
        $job = messagesLongJobOwned(LongJob::get((string)($_POST['job_id'] ?? '')));
        if ((string)($job['type'] ?? '') !== MessagesSearch::TYPE || (string)($job['status'] ?? '') !== LongJob::STATUS_DONE) {
            throw new InvalidArgumentException(t('messages.err.action'));
        }
        $result = is_array($job['result'] ?? null) ? $job['result'] : [];
        $people = is_array($result['people'] ?? null) ? $result['people'] : [];
        $q = (string)($result['query'] ?? $job['query'] ?? '');
        $userId = MessagesOwner::jobUserId($job);
        $people = MessagesFind::refreshFound($userId, $people, (int)($result['contact_id'] ?? $job['contact_id'] ?? 0));
        $html = View::capture('_found', [
            'found' => $people,
            'q' => $q,
        ], 'messages');
        AgentHttp::emit([
            'ok' => true,
            'action' => 'job_found',
            'html' => $html,
            'count' => count($people),
            'query' => $q,
        ]);
    }
    AgentHttp::error(t('messages.err.action'), 400);
} catch (Throwable $e) {
    AgentHttp::rethrowIfCapture($e);
    AgentHttp::error($e->getMessage(), 400);
}

/**
 * @param array<string,mixed> $job
 * @return array<string,mixed>
 */
function messagesLongJobOwned(array $job): array
{
    if ((int)($job['user_id'] ?? 0) !== MessagesOwner::actorId()) {
        throw new RuntimeException(t('messages.err.forbidden'));
    }
    return $job;
}
