<?php
declare(strict_types=1);

/**
 * Append-only copy of the security journal outside the database (`var/security/audit.log`).
 *
 * Each line is JSON with a hash chained to the previous line (HMAC). Restoring a database dump
 * or dropping `base_journal` does not remove this file, so missing rows can be written back.
 * Someone with file access to the host can still delete the file — the chain only makes edits and
 * truncation visible. The head hash is what a later off-host copy (bot, syslog) would anchor.
 */
final class SecurityAuditFile
{
    private const GENESIS = 'freesaas-audit-genesis';

    /** @var string|null test override of the directory */
    private static $dirOverride = null;

    public static function useDir(?string $dir): void
    {
        self::$dirOverride = $dir;
    }

    public static function dirOverridden(): bool
    {
        return self::$dirOverride !== null && self::$dirOverride !== '';
    }

    public static function dir(): string
    {
        if (self::$dirOverride !== null && self::$dirOverride !== '') {
            return self::$dirOverride;
        }

        return base_path('var/security');
    }

    public static function logPath(): string
    {
        return self::dir() . '/audit.log';
    }

    public static function headPath(): string
    {
        return self::dir() . '/audit.head';
    }

    /**
     * Append one journal row. Returns the uid written, or '' on failure. Never throws.
     *
     * @param array{uid?:string,created_at?:string,type:string,severity:string,user_id:int,ip:string,subject:string,data:?array} $row
     */
    public static function append(array $row): string
    {
        try {
            $dir = self::dir();
            if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
                return '';
            }
            $uid = (string)($row['uid'] ?? '');
            if ($uid === '' || preg_match('/^[a-f0-9]{32}$/', $uid) !== 1) {
                $uid = bin2hex(random_bytes(16));
            }
            $path = self::logPath();
            $fh = @fopen($path, 'c+');
            if ($fh === false) {
                return '';
            }
            try {
                if (!flock($fh, LOCK_EX)) {
                    return '';
                }
                $prev = self::lastHash($fh);
                $rec = [
                    'uid' => $uid,
                    'at' => (string)($row['created_at'] ?? date('Y-m-d H:i:s')),
                    'type' => (string)$row['type'],
                    'severity' => (string)$row['severity'],
                    'user_id' => (int)$row['user_id'],
                    'ip' => (string)$row['ip'],
                    'subject' => (string)$row['subject'],
                    'data' => is_array($row['data'] ?? null) ? $row['data'] : null,
                    'prev' => $prev,
                ];
                $rec['hash'] = self::sign($prev, $rec);
                $line = json_encode($rec, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if (!is_string($line)) {
                    return '';
                }
                fseek($fh, 0, SEEK_END);
                if (fwrite($fh, $line . "\n") === false) {
                    return '';
                }
                fflush($fh);
                @chmod($path, 0600);
                self::writeHead($rec['hash'], $uid);

                return $uid;
            } finally {
                flock($fh, LOCK_UN);
                fclose($fh);
            }
        } catch (Throwable $e) {
            return '';
        }
    }

    /**
     * @return array{ok:bool,lines:int,head:string,error:string}
     */
    public static function verify(): array
    {
        $path = self::logPath();
        if (!is_file($path)) {
            return ['ok' => true, 'lines' => 0, 'head' => '', 'error' => ''];
        }
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            return ['ok' => false, 'lines' => 0, 'head' => '', 'error' => 'unreadable'];
        }
        $prev = self::GENESIS;
        $n = 0;
        $head = '';
        try {
            while (($line = fgets($fh)) !== false) {
                $line = trim($line);
                if ($line === '') {
                    continue;
                }
                $rec = json_decode($line, true);
                if (!is_array($rec) || !isset($rec['hash'], $rec['prev'])) {
                    return ['ok' => false, 'lines' => $n, 'head' => $head, 'error' => 'bad_line'];
                }
                if (!hash_equals($prev, (string)$rec['prev'])) {
                    return ['ok' => false, 'lines' => $n, 'head' => $head, 'error' => 'chain'];
                }
                $expect = self::sign($prev, $rec);
                if (!hash_equals($expect, (string)$rec['hash'])) {
                    return ['ok' => false, 'lines' => $n, 'head' => $head, 'error' => 'hash'];
                }
                $prev = (string)$rec['hash'];
                $head = $prev;
                $n++;
            }
        } finally {
            fclose($fh);
        }
        $stored = self::readHead();
        if ($n > 0 && $stored !== '' && !hash_equals($stored, $head)) {
            return ['ok' => false, 'lines' => $n, 'head' => $head, 'error' => 'truncated'];
        }

        return ['ok' => true, 'lines' => $n, 'head' => $head, 'error' => ''];
    }

    /**
     * Records whose uid is absent from the database, newest last. Skips rows older than retention.
     *
     * @return list<array<string,mixed>>
     */
    public static function missingFromDb(int $retentionDays): array
    {
        $path = self::logPath();
        if (!is_file($path) || !SecurityEventsRepository::tableReady()) {
            return [];
        }
        if (!Database::columnExists('base_journal', 'uid')) {
            return [];
        }
        $cut = date('Y-m-d H:i:s', time() - max(1, $retentionDays) * 86400);
        $uids = [];
        $recs = [];
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            return [];
        }
        try {
            while (($line = fgets($fh)) !== false) {
                $rec = json_decode(trim($line), true);
                if (!is_array($rec)) {
                    continue;
                }
                $uid = (string)($rec['uid'] ?? '');
                $at = (string)($rec['at'] ?? '');
                if ($uid === '' || $at < $cut) {
                    continue;
                }
                $uids[] = $uid;
                $recs[$uid] = $rec;
            }
        } finally {
            fclose($fh);
        }
        if ($uids === []) {
            return [];
        }
        $have = [];
        foreach (array_chunk($uids, 200) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $st = Database::pdo()->prepare('SELECT uid FROM base_journal WHERE uid IN (' . $in . ')');
            $st->execute($chunk);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $u) {
                $have[(string)$u] = true;
            }
        }
        $missing = [];
        foreach ($uids as $uid) {
            if (!isset($have[$uid])) {
                $missing[] = $recs[$uid];
            }
        }

        return $missing;
    }

    /** True when the file's latest uid is not in the journal table (cheap probe). */
    public static function needsRehydrate(): bool
    {
        $head = self::readHeadUid();
        if ($head === '' || !SecurityEventsRepository::tableReady()) {
            return $head !== '' && is_file(self::logPath());
        }
        if (!Database::columnExists('base_journal', 'uid')) {
            return false;
        }
        try {
            $st = Database::pdo()->prepare('SELECT 1 FROM base_journal WHERE uid = ? LIMIT 1');
            $st->execute([$head]);

            return $st->fetchColumn() === false;
        } catch (Throwable $e) {
            return false;
        }
    }

    /** @param resource $fh */
    private static function lastHash($fh): string
    {
        $size = (int)(fstat($fh)['size'] ?? 0);
        if ($size < 2) {
            return self::GENESIS;
        }
        $read = min($size, 8192);
        fseek($fh, -$read, SEEK_END);
        $tail = (string)stream_get_contents($fh);
        $lines = preg_split("/\n/", trim($tail)) ?: [];
        for ($i = count($lines) - 1; $i >= 0; $i--) {
            $rec = json_decode(trim((string)$lines[$i]), true);
            if (is_array($rec) && isset($rec['hash']) && is_string($rec['hash']) && $rec['hash'] !== '') {
                return $rec['hash'];
            }
        }

        return self::GENESIS;
    }

    /** @param array<string,mixed> $rec record without `hash` */
    private static function sign(string $prev, array $rec): string
    {
        unset($rec['hash']);
        $payload = $prev . "\n" . json_encode($rec, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return hash_hmac('sha256', $payload, self::key());
    }

    private static function key(): string
    {
        $path = self::dir() . '/audit.key';
        if (is_file($path)) {
            $raw = trim((string)@file_get_contents($path));
            if ($raw !== '') {
                return $raw;
            }
        }
        $dir = self::dir();
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        $raw = bin2hex(random_bytes(32));
        @file_put_contents($path, $raw, LOCK_EX);
        @chmod($path, 0600);

        return $raw;
    }

    private static function writeHead(string $hash, string $uid): void
    {
        $path = self::headPath();
        @file_put_contents($path, json_encode(['hash' => $hash, 'uid' => $uid], JSON_UNESCAPED_SLASHES), LOCK_EX);
        @chmod($path, 0600);
    }

    private static function readHead(): string
    {
        $raw = is_file(self::headPath()) ? (string)@file_get_contents(self::headPath()) : '';
        $j = json_decode($raw, true);

        return is_array($j) ? (string)($j['hash'] ?? '') : '';
    }

    private static function readHeadUid(): string
    {
        $raw = is_file(self::headPath()) ? (string)@file_get_contents(self::headPath()) : '';
        $j = json_decode($raw, true);

        return is_array($j) ? (string)($j['uid'] ?? '') : '';
    }
}
