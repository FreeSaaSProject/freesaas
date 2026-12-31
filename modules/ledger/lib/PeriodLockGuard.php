<?php
declare(strict_types=1);

/**
 * RM-11: block DPS writes when the account period is locked by a reconciliation.
 */
final class PeriodLockGuard
{
    public const EPSILON = 0.005;

    /** Nesting depth for bank ingest: statement rows still land in a locked period. */
    private static int $bypassDepth = 0;

    /**
     * Run a bank-import write without the reconciliation period lock.
     * Staff create/edit/delete stay blocked.
     *
     * @template T
     * @param callable():T $fn
     * @return T
     */
    public static function runBypass(callable $fn)
    {
        self::$bypassDepth++;
        try {
            return $fn();
        } finally {
            self::$bypassDepth--;
        }
    }

    /** End of calendar day for a Unix timestamp (local). */
    public static function endOfDay(int $ts): int
    {
        if ($ts < 1) {
            return 0;
        }
        $start = mktime(0, 0, 0, (int)date('n', $ts), (int)date('j', $ts), (int)date('Y', $ts));
        if ($start === false) {
            return $ts;
        }
        return $start + 86400 - 1;
    }

    /**
     * Max locked_to (end of recon day) among active PERIOD_LOCKED recons for the account.
     */
    public static function lockedToTs(int $accountId): ?int
    {
        if ($accountId < 1
            || !Database::tableExists('base_account_reconciliations')
            || !Database::columnExists('base_account_reconciliations', 'PERIOD_LOCKED')
        ) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT DT_RECONCILIATION FROM base_account_reconciliations
             WHERE ID_ACCOUNT = ? AND DISABLED = 0 AND PERIOD_LOCKED = 1
             ORDER BY DT_RECONCILIATION DESC, ID DESC'
        );
        $st->execute([$accountId]);
        $max = null;
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $dt) {
            $end = self::endOfDay((int)$dt);
            if ($end > 0 && ($max === null || $end > $max)) {
                $max = $end;
            }
        }
        return $max;
    }

    public static function isLocked(int $accountId, int $dt): bool
    {
        if ($accountId < 1 || $dt < 1) {
            return false;
        }
        $lockedTo = self::lockedToTs($accountId);
        return $lockedTo !== null && $dt <= $lockedTo;
    }

    /**
     * @throws InvalidArgumentException
     */
    public static function assertWritable(int $accountId, int $dt): void
    {
        if (self::$bypassDepth > 0 || !self::isLocked($accountId, $dt)) {
            return;
        }
        $lockedTo = self::lockedToTs($accountId) ?? 0;
        throw new InvalidArgumentException(t('ledger.period_lock.err.locked', [
            'date' => $lockedTo > 0 ? date('d.m.Y', $lockedTo) : '—',
        ]));
    }

    /**
     * Transfer blocked if either side is locked for DT.
     *
     * @throws InvalidArgumentException
     */
    public static function assertTransferWritable(int $accountFrom, int $accountTo, int $dt): void
    {
        self::assertWritable($accountFrom, $dt);
        self::assertWritable($accountTo, $dt);
    }

    /**
     * Guard a move row (and optional new account/dt) before mutate.
     *
     * @param array<string,mixed> $row
     * @throws InvalidArgumentException
     */
    public static function assertMoveWritable(array $row, ?int $newAccountId = null, ?int $newDt = null): void
    {
        $accountId = (int)($row['account_id'] ?? 0);
        $dt = (int)($row['dt'] ?? 0);
        self::assertWritable($accountId, $dt);
        if ($newAccountId !== null && $newAccountId > 0 && $newAccountId !== $accountId) {
            self::assertWritable($newAccountId, $newDt ?? $dt);
        }
        if ($newDt !== null && $newDt > 0 && $newDt !== $dt) {
            self::assertWritable($newAccountId ?? $accountId, $newDt);
        }
        $linked = (int)($row['linked_id'] ?? 0);
        $accountTo = (int)($row['account_to'] ?? 0);
        if ($linked > 0 || $accountTo > 0) {
            $other = $accountTo > 0 ? $accountTo : 0;
            if ($other < 1 && $linked > 0) {
                $twin = LedgerMovesRepository::find($linked);
                $other = $twin ? (int)($twin['account_id'] ?? 0) : 0;
            }
            if ($other > 0) {
                self::assertWritable($other, $dt);
                if ($newDt !== null && $newDt > 0) {
                    self::assertWritable($other, $newDt);
                }
            }
        }
    }
}
