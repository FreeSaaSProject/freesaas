<?php
declare(strict_types=1);

/**
 * Self-service operations of a digital employee (bearer fsae_ token only).
 * Each row is one HTTP route and one agent.ops entry in module.json (same path, same id).
 * The acting employee is always the token's employee; ids in paths only address its own rows.
 */
final class AiEmpApi
{
    /**
     * @return list<array{op:string,method:string,path:string,side:string,description:string}>
     */
    public static function routes(): array
    {
        $p = '/ai-employees/api';
        return [
            ['op' => 'context.get', 'method' => 'GET', 'path' => "$p/context", 'side' => 'read',
                'description' => 'Employee brief: persona, instructions, memory top, open tasks, goals, approvals; pass known_versions to get only changes'],
            ['op' => 'heartbeat', 'method' => 'POST', 'path' => "$p/heartbeat", 'side' => 'write',
                'description' => 'Report runtime liveness and metadata (label, agent_name, agent_version)'],
            ['op' => 'persona.get', 'method' => 'GET', 'path' => "$p/persona", 'side' => 'read',
                'description' => 'Read persona (identity) Markdown and version'],
            ['op' => 'persona.update', 'method' => 'POST', 'path' => "$p/persona", 'side' => 'write',
                'description' => 'Update own persona; allowed only when the manager enabled self-edit'],
            ['op' => 'instructions.get', 'method' => 'GET', 'path' => "$p/instructions", 'side' => 'read',
                'description' => 'Read job instructions Markdown and version'],
            ['op' => 'memory.search', 'method' => 'GET', 'path' => "$p/memory/search", 'side' => 'read',
                'description' => 'Search own long-term memory; params: q, types (comma list), target_type, target_id, limit'],
            ['op' => 'memory.top', 'method' => 'GET', 'path' => "$p/memory/top", 'side' => 'read',
                'description' => 'Most important own active memories'],
            ['op' => 'memory.changes', 'method' => 'GET', 'path' => "$p/memory/changes", 'side' => 'read',
                'description' => 'Own memories changed since a unix timestamp (param since)'],
            ['op' => 'memory.by_entity', 'method' => 'GET', 'path' => "$p/memory/by-entity", 'side' => 'read',
                'description' => 'Own memories linked to a business object; params: target_type, target_id'],
            ['op' => 'memory.get', 'method' => 'GET', 'path' => "$p/memory/{id}", 'side' => 'read',
                'description' => 'One own memory with its links'],
            ['op' => 'memory.create', 'method' => 'POST', 'path' => "$p/memory", 'side' => 'write',
                'description' => 'Store a memory: title, body_md, memory_type, tags, importance, confidence, source_ref, links'],
            ['op' => 'memory.update', 'method' => 'POST', 'path' => "$p/memory/{id}/update", 'side' => 'write',
                'description' => 'Update own memory (refused when locked by manager)'],
            ['op' => 'memory.archive', 'method' => 'POST', 'path' => "$p/memory/{id}/archive", 'side' => 'write',
                'description' => 'Archive own memory (refused when locked by manager)'],
            ['op' => 'memory.merge', 'method' => 'POST', 'path' => "$p/memory/merge", 'side' => 'write',
                'description' => 'Consolidate own memories: ids (list), title, body_md; sources become superseded'],
            ['op' => 'skills.search', 'method' => 'GET', 'path' => "$p/skills/search", 'side' => 'read',
                'description' => 'Search own and shared skills; params: q, limit'],
            ['op' => 'skills.get', 'method' => 'GET', 'path' => "$p/skills/{id}", 'side' => 'read',
                'description' => 'One skill with its body'],
            ['op' => 'skills.export', 'method' => 'GET', 'path' => "$p/skills/{id}/export", 'side' => 'read',
                'description' => 'Export a skill as SKILL.md text'],
            ['op' => 'skills.create', 'method' => 'POST', 'path' => "$p/skills", 'side' => 'write',
                'description' => 'Create an own skill: title, slug, description, body_md, applies_when'],
            ['op' => 'skills.update', 'method' => 'POST', 'path' => "$p/skills/{id}/update", 'side' => 'write',
                'description' => 'Update own skill (new version); shared and locked skills are refused'],
            ['op' => 'skills.import', 'method' => 'POST', 'path' => "$p/skills/import", 'side' => 'write',
                'description' => 'Import an own skill from SKILL.md text (param: skill_md)'],
            ['op' => 'kb.search', 'method' => 'GET', 'path' => "$p/kb/search", 'side' => 'read',
                'description' => 'Search knowledge base (corporate bound to you + personal); results carry scope and fact_marking'],
            ['op' => 'kb.get', 'method' => 'GET', 'path' => "$p/kb/{id}", 'side' => 'read',
                'description' => 'One knowledge base item visible to you'],
            ['op' => 'kb.save', 'method' => 'POST', 'path' => "$p/kb", 'side' => 'write',
                'description' => 'Save a personal knowledge base item (corporate items are manager-only)'],
            ['op' => 'knowledge.search', 'method' => 'GET', 'path' => "$p/knowledge/search", 'side' => 'read',
                'description' => 'Federated product knowledge fallback (sites/catalog/KB); prefer local freesaas-knowledge skill when synced; hits have level + source_url'],
            ['op' => 'knowledge.pack', 'method' => 'GET', 'path' => "$p/knowledge/pack", 'side' => 'read',
                'description' => 'Download managed Knowledge Pack zip (SKILL.md + references + manifest); adapter sync only, not for the LLM'],
            ['op' => 'journal.list', 'method' => 'GET', 'path' => "$p/journal", 'side' => 'read',
                'description' => 'Own work journal, newest first; param limit'],
            ['op' => 'journal.add', 'method' => 'POST', 'path' => "$p/journal", 'side' => 'write',
                'description' => 'Journal entry: entry_type report|help_request|state_note, title, summary_md, cycle_id'],
            ['op' => 'goals.list', 'method' => 'GET', 'path' => "$p/goals", 'side' => 'read',
                'description' => 'Own goals and KPI with current values and constraints'],
            ['op' => 'goals.progress', 'method' => 'POST', 'path' => "$p/goals/{id}/progress", 'side' => 'write',
                'description' => 'Report progress value for a manual goal; param value, note'],
            ['op' => 'approvals.list', 'method' => 'GET', 'path' => "$p/approvals", 'side' => 'read',
                'description' => 'Own approval requests and their decisions; param status'],
            ['op' => 'approvals.request', 'method' => 'POST', 'path' => "$p/approvals", 'side' => 'write',
                'description' => 'Request manager approval before a sensitive action; idempotency_key is required'],
            ['op' => 'tasks.list', 'method' => 'GET', 'path' => "$p/tasks", 'side' => 'read',
                'description' => 'Own open tasks'],
            ['op' => 'tasks.claim', 'method' => 'POST', 'path' => "$p/tasks/claim", 'side' => 'write',
                'description' => 'Take the next task by lease; returns task and lease_id (renew before it expires)'],
            ['op' => 'tasks.renew', 'method' => 'POST', 'path' => "$p/tasks/{id}/renew", 'side' => 'write',
                'description' => 'Extend the lease of a task you hold; param lease_id'],
            ['op' => 'tasks.checkpoint', 'method' => 'POST', 'path' => "$p/tasks/{id}/checkpoint", 'side' => 'write',
                'description' => 'Save task progress; param lease_id, progress_md, external_op start|end'],
            ['op' => 'tasks.complete', 'method' => 'POST', 'path' => "$p/tasks/{id}/complete", 'side' => 'write',
                'description' => 'Complete a task you hold; params lease_id, result_md; optional tool_log (explanatory only — server records isolation); optional usage object'],
            ['op' => 'tasks.usage_report', 'method' => 'POST', 'path' => "$p/tasks/{id}/usage", 'side' => 'write',
                'description' => 'Report token usage for a task attempt (any outcome: completed/error/429/timeout); idempotent'],
            ['op' => 'tasks.release', 'method' => 'POST', 'path' => "$p/tasks/{id}/release", 'side' => 'write',
                'description' => 'Give a task back to the queue; params lease_id, reason, defer_until'],
            ['op' => 'tasks.ask', 'method' => 'POST', 'path' => "$p/tasks/{id}/ask", 'side' => 'write',
                'description' => 'Ask the manager a question; the task waits for an answer; params lease_id, question'],
        ];
    }

    /** Route handler entry point: $op is one of routes()[].op. */
    public static function handle(string $op): void
    {
        $emp = AiEmpOps::selfEmployee();
        $in = AiEmpOps::input();
        $id = (int)(Router::param('id') ?? 0);
        $actor = (int)$emp['USER_ID'];
        $eid = (int)$emp['ID'];
        $src = AiEmpSupport::SOURCE_AGENT;

        switch ($op) {
            case 'context.get':
                self::emit(AiEmpContext::build($emp, [
                    'mode' => (string)($in['mode'] ?? 'brief'),
                    'known_versions' => is_string($in['known_versions'] ?? null)
                        ? AiEmpSupport::decode((string)$in['known_versions']) : ($in['known_versions'] ?? []),
                    'max_bytes' => $in['max_bytes'] ?? 24000,
                ]));
                return;

            case 'heartbeat':
                AiEmpEmployees::touchRuntime($eid, [
                    'label' => $in['label'] ?? '',
                    'agent_name' => $in['agent_name'] ?? '',
                    'agent_version' => $in['agent_version'] ?? '',
                    'meta' => is_array($in['meta'] ?? null) ? $in['meta'] : [],
                ], true);
                self::emit(['ok' => true, 'server_time' => AiEmpSupport::now(), 'status' => $emp['STATUS']]);
                return;

            case 'persona.get':
                self::emit(['ok' => true] + AiEmpPersona::getPersona($emp));
                return;

            case 'persona.update':
                $v = AiEmpPersona::updatePersona($emp, $in, $actor, $src);
                self::emit(['ok' => true, 'version' => $v]);
                return;

            case 'instructions.get':
                self::emit(['ok' => true] + AiEmpPersona::getInstructions($emp));
                return;

            case 'memory.search':
                self::emit(['ok' => true, 'items' => AiEmpMemory::search($eid, [
                    'q' => (string)($in['q'] ?? ''),
                    'types' => self::csv($in['types'] ?? ''),
                    'target_type' => (string)($in['target_type'] ?? ''),
                    'target_id' => (int)($in['target_id'] ?? 0),
                    'limit' => (int)($in['limit'] ?? 20),
                ])]);
                return;

            case 'memory.top':
                self::emit(['ok' => true, 'items' => AiEmpMemory::top($eid, (int)($in['limit'] ?? 10))]);
                return;

            case 'memory.changes':
                self::emit(['ok' => true, 'items' => AiEmpMemory::changes($eid, (int)($in['since'] ?? 0))]);
                return;

            case 'memory.by_entity':
                self::emit(['ok' => true, 'items' => AiEmpMemory::byEntity(
                    $eid, (string)($in['target_type'] ?? ''), (int)($in['target_id'] ?? 0), (int)($in['limit'] ?? 20)
                )]);
                return;

            case 'memory.get':
                $row = AiEmpMemory::find($eid, $id);
                if ($row === null) {
                    throw new AiEmpException('memory_not_found', 404);
                }
                self::emit(['ok' => true, 'item' => $row]);
                return;

            case 'memory.create':
                self::emit(['ok' => true] + AiEmpMemory::create($eid, $in, $actor, $src));
                return;

            case 'memory.update':
                AiEmpMemory::update($eid, $id, $in, $actor, $src);
                self::emit(['ok' => true, 'id' => $id]);
                return;

            case 'memory.archive':
                AiEmpMemory::archive($eid, $id, $actor, $src);
                self::emit(['ok' => true, 'id' => $id]);
                return;

            case 'memory.merge':
                self::emit(['ok' => true] + AiEmpMemory::merge($eid, self::csvInts($in['ids'] ?? []), $in, $actor, $src));
                return;

            case 'skills.search':
                self::emit(['ok' => true, 'items' => AiEmpSkills::search($eid, (string)($in['q'] ?? ''), (int)($in['limit'] ?? 20))]);
                return;

            case 'skills.get':
                $row = AiEmpSkills::get($eid, $id);
                if ($row === null) {
                    throw new AiEmpException('skill_not_found', 404);
                }
                self::emit(['ok' => true, 'item' => $row]);
                return;

            case 'skills.export':
                $row = AiEmpSkills::get($eid, $id);
                if ($row === null) {
                    throw new AiEmpException('skill_not_found', 404);
                }
                self::emit(['ok' => true, 'skill_md' => AiEmpSkills::toSkillMd($row)]);
                return;

            case 'skills.create':
                self::emit(['ok' => true] + AiEmpSkills::create($eid, $in, $actor, $src));
                return;

            case 'skills.update':
                AiEmpSkills::update($eid, $id, $in, $actor, $src);
                self::emit(['ok' => true, 'id' => $id]);
                return;

            case 'skills.import':
                self::emit(['ok' => true] + AiEmpSkills::importSkillMd($eid, (string)($in['skill_md'] ?? ''), $actor, $src));
                return;

            case 'kb.search':
                self::emit(['ok' => true, 'items' => AiEmpKb::search($eid, (string)($in['q'] ?? ''),
                    (string)($in['scope'] ?? ''), (int)($in['limit'] ?? 10))]);
                return;

            case 'kb.get':
                $row = AiEmpKb::find($eid, $id);
                if ($row === null) {
                    throw new AiEmpException('kb_not_found', 404);
                }
                self::emit(['ok' => true, 'item' => $row]);
                return;

            case 'kb.save':
                self::emit(['ok' => true] + AiEmpKb::save($eid, $in, 'personal', $actor, $src, (int)($in['id'] ?? 0)));
                return;

            case 'knowledge.search':
                self::emit(AiEmpKnowledge::search($eid, $in));
                return;

            case 'knowledge.pack':
                $hostId = AiEmpSupport::int($in['host_id'] ?? 0, 0, PHP_INT_MAX, 0);
                if (!empty($in['meta']) || (isset($_GET['meta']) && (string)$_GET['meta'] !== '0')) {
                    self::emit(['ok' => true] + AiEmpKnowledgePack::meta($eid, $hostId));
                    return;
                }
                $zip = AiEmpKnowledgePack::zipPath($eid, $hostId);
                $meta = AiEmpKnowledgePack::meta($eid, $hostId);
                header('Content-Type: application/zip');
                header('Content-Length: ' . (string)filesize($zip));
                header('X-Content-Type-Options: nosniff');
                header('X-Knowledge-Pack-Version: ' . (string)$meta['version']);
                header('X-Knowledge-Pack-Sha256: ' . (string)$meta['sha256']);
                header('Content-Disposition: attachment; filename="freesaas-knowledge-' . $eid . '.zip"');
                readfile($zip);
                exit;

            case 'journal.list':
                self::emit(['ok' => true, 'items' => AiEmpJournal::list($eid, (int)($in['limit'] ?? 30))]);
                return;

            case 'journal.add':
                $type = (string)($in['entry_type'] ?? 'report');
                if (!in_array($type, ['report', 'help_request', 'state_note'], true)) {
                    throw new AiEmpException('entry_type_invalid', 400);
                }
                AiEmpSecretGuard::assertClean([(string)($in['title'] ?? ''), (string)($in['summary_md'] ?? '')]);
                $jid = AiEmpJournal::add($eid, $type, AiEmpSupport::str($in['title'] ?? '', 255),
                    AiEmpSupport::str($in['summary_md'] ?? '', 0), AiEmpSupport::str($in['cycle_id'] ?? '', 64), 0, 0,
                    (string)$emp['RUNTIME_LABEL']);
                if ($type === 'help_request') {
                    EventBus::emit('ai_employees.help_requested', [
                        'employee_id' => $eid,
                        'task_id' => 0,
                        'reason' => 'journal',
                        'title' => AiEmpSupport::str($in['title'] ?? '', 255),
                        'question' => AiEmpSupport::str($in['summary_md'] ?? '', 500),
                    ]);
                }
                self::emit(['ok' => true, 'id' => $jid]);
                return;

            case 'goals.list':
                self::emit(['ok' => true, 'items' => AiEmpGoals::activeFor($eid, 50)]);
                return;

            case 'goals.progress':
                AiEmpGoals::setProgress($eid, $id, (float)($in['value'] ?? 0), AiEmpSupport::str($in['note'] ?? '', 500));
                self::emit(['ok' => true, 'id' => $id]);
                return;

            case 'approvals.list':
                self::emit(['ok' => true, 'items' => AiEmpApprovals::list($eid, (string)($in['status'] ?? ''))]);
                return;

            case 'approvals.request':
                self::emit(['ok' => true] + AiEmpApprovals::request($emp, $in));
                return;

            case 'tasks.list':
                self::emit(['ok' => true, 'items' => AiEmpTasks::openForEmployee($eid, 50)]);
                return;

            case 'tasks.claim':
                $task = AiEmpTasks::claim($emp, (string)$emp['RUNTIME_LABEL'], AiEmpSupport::int($in['ttl'] ?? 0, 60, 86400, AiEmpTasks::LEASE_TTL));
                self::emit(['ok' => true, 'task' => $task]);
                return;

            case 'tasks.renew':
                $until = AiEmpTasks::renew($emp, $id, (string)($in['lease_id'] ?? ''));
                self::emit(['ok' => true, 'lease_expires_at' => $until]);
                return;

            case 'tasks.checkpoint':
                AiEmpTasks::checkpoint($emp, $id, (string)($in['lease_id'] ?? ''), (string)($in['progress_md'] ?? ''),
                    (string)($in['external_op'] ?? ''));
                self::emit(['ok' => true, 'id' => $id]);
                return;

            case 'tasks.complete':
                AiEmpTasks::complete(
                    $emp,
                    $id,
                    (string)($in['lease_id'] ?? ''),
                    (string)($in['result_md'] ?? ''),
                    $in['tool_log'] ?? $in['tool_log_json'] ?? null
                );
                $usageOut = null;
                if (is_array($in['usage'] ?? null)) {
                    $u = $in['usage'];
                    if (!isset($u['outcome']) || (string)$u['outcome'] === '') {
                        $u['outcome'] = 'completed';
                    }
                    $usageOut = AiEmpUsage::report($emp, $id, $u);
                }
                self::emit(['ok' => true, 'id' => $id, 'status' => 'done', 'usage' => $usageOut]);
                return;

            case 'tasks.usage_report':
                $payload = is_array($in['usage'] ?? null) ? $in['usage'] : $in;
                $usageOut = AiEmpUsage::report($emp, $id, is_array($payload) ? $payload : []);
                self::emit(['ok' => true, 'id' => $id] + $usageOut);
                return;

            case 'tasks.release':
                AiEmpTasks::release($emp, $id, (string)($in['lease_id'] ?? ''), (string)($in['reason'] ?? ''),
                    (int)($in['defer_until'] ?? 0));
                self::emit(['ok' => true, 'id' => $id]);
                return;

            case 'tasks.ask':
                AiEmpTasks::askManager($emp, $id, (string)($in['lease_id'] ?? ''), (string)($in['question'] ?? ''));
                self::emit(['ok' => true, 'id' => $id, 'status' => 'waiting_event']);
                return;
        }
        throw new AiEmpException('unknown_operation', 404);
    }

    /**
     * Single response point: DB rows keep UPPER_CASE column names internally, the agent contract is
     * lower_case (same as context.get): items[], item, task, approval.
     *
     * @param array<string,mixed> $payload
     */
    private static function emit(array $payload, int $http = 200): void
    {
        foreach (['items'] as $k) {
            if (isset($payload[$k]) && is_array($payload[$k])) {
                $payload[$k] = array_map([self::class, 'lowerKeys'], $payload[$k]);
            }
        }
        foreach (['item', 'task', 'approval'] as $k) {
            if (isset($payload[$k]) && is_array($payload[$k])) {
                $payload[$k] = self::lowerKeys($payload[$k]);
            }
        }
        AgentHttp::emit($payload, $http);
    }

    /** @param mixed $row @return mixed */
    private static function lowerKeys($row)
    {
        if (!is_array($row)) {
            return $row;
        }
        $out = [];
        foreach ($row as $key => $val) {
            $out[is_string($key) && preg_match('/^[A-Z][A-Z0-9_]*$/', $key) === 1 ? strtolower($key) : $key] = $val;
        }
        return $out;
    }

    /** @return list<string> */
    public static function csv($v): array
    {
        if (is_array($v)) {
            return array_values(array_filter(array_map('strval', $v), 'strlen'));
        }
        return array_values(array_filter(array_map('trim', explode(',', (string)$v)), 'strlen'));
    }

    /** @return list<int> */
    public static function csvInts($v): array
    {
        $items = is_array($v) ? $v : explode(',', (string)$v);
        return array_values(array_filter(array_map('intval', $items), static fn (int $n): bool => $n > 0));
    }
}
