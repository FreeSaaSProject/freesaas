<?php
declare(strict_types=1);

/** Shared plumbing for ai_employees agent operations (JSON via AgentHttp, errors with machine codes). */
final class AiEmpOps
{
    /** Run an operation body; domain errors become AgentHttp JSON with error_code. */
    public static function run(callable $fn): void
    {
        try {
            $fn();
        } catch (AgentHttpCaptureSignal $e) {
            // In-process dispatch: the captured payload must travel up untouched.
            throw $e;
        } catch (AiEmpException $e) {
            AgentHttp::error($e->codeName, $e->http, ['error_code' => $e->codeName]);
        } catch (Throwable $e) {
            error_log('[ai_employees] ' . $e->getMessage());
            AgentHttp::error('internal_error', 500, ['error_code' => 'internal_error']);
        }
    }

    /**
     * The acting employee of a runtime request. Only bearer tokens bound to a card qualify;
     * a human session never acts as an employee through self-operations.
     *
     * @return array<string,mixed>
     */
    public static function selfEmployee(): array
    {
        $id = AiEmpBearer::currentEmployeeId();
        if ($id < 1) {
            throw new AiEmpException('employee_token_required', 403);
        }
        $emp = AiEmpEmployees::find($id);
        if ($emp === null) {
            throw new AiEmpException('not_found', 404);
        }
        self::assertNotBlocked($emp);
        return $emp;
    }

    /** @param array<string,mixed> $emp */
    public static function assertNotBlocked(array $emp): void
    {
        if (in_array((string)$emp['STATUS'], AiEmpSupport::BLOCKED_STATUSES, true)) {
            throw new AiEmpException('employee_' . (string)$emp['STATUS'], 423);
        }
    }

    /** Manager-side writes (card, persona, approvals decisions, KB corporate). */
    public static function requireManage(): void
    {
        if (!Auth::can('ai_employees.manage')) {
            throw new AiEmpException('forbidden', 403);
        }
    }

    public static function actorUserId(): int
    {
        return (int)Auth::userId();
    }

    /**
     * Source of a change for revisions: runtime calls are agent_mcp, UI calls are manager_ui.
     */
    public static function source(): string
    {
        return AiEmpBearer::currentEmployeeId() > 0 ? AiEmpSupport::SOURCE_AGENT : AiEmpSupport::SOURCE_MANAGER;
    }

    /** Parameter bag (query + JSON body). @return array<string,mixed> */
    public static function input(): array
    {
        return AiEmpSupport::input();
    }
}
