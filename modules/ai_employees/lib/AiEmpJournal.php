<?php
declare(strict_types=1);

/** Work journal: cycles, reports, help requests and significant state notes (base_ai_emp_journal). */
final class AiEmpJournal
{
    public const TYPES = [
        'cycle_start', 'cycle_end', 'report', 'state_note', 'help_request', 'error',
        'memory_consolidated', 'skill_updated',
    ];

    public static function add(
        int $employeeId,
        string $type,
        string $title,
        string $summary,
        string $cycleId = '',
        int $newsId = 0,
        int $actorUserId = 0,
        string $runtimeLabel = ''
    ): int {
        if (!Database::tableExists('base_ai_emp_journal')) {
            return 0;
        }
        $type = in_array($type, self::TYPES, true) ? $type : 'state_note';
        Database::pdo()->prepare(
            'INSERT INTO base_ai_emp_journal
             (EMPLOYEE_ID, CYCLE_ID, ENTRY_TYPE, NEWS_ID, ENTITY_TYPE, ENTITY_ID, TITLE, SUMMARY_MD, RUNTIME_LABEL, CREATED_AT)
             VALUES (?,?,?,?,?,?,?,?,?,?)'
        )->execute([
            $employeeId,
            mb_substr($cycleId, 0, 64, 'UTF-8'),
            $type,
            max(0, $newsId),
            '',
            0,
            AiEmpSupport::str($title, 255),
            AiEmpSupport::str($summary, 0),
            AiEmpSupport::str($runtimeLabel, 191),
            AiEmpSupport::now(),
        ]);
        $id = (int)Database::pdo()->lastInsertId();
        if ($type === 'report') {
            EventBus::emit('ai_employees.report.added', [
                'employee_id' => $employeeId,
                'journal_id' => $id,
                'title' => AiEmpSupport::str($title, 255),
                'summary' => AiEmpSupport::str($summary, 600),
                'news_id' => max(0, $newsId),
            ]);
        }
        return $id;
    }

    /** One entry (for "open the report" screens). @return array<string,mixed>|null */
    public static function find(int $id): ?array
    {
        if ($id < 1 || !Database::tableExists('base_ai_emp_journal')) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT ID, EMPLOYEE_ID, CYCLE_ID, ENTRY_TYPE, NEWS_ID, TITLE, SUMMARY_MD, RUNTIME_LABEL, CREATED_AT
             FROM base_ai_emp_journal WHERE ID = ? LIMIT 1'
        );
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /** @return list<array<string,mixed>> */
    public static function list(int $employeeId, int $limit = 30, int $sinceTs = 0): array
    {
        if (!Database::tableExists('base_ai_emp_journal')) {
            return [];
        }
        $st = Database::pdo()->prepare(
            'SELECT ID, CYCLE_ID, ENTRY_TYPE, NEWS_ID, TITLE, SUMMARY_MD, RUNTIME_LABEL, CREATED_AT
             FROM base_ai_emp_journal WHERE EMPLOYEE_ID = ? AND CREATED_AT >= ?
             ORDER BY CREATED_AT DESC, ID DESC LIMIT ' . AiEmpSupport::int($limit, 1, 200, 30)
        );
        $st->execute([$employeeId, max(0, $sinceTs)]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
}
