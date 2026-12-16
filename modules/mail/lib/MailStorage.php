<?php
declare(strict_types=1);

/**
 * Approximate on-disk / DB footprint of mail module data (bodies live in MySQL).
 */
final class MailStorage
{
    /**
     * @return array{
     *   messages_bytes:int,drafts_bytes:int,sends_bytes:int,total_bytes:int,
     *   messages:int,drafts:int,sends:int,accounts:int,
     *   free_bytes:?int,volume_total_bytes:?int,label:string
     * }
     */
    public static function report(): array
    {
        $pdo = Database::pdo();
        $messagesBytes = 0;
        $draftsBytes = 0;
        $sendsBytes = 0;
        $messages = 0;
        $drafts = 0;
        $sends = 0;
        $accounts = 0;

        if (Database::tableExists('base_mail_messages')) {
            $st = $pdo->query(
                'SELECT COUNT(*) AS c,
                        COALESCE(SUM(LENGTH(COALESCE(BODY_TEXT,\'\')) + LENGTH(COALESCE(BODY_HTML,\'\')) + LENGTH(COALESCE(META_JSON,\'\'))), 0) AS b
                 FROM base_mail_messages'
            );
            $row = $st ? $st->fetch(PDO::FETCH_ASSOC) : false;
            if (is_array($row)) {
                $messages = (int)($row['c'] ?? 0);
                $messagesBytes = (int)($row['b'] ?? 0);
            }
        }
        if (Database::tableExists('base_mail_drafts')) {
            $st = $pdo->query(
                'SELECT COUNT(*) AS c,
                        COALESCE(SUM(LENGTH(COALESCE(BODY_TEXT,\'\')) + LENGTH(COALESCE(BODY_HTML,\'\')) + LENGTH(COALESCE(META_JSON,\'\'))), 0) AS b
                 FROM base_mail_drafts'
            );
            $row = $st ? $st->fetch(PDO::FETCH_ASSOC) : false;
            if (is_array($row)) {
                $drafts = (int)($row['c'] ?? 0);
                $draftsBytes = (int)($row['b'] ?? 0);
            }
        }
        if (Database::tableExists('base_mail_sends')) {
            $st = $pdo->query(
                'SELECT COUNT(*) AS c,
                        COALESCE(SUM(LENGTH(COALESCE(BODY_TEXT,\'\')) + LENGTH(COALESCE(BODY_HTML,\'\')) + LENGTH(COALESCE(META_JSON,\'\'))), 0) AS b
                 FROM base_mail_sends'
            );
            $row = $st ? $st->fetch(PDO::FETCH_ASSOC) : false;
            if (is_array($row)) {
                $sends = (int)($row['c'] ?? 0);
                $sendsBytes = (int)($row['b'] ?? 0);
            }
        }
        if (Database::tableExists('base_mail_accounts')) {
            $accounts = (int)$pdo->query('SELECT COUNT(*) FROM base_mail_accounts')->fetchColumn();
        }

        $total = $messagesBytes + $draftsBytes + $sendsBytes;
        $free = null;
        $volTotal = null;
        if (function_exists('disk_free_space') && function_exists('disk_total_space')) {
            $root = defined('BASE_PATH') ? BASE_PATH : (string)(base_path('') ?: '.');
            $f = @disk_free_space($root);
            $t = @disk_total_space($root);
            if ($f !== false) {
                $free = (int)$f;
            }
            if ($t !== false) {
                $volTotal = (int)$t;
            }
        }

        return [
            'messages_bytes' => $messagesBytes,
            'drafts_bytes' => $draftsBytes,
            'sends_bytes' => $sendsBytes,
            'total_bytes' => $total,
            'messages' => $messages,
            'drafts' => $drafts,
            'sends' => $sends,
            'accounts' => $accounts,
            'free_bytes' => $free,
            'volume_total_bytes' => $volTotal,
            'label' => self::formatBytes($total),
        ];
    }

    public static function formatBytes(int $bytes): string
    {
        if (class_exists('DiskUsage', false) && method_exists('DiskUsage', 'formatBytes')) {
            return DiskUsage::formatBytes($bytes);
        }
        $bytes = max(0, $bytes);
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        $n = (float)$bytes;
        while ($n >= 1024 && $i < count($units) - 1) {
            $n /= 1024;
            $i++;
        }

        return ($i === 0 ? (string)(int)$n : number_format($n, $n >= 10 ? 0 : 1, '.', '')) . ' ' . $units[$i];
    }
}
