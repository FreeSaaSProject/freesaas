<?php
declare(strict_types=1);

/** Versioned history for persona, instructions, memory, skills and KB (base_ai_emp_revisions). */
final class AiEmpRevisions
{
    /**
     * @param array<string,mixed> $snapshotJson
     */
    public static function record(
        int $employeeId,
        string $kind,
        int $entityId,
        int $version,
        string $md,
        array $snapshotJson,
        int $changedByUserId,
        string $source,
        string $note = ''
    ): void {
        if (!Database::tableExists('base_ai_emp_revisions')) {
            return;
        }
        Database::pdo()->prepare(
            'INSERT INTO base_ai_emp_revisions
             (EMPLOYEE_ID, ENTITY_KIND, ENTITY_ID, VERSION, SNAPSHOT_JSON, SNAPSHOT_MD, CHANGED_BY_USER_ID,
              CHANGE_SOURCE, CHANGE_NOTE, CREATED_AT)
             VALUES (?,?,?,?,?,?,?,?,?,?)'
        )->execute([
            $employeeId,
            $kind,
            max(0, $entityId),
            max(1, $version),
            AiEmpSupport::json($snapshotJson),
            $md,
            $changedByUserId,
            $source,
            mb_substr($note, 0, 255, 'UTF-8'),
            AiEmpSupport::now(),
        ]);
    }

    /** @return list<array<string,mixed>> */
    public static function list(int $employeeId, string $kind, int $entityId = 0, int $limit = 50): array
    {
        if (!Database::tableExists('base_ai_emp_revisions')) {
            return [];
        }
        $st = Database::pdo()->prepare(
            'SELECT ID, ENTITY_KIND, ENTITY_ID, VERSION, CHANGED_BY_USER_ID, CHANGE_SOURCE, CHANGE_NOTE, CREATED_AT
             FROM base_ai_emp_revisions
             WHERE EMPLOYEE_ID = ? AND ENTITY_KIND = ? AND ENTITY_ID = ?
             ORDER BY VERSION DESC, ID DESC LIMIT ' . AiEmpSupport::int($limit, 1, 200, 50)
        );
        $st->execute([$employeeId, $kind, max(0, $entityId)]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @return array<string,mixed>|null */
    public static function find(int $employeeId, string $kind, int $entityId, int $version): ?array
    {
        $st = Database::pdo()->prepare(
            'SELECT * FROM base_ai_emp_revisions
             WHERE EMPLOYEE_ID = ? AND ENTITY_KIND = ? AND ENTITY_ID = ? AND VERSION = ? LIMIT 1'
        );
        $st->execute([$employeeId, $kind, max(0, $entityId), $version]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }
}
