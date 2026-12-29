<?php
declare(strict_types=1);

final class DocsTochkaClosingRepository
{
    public const KINDS = ['act', 'upd'];

    private const COLS = 'ID_INSTANCE AS id_instance, KIND AS kind, DOCUMENT_ID AS document_id,
        PARENT_DOCUMENT_ID AS parent_document_id, CUSTOMER_CODE AS customer_code,
        DOC_NUMBER AS doc_number, DOC_DATE AS doc_date, TOTAL_AMOUNT AS total_amount,
        DT_CREATE AS dt_create, DT_UPDATE AS dt_update';

    public static function ready(): bool
    {
        return Database::tableExists('base_docs_tochka_closing');
    }

    /** @return array<string,mixed>|null */
    public static function find(int $instanceId, string $kind): ?array
    {
        if ($instanceId < 1 || !self::ready()) {
            return null;
        }
        $st = Database::pdo()->prepare('SELECT ' . self::COLS . ' FROM base_docs_tochka_closing WHERE ID_INSTANCE = ? AND KIND = ? LIMIT 1');
        $st->execute([$instanceId, $kind]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** @return array<string,array<string,mixed>> keyed by kind */
    public static function forInstance(int $instanceId): array
    {
        if ($instanceId < 1 || !self::ready()) {
            return [];
        }
        $st = Database::pdo()->prepare('SELECT ' . self::COLS . ' FROM base_docs_tochka_closing WHERE ID_INSTANCE = ? ORDER BY KIND');
        $st->execute([$instanceId]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $out[(string)$row['kind']] = $row;
        }
        return $out;
    }

    /** @return list<array<string,mixed>> */
    public static function recent(int $limit = 50): array
    {
        if (!self::ready()) {
            return [];
        }
        $st = Database::pdo()->query(
            'SELECT ' . self::COLS . ' FROM base_docs_tochka_closing ORDER BY DT_UPDATE DESC, ID DESC LIMIT ' . max(1, min(200, $limit))
        );
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @param array<string,mixed> $data */
    public static function save(int $instanceId, string $kind, array $data): void
    {
        $now = time();
        Database::pdo()->prepare(
            'INSERT INTO base_docs_tochka_closing
             (ID_INSTANCE, KIND, DOCUMENT_ID, PARENT_DOCUMENT_ID, CUSTOMER_CODE, DOC_NUMBER, DOC_DATE, TOTAL_AMOUNT, DT_CREATE, DT_UPDATE)
             VALUES (?,?,?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE DOCUMENT_ID = VALUES(DOCUMENT_ID), PARENT_DOCUMENT_ID = VALUES(PARENT_DOCUMENT_ID),
               CUSTOMER_CODE = VALUES(CUSTOMER_CODE), DOC_NUMBER = VALUES(DOC_NUMBER), DOC_DATE = VALUES(DOC_DATE),
               TOTAL_AMOUNT = VALUES(TOTAL_AMOUNT), DT_UPDATE = VALUES(DT_UPDATE)'
        )->execute([
            $instanceId,
            $kind,
            (string)$data['document_id'],
            (string)($data['parent_document_id'] ?? ''),
            (string)$data['customer_code'],
            mb_substr((string)$data['doc_number'], 0, 64),
            (string)$data['doc_date'],
            round((float)$data['total_amount'], 2),
            $now,
            $now,
        ]);
    }

    public static function delete(int $instanceId, string $kind): void
    {
        Database::pdo()->prepare('DELETE FROM base_docs_tochka_closing WHERE ID_INSTANCE = ? AND KIND = ?')
            ->execute([$instanceId, $kind]);
    }
}
