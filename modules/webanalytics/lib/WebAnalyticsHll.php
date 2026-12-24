<?php
declare(strict_types=1);

/** Dense HyperLogLog, p=12 (4096 registers). Stores only the sketch, never visitor hashes. */
final class WebAnalyticsHll
{
    public const P = 12;
    public const M = 4096;

    public static function empty(): string
    {
        return str_repeat("\0", self::M);
    }

    public static function add(string $blob, string $hash64hex): string
    {
        if (strlen($blob) !== self::M) {
            $blob = self::empty();
        }
        $bin = hash('sha256', $hash64hex, true);
        $n = unpack('J', substr($bin, 0, 8));
        $x = is_array($n) ? (int)$n[1] : 0;
        $idx = $x & (self::M - 1);
        $w = $x >> self::P;
        $rho = 1;
        $max = 64 - self::P;
        while ($rho <= $max && (($w >> ($rho - 1)) & 1) === 0) {
            $rho++;
        }
        $cur = ord($blob[$idx]);
        if ($rho > $cur) {
            $blob[$idx] = chr($rho);
        }
        return $blob;
    }

    public static function estimate(string $blob): int
    {
        if (strlen($blob) !== self::M) {
            return 0;
        }
        $m = (float)self::M;
        $sum = 0.0;
        $zeros = 0;
        for ($i = 0; $i < self::M; $i++) {
            $v = ord($blob[$i]);
            $sum += 1.0 / (1 << $v);
            if ($v === 0) {
                $zeros++;
            }
        }
        $alpha = 0.7213 / (1.0 + 1.079 / $m);
        $raw = $alpha * $m * $m / $sum;
        if ($raw <= 2.5 * $m && $zeros > 0) {
            $raw = $m * log($m / $zeros);
        }
        return max(0, (int)round($raw));
    }
}
