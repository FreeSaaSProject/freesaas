<?php
declare(strict_types=1);

/**
 * Keeps the security stream of `base_journal` in step with the off-database audit file.
 */
final class SecurityJournal
{
    /** Recreate the table when it was dropped, then write back rows the database no longer has. */
    public static function reconcile(): int
    {
        try {
            if (!SecurityEventsRepository::tableReady() && is_file(SecurityAuditFile::logPath())) {
                self::ensureSchema();
            }
            if (!SecurityAuditFile::needsRehydrate()) {
                return 0;
            }
            if (!Database::tableExists('base_journal') || !Database::columnExists('base_journal', 'uid')) {
                self::ensureSchema();
            }
            $n = 0;
            foreach (SecurityAuditFile::missingFromDb(SecurityEventsRepository::retentionDays()) as $rec) {
                if (SecurityEventsRepository::insertRestored($rec)) {
                    $n++;
                }
            }

            return $n;
        } catch (Throwable $e) {
            return 0;
        }
    }

    /** @return array{status:string,message:string,meta?:array<string,mixed>} */
    public static function health(): array
    {
        self::reconcile();
        $v = SecurityAuditFile::verify();
        if (!$v['ok']) {
            return [
                'status' => 'fail',
                'message' => 'Security audit file chain is broken (' . $v['error'] . ')',
                'meta' => ['lines' => $v['lines'], 'error' => $v['error']],
            ];
        }
        if (SecurityAuditFile::needsRehydrate()) {
            return [
                'status' => 'degraded',
                'message' => 'Security journal is missing rows that are still in the audit file',
                'meta' => ['lines' => $v['lines']],
            ];
        }

        return [
            'status' => 'ok',
            'message' => $v['lines'] === 0 ? 'Security audit file is empty' : ('Security audit chain ok, ' . $v['lines'] . ' lines'),
            'meta' => ['lines' => $v['lines'], 'head' => $v['head'] !== '' ? substr($v['head'], 0, 12) : ''],
        ];
    }

    private static function ensureSchema(): void
    {
        $pdo = Database::pdo();
        (require dirname(__DIR__) . '/migrations/003_unified_journal.php')($pdo);
        Database::clearSchemaCache();
    }
}
