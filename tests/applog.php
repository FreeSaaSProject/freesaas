<?php
declare(strict_types=1);

require_once __DIR__ . '/assert.php';

return [
    'writes json line and redacts secrets' => static function (): void {
        $path = sys_get_temp_dir() . '/freesaas-applog-' . bin2hex(random_bytes(4)) . '.log';
        AppLog::setPath($path);
        AppLog::info('test', 'hello', ['user_id' => 7, 'token' => 'secret-value', 'nested' => ['password' => 'x']]);
        $raw = (string)file_get_contents($path);
        AppLog::setPath(null);
        @unlink($path);
        $row = json_decode(trim($raw), true);
        unit_true(is_array($row), 'json');
        unit_eq($row['level'] ?? null, 'info');
        unit_eq($row['channel'] ?? null, 'test');
        unit_eq($row['message'] ?? null, 'hello');
        unit_eq($row['context']['user_id'] ?? null, 7);
        unit_eq($row['context']['token'] ?? null, '[redacted]');
        unit_eq($row['context']['nested']['password'] ?? null, '[redacted]');
    },
];
