<?php
declare(strict_types=1);

MedeskJobsAuth::assertToken();

$limit = max(1, min(100, (int)($_POST['limit'] ?? $_GET['limit'] ?? 25)));
$report = MedeskOutboxPusher::flush($limit);

AgentHttp::emit([
    'ok' => !empty($report['ok']),
    'report' => $report,
    'pending' => MedeskOutboxRepository::pendingCount(),
]);
