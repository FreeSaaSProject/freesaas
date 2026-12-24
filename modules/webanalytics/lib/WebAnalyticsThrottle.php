<?php
declare(strict_types=1);

final class WebAnalyticsThrottle
{
    public static function allow(string $ip): bool
    {
        if (PHP_SAPI === 'cli') {
            return true;
        }
        $dir = base_path('var/webanalytics/throttle');
        if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
            return true;
        }
        $slot = (string)intdiv(time(), 60);
        $key = hash('sha256', $ip . '|' . $slot);
        $file = $dir . '/' . $key;
        $n = 0;
        if (is_file($file)) {
            $n = (int)trim((string)file_get_contents($file));
        }
        if ($n >= WebAnalyticsConfig::ratePerMinute()) {
            return false;
        }
        file_put_contents($file, (string)($n + 1), LOCK_EX);
        if (random_int(1, 40) === 1) {
            self::gc($dir, $slot);
        }
        return true;
    }

    private static function gc(string $dir, string $slot): void
    {
        $cut = time() - 180;
        foreach (glob($dir . '/*') ?: [] as $f) {
            if (is_file($f) && filemtime($f) < $cut) {
                @unlink($f);
            }
        }
        unset($slot);
    }
}
