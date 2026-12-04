<?php
declare(strict_types=1);

require_once base_path('modules/crm/lib/CrmCommunicationsRepository.php');

try {
    $clientId = (int)($_GET['client_id'] ?? 0);
    if ($clientId < 1) {
        AgentHttp::error('client_id_required', 400);
        return;
    }
    AgentHttp::emit(['ok' => true] + CrmCommunicationsRepository::checkContact($clientId, $_GET));
} catch (Throwable $e) {
    AgentHttp::rethrowIfCapture($e);
    AgentHttp::error($e->getMessage(), 400);
}
