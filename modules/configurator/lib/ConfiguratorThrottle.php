<?php
declare(strict_types=1);

/** Per-IP minute counter for the public request form (files under var/configurator/throttle). */
final class ConfiguratorThrottle
{
    public static function allow(string $ip): bool
    {
        if (PHP_SAPI === 'cli') {
            return true;
        }
        $dir = base_path('var/configurator/throttle');
        if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
            return true;
        }
        $file = $dir . '/' . hash('sha256', $ip . '|' . intdiv(time(), 60));
        $n = is_file($file) ? (int)trim((string)file_get_contents($file)) : 0;
        if ($n >= ConfiguratorHosts::ratePerMinute()) {
            return false;
        }
        file_put_contents($file, (string)($n + 1), LOCK_EX);
        if (random_int(1, 40) === 1) {
            $cut = time() - 180;
            foreach (glob($dir . '/*') ?: [] as $f) {
                if (is_file($f) && filemtime($f) < $cut) {
                    @unlink($f);
                }
            }
        }

        return true;
    }
}
