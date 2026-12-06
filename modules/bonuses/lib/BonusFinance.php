<?php
declare(strict_types=1);

/**
 * Soft finance bridge for client bonuses: liability as-of, period P&L flows, expire materialization.
 */
final class BonusFinance
{
    public const REF_BONUS_CREDIT = 'bonus_credit';

    public static function tableReady(): bool
    {
        return class_exists('BonusMovesRepository', false) && BonusMovesRepository::tableReady();
    }

    /**
     * Outstanding client bonus liability at asOf (same rules as balance(), historical).
     * Documentary expire rows are excluded from the sum.
     */
    public static function liabilityAsOf(int $asOfTs): float
    {
        if (!self::tableReady() || $asOfTs < 1) {
            return 0.0;
        }
        $st = Database::pdo()->prepare(
            'SELECT COALESCE(SUM(direction * amount), 0)
             FROM base_bonus_moves
             WHERE dismissed = 0
               AND created_at > 0 AND created_at <= ?
               AND kind <> ?
               AND (expires_at IS NULL OR expires_at = 0 OR expires_at > ? OR direction < 0)'
        );
        $st->execute([$asOfTs, BonusMovesRepository::KIND_EXPIRE, $asOfTs]);
        return round(max(0.0, (float)$st->fetchColumn()), 2);
    }

    /**
     * Period P&L effects (positive amounts).
     *
     * @return array{accrue:float,spend:float,breakage:float,expire_posted:float}
     */
    public static function periodEffects(int $fromTs, int $toTs): array
    {
        $empty = ['accrue' => 0.0, 'spend' => 0.0, 'breakage' => 0.0, 'expire_posted' => 0.0];
        if (!self::tableReady() || $fromTs < 1 || $toTs <= $fromTs) {
            return $empty;
        }

        $accrue = self::sumSigned($fromTs, $toTs, true);
        $spend = self::sumSigned($fromTs, $toTs, false);
        $expirePosted = self::sumExpirePosted($fromTs, $toTs);

        $liabFrom = self::liabilityAsOf($fromTs);
        // End exclusive → asOf just before toTs.
        $liabTo = self::liabilityAsOf($toTs - 1);
        // rollforward: liabFrom + accrue − spend − breakage = liabTo
        $breakage = round($liabFrom + $accrue - $spend - $liabTo, 2);
        if ($breakage < 0) {
            $breakage = 0.0;
        }

        return [
            'accrue' => round($accrue, 2),
            'spend' => round($spend, 2),
            'breakage' => $breakage,
            'expire_posted' => round($expirePosted, 2),
        ];
    }

    /**
     * Materialize expired credits as kind=expire debits (journal/audit). Idempotent.
     *
     * @return array{ok:bool,processed:int}
     */
    public static function expireDue(int $limit = 100): array
    {
        if (!self::tableReady()) {
            return ['ok' => true, 'processed' => 0];
        }
        $limit = max(1, min(500, $limit));
        $now = time();
        $st = Database::pdo()->prepare(
            'SELECT c.id, c.client_id, c.amount, c.created_at
             FROM base_bonus_moves c
             WHERE c.direction > 0 AND c.dismissed = 0
               AND c.expires_at IS NOT NULL AND c.expires_at > 0 AND c.expires_at <= ?
               AND c.kind <> ?
               AND NOT EXISTS (
                   SELECT 1 FROM base_bonus_moves e
                   WHERE e.ref_type = ? AND e.ref_id = c.id AND e.kind = ?
               )
             ORDER BY c.expires_at ASC
             LIMIT ' . (int)$limit
        );
        $st->execute([
            $now,
            BonusMovesRepository::KIND_EXPIRE,
            self::REF_BONUS_CREDIT,
            BonusMovesRepository::KIND_EXPIRE,
        ]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $n = 0;
        foreach ($rows as $r) {
            $id = (int)($r['id'] ?? 0);
            $clientId = (int)($r['client_id'] ?? 0);
            $amount = round((float)($r['amount'] ?? 0), 2);
            if ($id < 1 || $clientId < 1 || $amount <= 0) {
                continue;
            }
            BonusMovesRepository::create([
                'client_id' => $clientId,
                'direction' => -1,
                'amount' => $amount,
                'kind' => BonusMovesRepository::KIND_EXPIRE,
                'ref_type' => self::REF_BONUS_CREDIT,
                'ref_id' => $id,
                'created_at' => $now,
                'expires_at' => null,
                'note' => t('bonuses.expire.note', ['id' => $id]),
                'dismissed' => 0,
            ]);
            $n++;
        }
        return ['ok' => true, 'processed' => $n];
    }

    private static function sumSigned(int $fromTs, int $toTs, bool $credits): float
    {
        if ($credits) {
            $sql = 'SELECT COALESCE(SUM(amount), 0) FROM base_bonus_moves
                    WHERE dismissed = 0 AND direction > 0 AND kind <> ?
                      AND created_at >= ? AND created_at < ?';
            $st = Database::pdo()->prepare($sql);
            $st->execute([BonusMovesRepository::KIND_EXPIRE, $fromTs, $toTs]);
        } else {
            $sql = 'SELECT COALESCE(SUM(amount), 0) FROM base_bonus_moves
                    WHERE dismissed = 0 AND direction < 0 AND kind <> ?
                      AND created_at >= ? AND created_at < ?';
            $st = Database::pdo()->prepare($sql);
            $st->execute([BonusMovesRepository::KIND_EXPIRE, $fromTs, $toTs]);
        }
        return (float)$st->fetchColumn();
    }

    private static function sumExpirePosted(int $fromTs, int $toTs): float
    {
        $st = Database::pdo()->prepare(
            'SELECT COALESCE(SUM(amount), 0) FROM base_bonus_moves
             WHERE dismissed = 0 AND kind = ? AND direction < 0
               AND created_at >= ? AND created_at < ?'
        );
        $st->execute([BonusMovesRepository::KIND_EXPIRE, $fromTs, $toTs]);
        return (float)$st->fetchColumn();
    }
}
