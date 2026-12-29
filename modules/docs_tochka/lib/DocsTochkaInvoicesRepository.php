<?php
declare(strict_types=1);

final class DocsTochkaInvoicesRepository
{
    public static function ready(): bool
    {
        return Database::tableExists('base_docs_tochka_invoices');
    }

    /** @return array<string,mixed>|null */
    public static function findByInstance(int $instanceId): ?array
    {
        if ($instanceId < 1 || !self::ready()) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT ID AS id, ID_INSTANCE AS id_instance, ID_CONNECTION AS id_connection,
                    DOCUMENT_ID AS document_id, STATUS AS status, PAYMENT_STATUS AS payment_status,
                    NDS_KIND AS nds_kind, TOTAL_AMOUNT AS total_amount, TOTAL_NDS AS total_nds,
                    META_JSON AS meta_json, LAST_ERROR AS last_error,
                    DT_CREATE AS dt_create, DT_UPDATE AS dt_update
             FROM base_docs_tochka_invoices WHERE ID_INSTANCE = ? LIMIT 1'
        );
        $st->execute([$instanceId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** @return list<array<string,mixed>> */
    public static function recent(int $limit = 50): array
    {
        if (!self::ready()) {
            return [];
        }
        $st = Database::pdo()->query(
            'SELECT ID_INSTANCE AS id_instance, DOCUMENT_ID AS document_id, STATUS AS status,
                    PAYMENT_STATUS AS payment_status, TOTAL_AMOUNT AS total_amount,
                    LAST_ERROR AS last_error, DT_UPDATE AS dt_update
             FROM base_docs_tochka_invoices
             ORDER BY DT_UPDATE DESC, ID DESC
             LIMIT ' . max(1, min(200, $limit))
        );
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public static function statusLabel(string $status): string
    {
        $known = ['created', 'error', 'payment_waiting', 'payment_paid', 'payment_expired'];
        return in_array($status, $known, true) ? t('docs_tochka.invoice_status.' . $status) : $status;
    }

    /**
     * @param array{
     *   id_instance:int,id_connection?:int,document_id?:string,status?:string,
     *   payment_status?:string,nds_kind?:string,total_amount?:float,total_nds?:float,
     *   meta?:array<string,mixed>|null,last_error?:string
     * } $data
     */
    public static function upsert(array $data): void
    {
        if (!self::ready()) {
            throw new RuntimeException('docs_tochka table missing');
        }
        $instanceId = (int)$data['id_instance'];
        if ($instanceId < 1) {
            throw new InvalidArgumentException('id_instance');
        }
        $now = time();
        $existing = self::findByInstance($instanceId);
        $meta = $data['meta'] ?? null;
        $metaJson = $meta === null ? null : (string)json_encode($meta, JSON_UNESCAPED_UNICODE);
        if ($existing === null) {
            $st = Database::pdo()->prepare(
                'INSERT INTO base_docs_tochka_invoices
                 (ID_INSTANCE, ID_CONNECTION, DOCUMENT_ID, STATUS, PAYMENT_STATUS, NDS_KIND,
                  TOTAL_AMOUNT, TOTAL_NDS, META_JSON, LAST_ERROR, DT_CREATE, DT_UPDATE)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?)'
            );
            $st->execute([
                $instanceId,
                (int)($data['id_connection'] ?? 0),
                (string)($data['document_id'] ?? ''),
                (string)($data['status'] ?? ''),
                (string)($data['payment_status'] ?? ''),
                (string)($data['nds_kind'] ?? ''),
                round((float)($data['total_amount'] ?? 0), 2),
                round((float)($data['total_nds'] ?? 0), 2),
                $metaJson,
                mb_substr((string)($data['last_error'] ?? ''), 0, 500),
                $now,
                $now,
            ]);
            return;
        }
        $st = Database::pdo()->prepare(
            'UPDATE base_docs_tochka_invoices SET
                ID_CONNECTION = ?, DOCUMENT_ID = ?, STATUS = ?, PAYMENT_STATUS = ?, NDS_KIND = ?,
                TOTAL_AMOUNT = ?, TOTAL_NDS = ?, META_JSON = ?, LAST_ERROR = ?, DT_UPDATE = ?
             WHERE ID_INSTANCE = ?'
        );
        $st->execute([
            (int)($data['id_connection'] ?? (int)$existing['id_connection']),
            (string)($data['document_id'] ?? (string)$existing['document_id']),
            (string)($data['status'] ?? (string)$existing['status']),
            (string)($data['payment_status'] ?? (string)$existing['payment_status']),
            (string)($data['nds_kind'] ?? (string)$existing['nds_kind']),
            round((float)($data['total_amount'] ?? (float)$existing['total_amount']), 2),
            round((float)($data['total_nds'] ?? (float)$existing['total_nds']), 2),
            $metaJson !== null ? $metaJson : $existing['meta_json'],
            mb_substr((string)($data['last_error'] ?? ''), 0, 500),
            $now,
            $instanceId,
        ]);
    }
}
