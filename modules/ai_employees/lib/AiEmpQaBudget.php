<?php
declare(strict_types=1);

/**
 * Series / session USD budget for QA comparative runs.
 * Reserve on send; settle on usage_report (incl. failed attempts).
 */
final class AiEmpQaBudget
{
    /**
     * @return array{reserve_usd:float,series_id:int,session_id:int}
     */
    public static function reserveForSend(array $session): array
    {
        $sessionId = (int)$session['ID'];
        $seriesId = (int)($session['SERIES_ID'] ?? 0);
        $meta = AiEmpSupport::decode((string)($session['META_JSON'] ?? ''));
        $sessionBudget = isset($meta['budget_usd']) ? (float)$meta['budget_usd'] : 0.0;
        $sessionSpent = isset($meta['spent_usd']) ? (float)$meta['spent_usd'] : 0.0;
        $sessionReserved = isset($meta['reserved_usd']) ? (float)$meta['reserved_usd'] : 0.0;

        $reserve = AiEmpConfig::perCallReserveUsd();
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            if ($seriesId > 0 && Database::tableExists('base_ai_emp_qa_series')) {
                $st = $pdo->prepare(
                    'SELECT ID, STATUS, BUDGET_USD, SPENT_USD, RESERVED_USD FROM base_ai_emp_qa_series WHERE ID = ? FOR UPDATE'
                );
                $st->execute([$seriesId]);
                $series = $st->fetch(PDO::FETCH_ASSOC);
                if (!is_array($series) || (string)$series['STATUS'] !== 'open') {
                    throw new AiEmpException('qa_series_closed', 409);
                }
                $budget = (float)$series['BUDGET_USD'];
                $spent = (float)$series['SPENT_USD'];
                $reserved = (float)$series['RESERVED_USD'];
                $available = $budget - $spent - $reserved;
                if ($available <= 0.000001) {
                    throw new AiEmpException('budget_exhausted', 402);
                }
                $reserve = min($reserve, $available);
                if ($sessionBudget > 0) {
                    $sessAvail = $sessionBudget - $sessionSpent - $sessionReserved;
                    if ($sessAvail <= 0.000001) {
                        throw new AiEmpException('budget_exhausted', 402);
                    }
                    $reserve = min($reserve, $sessAvail);
                }
                if ($reserve <= 0) {
                    throw new AiEmpException('budget_exhausted', 402);
                }
                $pdo->prepare(
                    'UPDATE base_ai_emp_qa_series SET RESERVED_USD = RESERVED_USD + ? WHERE ID = ?'
                )->execute([$reserve, $seriesId]);
            } elseif ($sessionBudget > 0) {
                $sessAvail = $sessionBudget - $sessionSpent - $sessionReserved;
                if ($sessAvail <= 0.000001) {
                    throw new AiEmpException('budget_exhausted', 402);
                }
                $reserve = min($reserve, $sessAvail);
            } else {
                $reserve = 0.0;
            }

            if ($reserve > 0 || $sessionBudget > 0) {
                $meta['reserved_usd'] = round($sessionReserved + $reserve, 6);
                $meta['budget_usd'] = $sessionBudget;
                $meta['spent_usd'] = $sessionSpent;
                $pdo->prepare('UPDATE base_ai_emp_qa_sessions SET META_JSON = ? WHERE ID = ?')
                    ->execute([AiEmpSupport::json($meta), $sessionId]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return ['reserve_usd' => $reserve, 'series_id' => $seriesId, 'session_id' => $sessionId];
    }

    /**
     * Release reserved budget when a QA task finishes without a usage row (edge report failed).
     */
    public static function releaseReserveForTask(int $taskId, float $reserveHint = 0.0): void
    {
        // Synthetic settled key so complete + later usage_report do not double-release.
        self::settleFromUsage($taskId, 0, null, $reserveHint, 'complete_release:' . $taskId);
    }

    /**
     * Undo a settle that charged the attempt reserve because cost_usd was missing on a
     * zero-inference crash (pre-0.4.25). Idempotent via settled_usage_ids refund key.
     *
     * @return array{ok:bool,refunded:float,session_id:int,reason?:string}
     */
    public static function refundZeroInferenceCharge(int $usageRowId): array
    {
        if ($usageRowId < 1 || !Database::tableExists('base_ai_emp_task_usage')) {
            return ['ok' => false, 'refunded' => 0.0, 'session_id' => 0, 'reason' => 'bad_usage'];
        }
        $st = Database::pdo()->prepare('SELECT * FROM base_ai_emp_task_usage WHERE ID = ? LIMIT 1');
        $st->execute([$usageRowId]);
        $usage = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($usage)) {
            return ['ok' => false, 'refunded' => 0.0, 'session_id' => 0, 'reason' => 'missing'];
        }
        $api = (int)($usage['API_CALLS'] ?? 0);
        $tokens = (int)($usage['INPUT_TOKENS'] ?? 0)
            + (int)($usage['OUTPUT_TOKENS'] ?? 0)
            + (int)($usage['CACHE_READ_TOKENS'] ?? 0)
            + (int)($usage['CACHE_WRITE_TOKENS'] ?? 0)
            + (int)($usage['REASONING_TOKENS'] ?? 0);
        $costRaw = $usage['COST_USD'] ?? null;
        $hasCost = $costRaw !== null && $costRaw !== '';
        $cost = $hasCost ? (float)$costRaw : null;
        if ($api > 0 || $tokens > 0 || ($cost !== null && $cost > 0.0000001)) {
            return ['ok' => true, 'refunded' => 0.0, 'session_id' => 0, 'reason' => 'real_spend'];
        }
        $taskId = (int)($usage['TASK_ID'] ?? 0);
        $sessionId = self::sessionIdForTask($taskId);
        if ($sessionId < 1) {
            return ['ok' => false, 'refunded' => 0.0, 'session_id' => 0, 'reason' => 'no_session'];
        }
        $settleKey = 'usage:' . $usageRowId;
        $refundKey = 'refund_zero_inf:' . $usageRowId;
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $st = $pdo->prepare('SELECT * FROM base_ai_emp_qa_sessions WHERE ID = ? FOR UPDATE');
            $st->execute([$sessionId]);
            $session = $st->fetch(PDO::FETCH_ASSOC);
            if (!is_array($session)) {
                $pdo->commit();
                return ['ok' => false, 'refunded' => 0.0, 'session_id' => $sessionId, 'reason' => 'session_gone'];
            }
            $meta = AiEmpSupport::decode((string)($session['META_JSON'] ?? ''));
            $settled = is_array($meta['settled_usage_ids'] ?? null) ? $meta['settled_usage_ids'] : [];
            if (in_array($refundKey, $settled, true)) {
                $pdo->commit();
                return ['ok' => true, 'refunded' => 0.0, 'session_id' => $sessionId, 'reason' => 'already'];
            }
            if (!in_array($settleKey, $settled, true) && !in_array($usageRowId, $settled, true)) {
                $pdo->commit();
                return ['ok' => true, 'refunded' => 0.0, 'session_id' => $sessionId, 'reason' => 'not_settled'];
            }
            $spent = (float)($meta['spent_usd'] ?? 0);
            if ($spent <= 0.0000001) {
                $settled[] = $refundKey;
                $meta['settled_usage_ids'] = $settled;
                $pdo->prepare('UPDATE base_ai_emp_qa_sessions SET META_JSON = ? WHERE ID = ?')
                    ->execute([AiEmpSupport::json($meta), $sessionId]);
                $pdo->commit();
                return ['ok' => true, 'refunded' => 0.0, 'session_id' => $sessionId, 'reason' => 'spent_zero'];
            }
            // Pre-fix charged the released reserve (per-call default, or the send hold).
            $refund = min($spent, AiEmpConfig::perCallReserveUsd());
            // Session 12 held $0.25 before the default was $0.15 — refund the whole false spend
            // when this usage is the only settle that contributed.
            $otherSettles = 0;
            foreach ($settled as $k) {
                $ks = (string)$k;
                if ($ks === $settleKey || $ks === (string)$usageRowId || str_starts_with($ks, 'refund_')) {
                    continue;
                }
                if (str_starts_with($ks, 'usage:') || ctype_digit($ks)) {
                    $otherSettles++;
                }
            }
            if ($otherSettles === 0) {
                $refund = $spent;
            }
            $meta['spent_usd'] = max(0.0, round($spent - $refund, 6));
            $settled[] = $refundKey;
            if (count($settled) > 200) {
                $settled = array_slice($settled, -200);
            }
            $meta['settled_usage_ids'] = $settled;
            $pdo->prepare('UPDATE base_ai_emp_qa_sessions SET META_JSON = ? WHERE ID = ?')
                ->execute([AiEmpSupport::json($meta), $sessionId]);
            $seriesId = (int)($session['SERIES_ID'] ?? 0);
            if ($seriesId > 0 && $refund > 0 && Database::tableExists('base_ai_emp_qa_series')) {
                $pdo->prepare(
                    'UPDATE base_ai_emp_qa_series
                     SET SPENT_USD = GREATEST(0, SPENT_USD - ?)
                     WHERE ID = ?'
                )->execute([$refund, $seriesId]);
            }
            $pdo->commit();
            return ['ok' => true, 'refunded' => $refund, 'session_id' => $sessionId];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'refunded' => 0.0, 'session_id' => $sessionId, 'reason' => $e->getMessage()];
        }
    }

    /**
     * Settle after usage ingest. Idempotent per usage row id via META settled_usage_ids.
     *
     * @param string $settledKey Override idempotency key (default: usage row id).
     */
    public static function settleFromUsage(
        int $taskId,
        int $usageRowId,
        ?float $costUsd,
        float $fallbackReserve = 0.0,
        string $settledKey = ''
    ): void {
        if ($taskId < 1) {
            return;
        }
        if ($settledKey === '') {
            if ($usageRowId < 1) {
                return;
            }
            $settledKey = 'usage:' . $usageRowId;
        }
        $sessionId = self::sessionIdForTask($taskId);
        if ($sessionId < 1) {
            return;
        }
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $st = $pdo->prepare('SELECT * FROM base_ai_emp_qa_sessions WHERE ID = ? FOR UPDATE');
            $st->execute([$sessionId]);
            $session = $st->fetch(PDO::FETCH_ASSOC);
            if (!is_array($session)) {
                $pdo->commit();
                return;
            }
            $meta = AiEmpSupport::decode((string)($session['META_JSON'] ?? ''));
            $settled = is_array($meta['settled_usage_ids'] ?? null) ? $meta['settled_usage_ids'] : [];
            if (in_array($settledKey, $settled, true) || ($usageRowId > 0 && in_array($usageRowId, $settled, true))) {
                $pdo->commit();
                return;
            }
            $cost = $costUsd !== null && $costUsd >= 0 ? (float)$costUsd : null;
            $sessionReserved = (float)($meta['reserved_usd'] ?? 0);
            $release = 0.0;
            if ($sessionReserved > 0) {
                $release = $fallbackReserve > 0 ? min($sessionReserved, $fallbackReserve) : min($sessionReserved, AiEmpConfig::perCallReserveUsd());
                // Always free the attempt reserve; spend is only actual reported cost.
                $meta['reserved_usd'] = max(0, round($sessionReserved - $release, 6));
            }
            // Missing cost (crash / update_paused / no inference) must refund reserve, not charge it.
            // Known cost (including 0.0) is attributed; complete_release passes cost=null → spend 0.
            $spend = $cost !== null ? $cost : 0.0;
            $meta['spent_usd'] = round((float)($meta['spent_usd'] ?? 0) + $spend, 6);
            $settled[] = $settledKey;
            if (count($settled) > 200) {
                $settled = array_slice($settled, -200);
            }
            $meta['settled_usage_ids'] = $settled;
            $pdo->prepare('UPDATE base_ai_emp_qa_sessions SET META_JSON = ? WHERE ID = ?')
                ->execute([AiEmpSupport::json($meta), $sessionId]);

            $seriesId = (int)($session['SERIES_ID'] ?? 0);
            if ($seriesId > 0 && Database::tableExists('base_ai_emp_qa_series')) {
                $st2 = $pdo->prepare(
                    'SELECT ID, SPENT_USD, RESERVED_USD FROM base_ai_emp_qa_series WHERE ID = ? FOR UPDATE'
                );
                $st2->execute([$seriesId]);
                $series = $st2->fetch(PDO::FETCH_ASSOC);
                if (is_array($series)) {
                    $pdo->prepare(
                        'UPDATE base_ai_emp_qa_series
                         SET SPENT_USD = SPENT_USD + ?,
                             RESERVED_USD = GREATEST(0, RESERVED_USD - ?)
                         WHERE ID = ?'
                    )->execute([$spend, $release, $seriesId]);
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[ai_employees] qa budget settle: ' . $e->getMessage());
        }
    }

    private static function sessionIdForTask(int $taskId): int
    {
        $st = Database::pdo()->prepare(
            "SELECT SESSION_ID FROM base_ai_emp_qa_messages WHERE TASK_ID = ? AND ROLE = 'client' ORDER BY ID DESC LIMIT 1"
        );
        $st->execute([$taskId]);
        return (int)($st->fetchColumn() ?: 0);
    }
}
