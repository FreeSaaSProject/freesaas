<?php
declare(strict_types=1);

/**
 * Bearer integration for employee runtime tokens (fsae_*).
 * Plugs into llm's BearerAuth through EventBus hooks; OAuth tokens never reach this code path.
 *
 * The resulting context carries `employee_id` and `token_id`. Employee self-operations derive the
 * acting employee ONLY from this context, never from a request argument (no cross-employee access).
 */
final class AiEmpBearer
{
    /** @param mixed $payload @return mixed */
    public static function onResolve($payload)
    {
        if (!is_array($payload)) {
            return $payload;
        }
        $plain = (string)($payload['token'] ?? '');
        if ($plain === '' || !str_starts_with($plain, AiEmpTokens::PREFIX)) {
            return $payload;
        }
        try {
            $tok = AiEmpTokens::findActive($plain);
            if ($tok === null) {
                return $payload;
            }
            $emp = AiEmpEmployees::find((int)$tok['EMPLOYEE_ID']);
            if ($emp === null) {
                return $payload;
            }
            $ctx = [
                'user_id' => (int)$emp['USER_ID'],
                'client_id' => AiEmpTokens::CLIENT_PREFIX . (string)$emp['UID'],
                'scope' => (string)$tok['SCOPES'],
                'employee_id' => (int)$emp['ID'],
                'token_id' => (int)$tok['ID'],
            ];
            $qa = AiEmpTokens::qaBinding($tok);
            if ($qa['qa_session_id'] > 0) {
                $ctx['qa_session_id'] = $qa['qa_session_id'];
                $ctx['qa_task_id'] = $qa['qa_task_id'];
                $ctx['qa_attempt_id'] = $qa['qa_attempt_id'];
                $ctx['qa_series_id'] = $qa['qa_series_id'];
            }
            $payload['ctx'] = $ctx;
        } catch (Throwable $e) {
            // Tables not installed yet: treat as unknown token.
            return $payload;
        }
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onValidate($payload)
    {
        if (!is_array($payload)) {
            return $payload;
        }
        $ctx = $payload['ctx'] ?? null;
        if (!is_array($ctx) || empty($ctx['employee_id'])) {
            return $payload;
        }
        $deny = static function (array $p, string $code): array {
            $p['error'] = $code;
            return $p;
        };
        if (!AiEmpTokens::isActiveById((int)$ctx['token_id'])) {
            return $deny($payload, 'token_revoked');
        }
        $emp = AiEmpEmployees::find((int)$ctx['employee_id']);
        if ($emp === null) {
            return $deny($payload, 'employee_not_found');
        }
        if (in_array((string)$emp['STATUS'], AiEmpSupport::BLOCKED_STATUSES, true)) {
            // Plan rule: paused/disabled/archived blocks every operation on behalf of the employee.
            return $deny($payload, 'employee_' . (string)$emp['STATUS']);
        }
        if ((string)($emp['user_enabled'] ?? '0') !== '1') {
            return $deny($payload, 'user_disabled');
        }
        // Runtime identity must never gain SUPERADMIN_ACCESS after the card was created.
        if (AiEmpEmployees::hasSuperadminStatus([
            'ID_STATUS' => $emp['user_status_id'] ?? 0,
            'ID_STATUS2' => $emp['user_status2_id'] ?? 0,
        ])) {
            return $deny($payload, 'superadmin_role_forbidden');
        }
        AiEmpTokens::touch((int)$ctx['token_id'], (string)($_SERVER['REMOTE_ADDR'] ?? ''));
        AiEmpEmployees::touchRuntime((int)$emp['ID'], [], true);
        if (class_exists(AiEmpQaContext::class, false) && (int)($ctx['qa_session_id'] ?? 0) > 0) {
            AiEmpQaContext::bindFromBearer($ctx);
        }
        return $payload;
    }

    /** Employee-specific line appended to MCP server instructions. @param mixed $payload @return mixed */
    public static function onMcpInstructions($payload)
    {
        if (!is_array($payload)) {
            return $payload;
        }
        $ctx = $payload['ctx'] ?? null;
        if (!is_array($ctx) || empty($ctx['employee_id'])) {
            return $payload;
        }
        $emp = AiEmpEmployees::find((int)$ctx['employee_id']);
        if ($emp === null) {
            return $payload;
        }
        $name = (string)($emp['user_name'] ?? '');
        $payload['text'] = trim((string)($payload['text'] ?? '') . ' '
            . t('ai_employees.mcp.instructions', ['name' => $name]));
        return $payload;
    }

    /** Acting employee of the current bearer request, or null (session users are never employees here). */
    public static function currentEmployeeId(): int
    {
        $ctx = BearerAuth::current();
        return is_array($ctx) ? (int)($ctx['employee_id'] ?? 0) : 0;
    }

    /** QA session bound to the current scoped runtime token (0 = production / unbound). */
    public static function currentQaSessionId(): int
    {
        $ctx = BearerAuth::current();
        return is_array($ctx) ? (int)($ctx['qa_session_id'] ?? 0) : 0;
    }
}
