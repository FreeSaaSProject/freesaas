<?php
declare(strict_types=1);

/** Map volume share + margin % into class A–D using cutoffs. */
final class AbcdClassifier
{
    public const A = 'A';
    public const B = 'B';
    public const C = 'C';
    public const D = 'D';

    public static function classify(float $volumeShare, float $marginPct, float $liqCutoff, float $marCutoff): string
    {
        $highLiq = $volumeShare >= $liqCutoff;
        $highMar = $marginPct >= $marCutoff;
        if ($highLiq && $highMar) {
            return self::A;
        }
        if ($highLiq && !$highMar) {
            return self::B;
        }
        if (!$highLiq && $highMar) {
            return self::C;
        }
        return self::D;
    }

    public static function label(string $class): string
    {
        $key = 'abcd.class.' . $class;
        $t = t($key);
        return $t !== $key ? $t : $class;
    }

    public static function quadrantHint(string $class): string
    {
        $key = 'abcd.matrix.quad.' . $class;
        $t = t($key);
        return $t !== $key ? $t : '';
    }
}
