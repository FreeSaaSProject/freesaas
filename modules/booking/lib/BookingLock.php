<?php
declare(strict_types=1);

/**
 * Shared MySQL named lock for occupancy writers (orders + procedures + all channels).
 * Hold only for assertSlot + insert — not for network (1C).
 */
final class BookingLock
{
    /**
     * @template T
     * @param callable():T $fn
     * @return T|null null when lock not acquired
     */
    public static function withOperatorDay(int $operatorId, int $dayTs, int $timeoutSec, callable $fn)
    {
        if ($operatorId < 1) {
            return $fn();
        }
        $ymd = date('Ymd', $dayTs > 0 ? $dayTs : time());
        $name = 'book_op_' . $operatorId . '_' . $ymd;
        return self::withNamedLock($name, $timeoutSec, $fn);
    }

    /**
     * Per-phone MySQL named lock to serialize active-order limit checks across operators.
     *
     * @template T
     * @param callable():T $fn
     * @return T|null null when lock not acquired
     */
    public static function withPhone(string $phoneDigits, int $timeoutSec, callable $fn)
    {
        $digits = preg_replace('/\D+/', '', $phoneDigits) ?? '';
        if ($digits === '') {
            return $fn();
        }
        $name = 'book_phone_' . $digits;

        return self::withNamedLock($name, $timeoutSec, $fn);
    }

    /**
     * @template T
     * @param callable():T $fn
     * @return T|null null when lock not acquired
     */
    private static function withNamedLock(string $name, int $timeoutSec, callable $fn)
    {
        if (strlen($name) > 64) {
            $name = substr($name, 0, 64);
        }
        $pdo = Database::pdo();
        $got = false;
        try {
            $st = $pdo->prepare('SELECT GET_LOCK(?, ?)');
            $st->execute([$name, max(0, $timeoutSec)]);
            $got = ((int)$st->fetchColumn() === 1);
            if (!$got) {
                return null;
            }
            return $fn();
        } finally {
            if ($got) {
                try {
                    $rel = $pdo->prepare('SELECT RELEASE_LOCK(?)');
                    $rel->execute([$name]);
                } catch (Throwable $e) {
                    // ignore unlock errors
                }
            }
        }
    }
}
