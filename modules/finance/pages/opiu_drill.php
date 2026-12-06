<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
if (!$wantsJson && ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'XMLHttpRequest') {
    // Allow fetch without Accept json when XHR header set; otherwise require JSON.
}

$mode = (string)($_GET['mode'] ?? 'cash');
if ($mode !== 'accrual') {
    $mode = 'cash';
}
$lineKey = trim((string)($_GET['line'] ?? 'revenue'));
$from = (int)($_GET['from'] ?? 0);
$to = (int)($_GET['to'] ?? 0);
$branchId = (int)($_GET['branch_id'] ?? 0);

if ($from < 1 || $to <= $from) {
    AgentHttp::error(t('finance.opiu.drill.err_range'), 400);
}

$items = OpiuEngine::drill($mode, $lineKey, $from, $to, $branchId);
$sum = 0.0;
foreach ($items as $it) {
    $sum += (float)($it['summ'] ?? 0);
}

AgentHttp::emit([
    'ok' => true,
    'mode' => $mode,
    'line' => $lineKey,
    'from' => $from,
    'to' => $to,
    'branch_id' => $branchId,
    'count' => count($items),
    'sum' => round($sum, 2),
    'items' => $items,
]);
