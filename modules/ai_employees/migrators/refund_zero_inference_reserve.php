<?php
declare(strict_types=1);

/**
 * Refund QA series/session spend that charged the full attempt reserve when Hermes
 * crashed with zero inference and no cost_usd (pre-0.4.25 settle bug).
 *
 * @return array{ok:bool,scanned:int,refunded_rows:int,refunded_usd:float,message:string}
 */
return static function (): array {
    if (!Database::tableExists('base_ai_emp_task_usage') || !Database::tableExists('base_ai_emp_qa_sessions')) {
        return [
            'ok' => true,
            'scanned' => 0,
            'refunded_rows' => 0,
            'refunded_usd' => 0.0,
            'message' => 'tables missing — skip',
        ];
    }
    $costClause = Database::columnExists('base_ai_emp_task_usage', 'COST_USD')
        ? 'AND (COST_USD IS NULL OR COST_USD = 0)'
        : '';
    $sql = "SELECT ID FROM base_ai_emp_task_usage
            WHERE COALESCE(API_CALLS, 0) = 0
              AND COALESCE(INPUT_TOKENS, 0) = 0
              AND COALESCE(OUTPUT_TOKENS, 0) = 0
              AND COALESCE(CACHE_READ_TOKENS, 0) = 0
              AND COALESCE(CACHE_WRITE_TOKENS, 0) = 0
              AND COALESCE(REASONING_TOKENS, 0) = 0
              $costClause
            ORDER BY ID ASC";
    $ids = [];
    foreach (Database::pdo()->query($sql)->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) {
        $ids[] = (int)$id;
    }
    $rows = 0;
    $usd = 0.0;
    foreach ($ids as $id) {
        $r = AiEmpQaBudget::refundZeroInferenceCharge($id);
        if (!empty($r['ok']) && (float)($r['refunded'] ?? 0) > 0) {
            $rows++;
            $usd += (float)$r['refunded'];
        }
    }
    return [
        'ok' => true,
        'scanned' => count($ids),
        'refunded_rows' => $rows,
        'refunded_usd' => round($usd, 6),
        'message' => 'scanned=' . count($ids) . ' refunded_rows=' . $rows . ' usd=' . round($usd, 6),
    ];
};
