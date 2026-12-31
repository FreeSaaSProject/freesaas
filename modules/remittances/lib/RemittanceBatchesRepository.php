<?php
declare(strict_types=1);

/**
 * Copyright (C) 2026 Ilya Kleshnin
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

final class RemittanceBatchesRepository
{
    public static function tableReady(): bool
    {
        return Database::tableExists('base_remittance_batches');
    }

    public static function ackReady(): bool
    {
        return self::tableReady()
            && Database::columnExists('base_remittance_batches', 'ACK')
            && Database::columnExists('base_remittance_batches', 'ACK_FINGERPRINT');
    }

    private static function selectSql(): string
    {
        $ack = self::ackReady()
            ? ', ACK AS ack, ACK_FINGERPRINT AS ack_fingerprint'
            : ', 0 AS ack, \'\' AS ack_fingerprint';
        return 'ID AS id, ID_AGREEMENT AS agreement_id, ID_MOVE AS move_id, ID_FEE_MOVE AS fee_move_id,
                    PERIOD_FROM AS period_from, PERIOD_TO AS period_to,
                    GROSS AS gross, FEE AS fee, NET AS net, EXPECTED AS expected,
                    DELTA_GROSS AS delta_gross, DELTA_NET AS delta_net,
                    STATUS AS status, PARSE_ERROR AS parse_error, IGNORED AS ignored,
                    DT_CREATE AS dt_create, DT_UPDATE AS dt_update' . $ack;
    }

    public static function findByMoveId(int $moveId): ?array
    {
        if ($moveId < 1 || !self::tableReady()) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT ' . self::selectSql() . '
             FROM base_remittance_batches WHERE ID_MOVE = ? LIMIT 1'
        );
        $st->execute([$moveId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ? self::cast($row) : null;
    }

    /**
     * @param list<int> $moveIds
     * @return array<int,array<string,mixed>> move_id => batch
     */
    public static function byMoveIds(array $moveIds): array
    {
        $moveIds = array_values(array_unique(array_filter(array_map('intval', $moveIds), static fn (int $i): bool => $i > 0)));
        if ($moveIds === [] || !self::tableReady()) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($moveIds), '?'));
        $st = Database::pdo()->prepare(
            'SELECT ' . self::selectSql() . " FROM base_remittance_batches WHERE ID_MOVE IN ($ph)"
        );
        $st->execute($moveIds);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $cast = self::cast($row);
            $out[(int)$cast['move_id']] = $cast;
        }
        return $out;
    }

    /**
     * Refresh parse/totals for a move. Does **not** change ID_FEE_MOVE on UPDATE —
     * that link is only written via setFeeMoveId() (or INSERT default 0) so a concurrent
     * sync cannot wipe a fee move that postForMove just bound.
     *
     * @param array<string,mixed> $data
     */
    public static function upsertForMove(int $moveId, array $data): int
    {
        $existing = self::findByMoveId($moveId);
        $now = time();
        $pdo = Database::pdo();
        if ($existing !== null) {
            $st = $pdo->prepare(
                'UPDATE base_remittance_batches SET
                 ID_AGREEMENT=?, ID_MOVE=?, PERIOD_FROM=?, PERIOD_TO=?,
                 GROSS=?, FEE=?, NET=?, EXPECTED=?, DELTA_GROSS=?, DELTA_NET=?,
                 STATUS=?, PARSE_ERROR=?, IGNORED=?, DT_UPDATE=?
                 WHERE ID=?'
            );
            $st->execute([
                (int)($data['agreement_id'] ?? 0),
                $moveId,
                $data['period_from'] ?? null,
                $data['period_to'] ?? null,
                round((float)($data['gross'] ?? 0), 2),
                round((float)($data['fee'] ?? 0), 2),
                round((float)($data['net'] ?? 0), 2),
                round((float)($data['expected'] ?? 0), 2),
                round((float)($data['delta_gross'] ?? 0), 2),
                round((float)($data['delta_net'] ?? 0), 2),
                (string)($data['status'] ?? 'unparsed'),
                mb_substr((string)($data['parse_error'] ?? ''), 0, 512),
                !empty($data['ignored']) ? 1 : (int)($existing['ignored'] ?? 0),
                $now,
                (int)$existing['id'],
            ]);
            return (int)$existing['id'];
        }
        $st = $pdo->prepare(
            'INSERT INTO base_remittance_batches
             (ID_AGREEMENT, ID_MOVE, ID_FEE_MOVE, PERIOD_FROM, PERIOD_TO,
              GROSS, FEE, NET, EXPECTED, DELTA_GROSS, DELTA_NET,
              STATUS, PARSE_ERROR, IGNORED, DT_CREATE, DT_UPDATE)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
        );
        $st->execute([
            (int)($data['agreement_id'] ?? 0),
            $moveId,
            0,
            $data['period_from'] ?? null,
            $data['period_to'] ?? null,
            round((float)($data['gross'] ?? 0), 2),
            round((float)($data['fee'] ?? 0), 2),
            round((float)($data['net'] ?? 0), 2),
            round((float)($data['expected'] ?? 0), 2),
            round((float)($data['delta_gross'] ?? 0), 2),
            round((float)($data['delta_net'] ?? 0), 2),
            (string)($data['status'] ?? 'unparsed'),
            mb_substr((string)($data['parse_error'] ?? ''), 0, 512),
            !empty($data['ignored']) ? 1 : 0,
            $now,
            $now,
        ]);
        return (int)$pdo->lastInsertId();
    }

    public static function setIgnored(int $moveId, bool $ignored): void
    {
        $batch = self::findByMoveId($moveId);
        if ($batch === null) {
            return;
        }
        $st = Database::pdo()->prepare(
            'UPDATE base_remittance_batches SET IGNORED = ?, STATUS = ?, DT_UPDATE = ? WHERE ID = ?'
        );
        $status = $ignored ? 'ignored' : (string)$batch['status'];
        if ($ignored) {
            $status = 'ignored';
        } elseif ($status === 'ignored') {
            $status = 'ok';
        }
        $st->execute([$ignored ? 1 : 0, $status, time(), (int)$batch['id']]);
    }

    /** Bind fee move once; returns false if already set (lost race). */
    public static function setFeeMoveId(int $batchId, int $feeMoveId): bool
    {
        if ($batchId < 1 || $feeMoveId < 1) {
            return false;
        }
        $st = Database::pdo()->prepare(
            'UPDATE base_remittance_batches
             SET ID_FEE_MOVE = ?, DT_UPDATE = ?
             WHERE ID = ? AND (ID_FEE_MOVE IS NULL OR ID_FEE_MOVE = 0)'
        );
        $st->execute([$feeMoveId, time(), $batchId]);
        return $st->rowCount() > 0;
    }

    public static function fingerprint(array $batch): string
    {
        return (string)($batch['status'] ?? '')
            . '|' . number_format((float)($batch['delta_gross'] ?? 0), 2, '.', '')
            . '|' . number_format((float)($batch['delta_net'] ?? 0), 2, '.', '');
    }

    public static function setAck(int $moveId, bool $acked): void
    {
        if (!self::ackReady()) {
            throw new RuntimeException(t('remittances.err.ack_schema'));
        }
        $batch = self::findByMoveId($moveId);
        if ($batch === null) {
            throw new InvalidArgumentException(t('remittances.err.no_batch'));
        }
        $status = (string)($batch['status'] ?? '');
        if ($acked && ((int)($batch['ignored'] ?? 0) > 0 || !in_array($status, ['mismatch', 'unparsed'], true))) {
            throw new InvalidArgumentException(t('remittances.err.ack_not_needed'));
        }
        $st = Database::pdo()->prepare(
            'UPDATE base_remittance_batches
             SET ACK = ?, ACK_FINGERPRINT = ?, DT_UPDATE = ?
             WHERE ID = ?'
        );
        $st->execute([
            $acked ? 1 : 0,
            $acked ? self::fingerprint($batch) : '',
            time(),
            (int)$batch['id'],
        ]);
    }

    /**
     * @param list<int> $moveIds
     * @return array{done:int,skipped:list<array{id:int,reason:string}>}
     */
    public static function setAckByIds(array $moveIds, bool $acked): array
    {
        $done = 0;
        $skipped = [];
        foreach ($moveIds as $moveId) {
            $moveId = (int)$moveId;
            if ($moveId < 1) {
                continue;
            }
            try {
                if ($acked && self::findByMoveId($moveId) === null) {
                    RemittanceReconcile::syncMove($moveId, null, true, false);
                }
                self::setAck($moveId, $acked);
                $done++;
            } catch (Throwable $e) {
                $skipped[] = ['id' => $moveId, 'reason' => $e->getMessage()];
            }
        }
        return ['done' => $done, 'skipped' => $skipped];
    }

    /** Empty string = this move can be acknowledged. */
    public static function ackBlockReason(int $moveId): string
    {
        if ($moveId < 1) {
            return t('remittances.err.no_batch');
        }
        if (!self::ackReady()) {
            return t('remittances.err.ack_schema');
        }
        $batch = self::findByMoveId($moveId);
        if ($batch === null) {
            RemittanceReconcile::syncMove($moveId, null, true, false);
            $batch = self::findByMoveId($moveId);
        }
        if ($batch === null) {
            return t('remittances.err.no_batch');
        }
        if ((int)($batch['ignored'] ?? 0) > 0) {
            return t('remittances.err.ack_not_needed');
        }
        $status = (string)($batch['status'] ?? '');
        if (!in_array($status, ['mismatch', 'unparsed'], true)) {
            return t('remittances.err.ack_not_needed');
        }
        if ((int)($batch['ack'] ?? 0) > 0) {
            return t('remittances.err.ack_already');
        }
        return '';
    }

    /** Drop acknowledgement when a later recalc changes status or deltas. */
    public static function syncAck(int $moveId): void
    {
        if (!self::ackReady()) {
            return;
        }
        $batch = self::findByMoveId($moveId);
        if ($batch === null || (int)($batch['ack'] ?? 0) < 1) {
            return;
        }
        $status = (string)($batch['status'] ?? '');
        $keep = (int)($batch['ignored'] ?? 0) < 1
            && in_array($status, ['mismatch', 'unparsed'], true)
            && (string)($batch['ack_fingerprint'] ?? '') === self::fingerprint($batch);
        if ($keep) {
            return;
        }
        $st = Database::pdo()->prepare(
            'UPDATE base_remittance_batches SET ACK = 0, ACK_FINGERPRINT = \'\', DT_UPDATE = ? WHERE ID = ?'
        );
        $st->execute([time(), (int)$batch['id']]);
    }

    /**
     * $kind: 1=need review, 2=mismatch, 3=unparsed, 4=acknowledged.
     */
    public static function reviewWhere(int $kind, string $alias = 'm'): array
    {
        $a = preg_replace('/[^a-zA-Z0-9_]/', '', $alias) ?: 'm';
        if (!self::tableReady() || !in_array($kind, [1, 2, 3, 4], true)) {
            return ['sql' => '0=1', 'params' => []];
        }
        $ackSql = self::ackReady() ? ' AND IFNULL(b.ACK, 0) = 0' : '';
        $ackedSql = self::ackReady() ? ' AND IFNULL(b.ACK, 0) = 1' : ' AND 0=1';
        if ($kind === 4) {
            $sql = "EXISTS (
                SELECT 1 FROM base_remittance_batches b
                WHERE b.ID_MOVE = {$a}.ID AND b.IGNORED = 0
                  AND b.STATUS IN ('mismatch','unparsed'){$ackedSql}
            )";
            return ['sql' => $sql, 'params' => []];
        }
        $statusSql = $kind === 2
            ? "b.STATUS = 'mismatch'"
            : ($kind === 3 ? "b.STATUS = 'unparsed'" : "b.STATUS IN ('mismatch','unparsed')");
        $sql = "EXISTS (
            SELECT 1 FROM base_remittance_batches b
            WHERE b.ID_MOVE = {$a}.ID AND b.IGNORED = 0 AND {$statusSql}{$ackSql}
        )";
        return ['sql' => $sql, 'params' => []];
    }

    public static function countReview(int $kind = 1): int
    {
        if (!self::tableReady() || !Database::tableExists('base_account_moves')) {
            return 0;
        }
        $built = self::reviewWhere($kind, 'm');
        if ($built['sql'] === '0=1') {
            return 0;
        }
        $st = Database::pdo()->prepare(
            'SELECT COUNT(*) FROM base_account_moves m WHERE m.DELETED = 0 AND (' . $built['sql'] . ')'
        );
        $st->execute($built['params']);
        return (int)$st->fetchColumn();
    }

    /** @param array<string,mixed> $row */
    private static function cast(array $row): array
    {
        $row['id'] = (int)($row['id'] ?? 0);
        $row['agreement_id'] = (int)($row['agreement_id'] ?? 0);
        $row['move_id'] = (int)($row['move_id'] ?? 0);
        $row['fee_move_id'] = (int)($row['fee_move_id'] ?? 0);
        $row['gross'] = (float)($row['gross'] ?? 0);
        $row['fee'] = (float)($row['fee'] ?? 0);
        $row['net'] = (float)($row['net'] ?? 0);
        $row['expected'] = (float)($row['expected'] ?? 0);
        $row['delta_gross'] = (float)($row['delta_gross'] ?? 0);
        $row['delta_net'] = (float)($row['delta_net'] ?? 0);
        $row['ignored'] = (int)($row['ignored'] ?? 0);
        $row['ack'] = (int)($row['ack'] ?? 0);
        $row['ack_fingerprint'] = (string)($row['ack_fingerprint'] ?? '');
        $row['status'] = (string)($row['status'] ?? '');
        $row['parse_error'] = (string)($row['parse_error'] ?? '');
        $row['period_from'] = $row['period_from'] !== null && $row['period_from'] !== ''
            ? (string)$row['period_from'] : null;
        $row['period_to'] = $row['period_to'] !== null && $row['period_to'] !== ''
            ? (string)$row['period_to'] : null;
        return $row;
    }
}
