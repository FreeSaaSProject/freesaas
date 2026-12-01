<?php
declare(strict_types=1);

require_once base_path('modules/crm/lib/CrmCommunicationsRepository.php');

try {
    $res = CrmCommunicationsRepository::list([
        'deal_id' => (int)($_GET['deal_id'] ?? 0),
        'company_id' => (int)($_GET['company_id'] ?? 0),
        'client_id' => (int)($_GET['client_id'] ?? 0),
        'limit' => (int)($_GET['limit'] ?? 50),
        'offset' => (int)($_GET['offset'] ?? 0),
    ]);
    AgentHttp::emit(['ok' => true] + $res);
} catch (Throwable $e) {
    AgentHttp::rethrowIfCapture($e);
    AgentHttp::error($e->getMessage(), 400);
}
