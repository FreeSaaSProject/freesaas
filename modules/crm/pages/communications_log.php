<?php
declare(strict_types=1);

require_once base_path('modules/crm/lib/CrmCommunicationsRepository.php');

try {
    $res = CrmCommunicationsRepository::log($_POST, Auth::userId());
    AgentHttp::emit(['ok' => true, 'saved' => true] + $res);
} catch (CrmQaDryRunException $e) {
    AgentHttp::emit($e->payload);
} catch (Throwable $e) {
    AgentHttp::rethrowIfCapture($e);
    // Stop-list refusals (initiative outbound only) are business outcomes, not server errors.
    // contact_limit is never raised from log — frequency gating is checkContact only.
    $code = $e->getMessage() === 'opt_out' ? 409 : 400;
    AgentHttp::error($e->getMessage(), $code, ['error_code' => $e->getMessage()]);
}
