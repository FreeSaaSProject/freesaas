<?php
declare(strict_types=1);

/**
 * Employee/staff JSON API for drafts (create/update/submit/discard/list/get).
 * Used by agent.ops and MCP when the bearer has mail.draft.
 */
if (!MailAccess::canDraft()) {
    AgentHttp::error(t('core.common.forbidden'), 403);
}

$manager = MailAccess::isManager();
$eid = MailAccess::currentEmployeeId();
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$in = AgentOps::requestInput();
$action = (string)($in['action'] ?? ($_GET['action'] ?? ''));

try {
    if ($method === 'GET') {
        $id = (int)($in['id'] ?? Router::param('id') ?? 0);
        if ($id > 0) {
            $row = MailDraftsRepository::find($id);
            if ($row === null) {
                AgentHttp::error(t('mail.err.draft_not_found'), 404);
            }
            if (!$manager && $eid > 0 && (int)$row['EMPLOYEE_ID'] !== $eid) {
                AgentHttp::error(t('mail.err.draft_forbidden'), 403);
            }
            AgentHttp::emit(['ok' => true, 'draft' => MailDraftsRepository::publicRow($row)]);
        }
        $opts = [
            'status' => (string)($in['status'] ?? ''),
            'q' => (string)($in['q'] ?? ''),
            'limit' => (int)($in['limit'] ?? 50),
            'offset' => (int)($in['offset'] ?? 0),
        ];
        if (!$manager) {
            if ($eid > 0) {
                $opts['employee_id'] = $eid;
            } else {
                $opts['user_id'] = (int)Auth::userId();
            }
        } elseif (isset($in['employee_id'])) {
            $opts['employee_id'] = (int)$in['employee_id'];
        }
        $res = MailDraftsRepository::list($opts);
        $items = [];
        foreach ($res['items'] as $row) {
            $items[] = MailDraftsRepository::publicRow($row);
        }
        AgentHttp::emit(['ok' => true, 'total' => $res['total'], 'items' => $items]);
    }

    if ($method !== 'POST') {
        AgentHttp::error('method_not_allowed', 405);
    }

    if ($action === 'create') {
        $data = $in;
        $data['user_id'] = (int)Auth::userId();
        $data['employee_id'] = $eid > 0 ? $eid : (int)($in['employee_id'] ?? 0);
        if (!$manager && $eid < 1) {
            AgentHttp::error(t('mail.err.draft_no_ai'), 403);
        }
        if (!$manager) {
            $data['employee_id'] = $eid;
        }
        $draft = MailDrafts::create($data);
        AgentHttp::emit(['ok' => true, 'action' => 'create', 'draft' => $draft]);
    }

    $id = (int)($in['id'] ?? Router::param('id') ?? 0);
    if ($id < 1) {
        AgentHttp::error(t('mail.err.draft_not_found'), 400);
    }

    if ($action === 'update') {
        $draft = MailDrafts::update($id, $in, $eid, $manager);
        AgentHttp::emit(['ok' => true, 'action' => 'update', 'draft' => $draft]);
    }
    if ($action === 'discard') {
        $draft = MailDrafts::discard($id, $eid, $manager);
        AgentHttp::emit(['ok' => true, 'action' => 'discard', 'draft' => $draft]);
    }
    if ($action === 'submit') {
        if ($eid < 1 && !$manager) {
            AgentHttp::error(t('mail.err.draft_no_ai'), 403);
        }
        $useEid = $eid > 0 ? $eid : (int)(MailDraftsRepository::find($id)['EMPLOYEE_ID'] ?? 0);
        $res = MailDrafts::submit($id, $useEid, (string)($in['idempotency_key'] ?? ''));
        AgentHttp::emit(['ok' => true, 'action' => 'submit'] + $res);
    }

    AgentHttp::error('unknown_action', 400);
} catch (Throwable $e) {
    AgentHttp::error($e->getMessage(), 400);
}
