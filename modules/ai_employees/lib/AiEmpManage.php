<?php
declare(strict_types=1);

/**
 * Manager actions on one employee card (POST /ai-employees/{id}, field `action`).
 * Every action runs as the manager session user; the employee id comes from the card URL.
 */
final class AiEmpManage
{
    public const ACTIONS = [
        'card', 'persona', 'persona_disclose', 'instructions', 'rollback', 'status', 'emergency_stop',
        'token_issue', 'token_revoke', 'approval_decide', 'goal_save', 'memory_lock', 'memory_archive',
        'skill_import', 'skill_lock', 'kb_save', 'kb_bind', 'task_create', 'task_answer', 'task_resolve',
        'preset_apply', 'task_cancel', 'chat_send', 'knowledge_pack_rebuild',
        'manager_add', 'manager_remove', 'recommend', 'edge_provision',
    ];

    /**
     * @param array<string,mixed> $in
     * @return array<string,mixed> extra data for the response (e.g. one-time token)
     */
    public static function handle(int $employeeId, string $action, array $in): array
    {
        AiEmpOps::requireManage();
        if (!in_array($action, self::ACTIONS, true)) {
            throw new AiEmpException('action_invalid', 400);
        }
        $emp = AiEmpEmployees::find($employeeId);
        if ($emp === null) {
            throw new AiEmpException('not_found', 404);
        }
        $actor = AiEmpOps::actorUserId();
        $src = AiEmpSupport::SOURCE_MANAGER;

        // Server-enforced Dry Run guard for digital managers: intercept any mutating action on a subordinate.
        $actorEmp = $actor > 0 ? AiEmpEmployees::findByUserId($actor) : null;
        if ($actorEmp !== null) {
            $actorEmpId = (int)($actorEmp['ID'] ?? 0);
            $link = AiEmpHierarchy::findDigitalLink($employeeId, $actorEmpId);
            if ($link !== null && !empty($link['dry_run'])) {
                $kindMap = [
                    'approval_decide' => 'approval',
                    'task_create' => 'task_create',
                    'instructions' => 'instruction_change',
                    'persona' => 'instruction_change',
                    'task_cancel' => 'error_triage',
                    'task_resolve' => 'error_triage',
                    'recommend' => (string)($in['kind'] ?? 'other'),
                ];
                $entityType = '';
                $entityId = 0;
                if ($action === 'approval_decide') {
                    $entityType = 'approval';
                    $entityId = (int)($in['approval_id'] ?? 0);
                } elseif (in_array($action, ['task_cancel', 'task_resolve', 'task_answer'], true)) {
                    $entityType = 'task';
                    $entityId = (int)($in['task_id'] ?? 0);
                } elseif ($action === 'recommend') {
                    $entityType = (string)($in['entity_type'] ?? '');
                    $entityId = (int)($in['entity_id'] ?? 0);
                }
                $recId = AiEmpRecommendations::record($actorEmpId, $employeeId, [
                    'kind' => $kindMap[$action] ?? 'other',
                    'entity_type' => $entityType,
                    'entity_id' => $entityId,
                    'proposed_action' => $action === 'recommend' ? (string)($in['proposed_action'] ?? 'recommend') : $action,
                    'payload' => $in,
                    'rationale_md' => (string)($in['rationale_md'] ?? $in['note'] ?? $in['reason'] ?? ''),
                ]);
                return [
                    'dry_run' => true,
                    'intercepted_action' => $action,
                    'recommendation_id' => $recId,
                ];
            }
        }

        switch ($action) {
            case 'card':
                AiEmpEmployees::updateCard($employeeId, $in, $actor);
                return [];

            case 'persona':
                AiEmpPersona::updatePersona($emp, $in, $actor, $src);
                return [];

            case 'persona_disclose':
                AiEmpPersona::setDisclosure($emp, AiEmpSupport::bool($in['disclose'] ?? false), $actor);
                return [];

            case 'instructions':
                AiEmpPersona::updateInstructions($emp, $in, $actor);
                return [];

            case 'rollback':
                AiEmpPersona::rollback($emp, (string)($in['kind'] ?? ''), (int)($in['version'] ?? 0), $actor);
                return [];

            case 'status':
                $status = (string)($in['status'] ?? '');
                AiEmpEmployees::setStatus($employeeId, $status, $actor, AiEmpSupport::str($in['note'] ?? '', 255));
                return [];

            case 'emergency_stop':
                AiEmpEmployees::emergencyStop($employeeId, $actor);
                return [];

            case 'token_issue':
                $issued = AiEmpTokens::issue($employeeId, (int)$emp['USER_ID'],
                    AiEmpSupport::str($in['label'] ?? 'runtime', 191),
                    AiEmpSupport::int($in['days'] ?? 180, 1, 3650, 180),
                    (string)($in['scopes'] ?? ''), $actor);
                return ['new_token' => $issued];

            case 'token_revoke':
                AiEmpTokens::revoke($employeeId, AiEmpSupport::int($in['token_id'] ?? 0, 0, PHP_INT_MAX, 0), $actor);
                return [];

            case 'approval_decide':
                AiEmpApprovals::decide(AiEmpSupport::int($in['approval_id'] ?? 0, 0, PHP_INT_MAX, 0),
                    (string)($in['decision'] ?? ''), AiEmpSupport::str($in['note'] ?? '', 500), $actor, $employeeId);
                return [];

            case 'goal_save':
                AiEmpGoals::save($employeeId, $in, AiEmpSupport::int($in['goal_id'] ?? 0, 0, PHP_INT_MAX, 0));
                return [];

            case 'memory_lock':
                AiEmpMemory::setLocked($employeeId, AiEmpSupport::int($in['memory_id'] ?? 0, 0, PHP_INT_MAX, 0),
                    AiEmpSupport::bool($in['locked'] ?? false));
                return [];

            case 'memory_archive':
                AiEmpMemory::archive($employeeId, AiEmpSupport::int($in['memory_id'] ?? 0, 0, PHP_INT_MAX, 0), $actor, $src);
                return [];

            case 'skill_import':
                $shared = AiEmpSupport::bool($in['shared'] ?? false);
                AiEmpSkills::importSkillMd($employeeId, (string)($in['skill_md'] ?? ''), $actor, $src, $shared);
                return [];

            case 'skill_lock':
                AiEmpSkills::setLocked($employeeId, AiEmpSupport::int($in['skill_id'] ?? 0, 0, PHP_INT_MAX, 0),
                    AiEmpSupport::bool($in['locked'] ?? false));
                return [];

            case 'kb_save':
                $scope = (string)($in['scope'] ?? 'personal') === 'corporate' ? 'corporate' : 'personal';
                AiEmpKb::save($employeeId, $in, $scope, $actor, $src, AiEmpSupport::int($in['kb_id'] ?? 0, 0, PHP_INT_MAX, 0));
                return [];

            case 'kb_bind':
                AiEmpKb::setBinding(AiEmpSupport::int($in['kb_id'] ?? 0, 0, PHP_INT_MAX, 0), $employeeId,
                    AiEmpSupport::bool($in['bound'] ?? true));
                return [];

            case 'task_create':
                AiEmpTasks::create($emp, $in, $actor);
                return [];

            case 'task_answer':
                AiEmpTasks::answer($employeeId, AiEmpSupport::int($in['task_id'] ?? 0, 0, PHP_INT_MAX, 0),
                    AiEmpSupport::str($in['answer'] ?? '', 500), $actor);
                return [];

            case 'task_resolve':
                AiEmpTasks::resolveUncertain($employeeId, AiEmpSupport::int($in['task_id'] ?? 0, 0, PHP_INT_MAX, 0),
                    (string)($in['resolution'] ?? ''), $actor);
                return [];

            case 'task_cancel':
                AiEmpTasks::cancel($employeeId, AiEmpSupport::int($in['task_id'] ?? 0, 0, PHP_INT_MAX, 0),
                    AiEmpSupport::str($in['reason'] ?? '', 255), $actor);
                return [];

            case 'chat_send':
                $sent = AiEmpTasks::createChat($emp, $actor, (string)($in['text'] ?? ''));
                return ['task_id' => $sent['task_id']];

            case 'preset_apply':
                AiEmpPresets::apply($employeeId, (string)($in['preset'] ?? ''), $actor);
                return [];

            case 'knowledge_pack_rebuild':
                return ['knowledge_pack' => AiEmpKnowledgePack::rebuild($employeeId, AiEmpSupport::int($in['host_id'] ?? 0, 0, PHP_INT_MAX, 0))];

            case 'manager_add':
                return ['manager' => AiEmpHierarchy::addManager($employeeId, $in, $actor)];

            case 'manager_remove':
                return ['removed' => AiEmpHierarchy::removeManager($employeeId, AiEmpSupport::int($in['link_id'] ?? 0, 0, PHP_INT_MAX, 0), $actor)];

            case 'recommend':
                $recId = AiEmpRecommendations::record(
                    AiEmpSupport::int($in['manager_employee_id'] ?? 0, 0, PHP_INT_MAX, 0),
                    $employeeId,
                    $in
                );
                return ['recommendation_id' => $recId];

            case 'edge_provision':
                return AiEmpProvision::provision(
                    $employeeId,
                    AiEmpSupport::int($in['host_id'] ?? 0, 0, PHP_INT_MAX, 0),
                    $actor,
                    [
                        'rotate_token' => !empty($in['rotate_token']),
                        'token_days' => AiEmpSupport::int($in['token_days'] ?? 365, 1, 3650, 365),
                        'mcp_server' => (string)($in['mcp_server'] ?? ''),
                    ]
                );
        }
        return [];
    }
}
