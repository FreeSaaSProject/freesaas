<?php
declare(strict_types=1);

RenovatioJobsAuth::assertToken();

$limit = max(1, min(100, (int)($_POST['limit'] ?? $_GET['limit'] ?? 25)));
$report = RenovatioOutboxPusher::flush($limit);

AgentHttp::emit([
    'ok' => !empty($report['ok']),
    'report' => $report,
    'pending' => RenovatioOutboxRepository::pendingCount(),
]);
