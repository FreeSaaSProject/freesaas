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
    // Stop-list and frequency refusals are business outcomes, not server errors.
    $code = in_array($e->getMessage(), ['opt_out', 'contact_limit'], true) ? 409 : 400;
    AgentHttp::error($e->getMessage(), $code, ['error_code' => $e->getMessage()]);
}
