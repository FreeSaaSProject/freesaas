<?php
declare(strict_types=1);

/**
 * Shared insert and retention for base_journal + base_journal_detail.
 */
final class JournalStore
{
    public static function ready(): bool
    {
        try {
            return Database::tableExists('base_journal') && Database::tableExists('base_journal_detail');
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * @param array{created_at?:string,stream:string,actor:string,user_id?:int,type:string,severity?:string,ok?:int,uid?:?string} $journal
     * @param array<string,mixed> $detail
     */
    public static function insert(array $journal, array $detail): int
    {
        if (!self::ready()) {
            return 0;
        }
        $stream = (string)($journal['stream'] ?? '');
        if (!in_array($stream, ['security', 'agent', 'activity'], true)) {
            return 0;
        }
        $actor = (string)($journal['actor'] ?? 'human');
        if (!in_array($actor, ['human', 'agent', 'agent_token', 'system'], true)) {
            $actor = 'human';
        }
        $sev = (string)($journal['severity'] ?? 'info');
        $sev = in_array($sev, ['info', 'warn', 'alert'], true) ? $sev : 'info';
        $uid = isset($journal['uid']) ? trim((string)$journal['uid']) : '';
        $created = (string)($journal['created_at'] ?? '');
        $pdo = Database::pdo();
        if ($created === '') {
            $st = $pdo->prepare(
                'INSERT INTO `base_journal` (`created_at`, `stream`, `actor`, `user_id`, `type`, `severity`, `ok`, `uid`)
                 VALUES (NOW(), ?, ?, ?, ?, ?, ?, ?)'
            );
            $st->execute([
                $stream,
                $actor,
                max(0, (int)($journal['user_id'] ?? 0)),
                substr((string)$journal['type'], 0, 64),
                $sev,
                !empty($journal['ok']) || !array_key_exists('ok', $journal) ? 1 : 0,
                $uid !== '' ? $uid : null,
            ]);
        } else {
            $st = $pdo->prepare(
                'INSERT INTO `base_journal` (`created_at`, `stream`, `actor`, `user_id`, `type`, `severity`, `ok`, `uid`)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $st->execute([
                $created,
                $stream,
                $actor,
                max(0, (int)($journal['user_id'] ?? 0)),
                substr((string)$journal['type'], 0, 64),
                $sev,
                !empty($journal['ok']) || !array_key_exists('ok', $journal) ? 1 : 0,
                $uid !== '' ? $uid : null,
            ]);
        }
        $id = (int)$pdo->lastInsertId();
        if ($id < 1) {
            return 0;
        }
        $pdo->prepare(
            'INSERT INTO `base_journal_detail`
                (`journal_id`, `ip`, `subject`, `data_json`, `agent_label`, `op_id`, `method`, `path`,
                 `side_effect`, `error_code`, `meta_json`, `duration_ms`, `target_id`, `op`, `entity_id`, `cnt`, `channel`)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $id,
            substr((string)($detail['ip'] ?? ''), 0, 45),
            substr((string)($detail['subject'] ?? ''), 0, 190),
            $detail['data_json'] ?? null,
            substr((string)($detail['agent_label'] ?? ''), 0, 190),
            substr((string)($detail['op_id'] ?? ''), 0, 190),
            substr((string)($detail['method'] ?? ''), 0, 10),
            substr((string)($detail['path'] ?? ''), 0, 255),
            substr((string)($detail['side_effect'] ?? ''), 0, 8),
            substr((string)($detail['error_code'] ?? ''), 0, 190),
            $detail['meta_json'] ?? null,
            max(0, (int)($detail['duration_ms'] ?? 0)),
            max(0, (int)($detail['target_id'] ?? 0)),
            max(0, (int)($detail['op'] ?? 0)),
            max(0, (int)($detail['entity_id'] ?? 0)),
            max(1, (int)($detail['cnt'] ?? 1)),
            max(0, (int)($detail['channel'] ?? 0)),
        ]);

        return $id;
    }

    /** Delete journal rows of one stream older than $days, with their details. */
    public static function purgeStream(string $stream, int $days): int
    {
        if (!self::ready() || !in_array($stream, ['security', 'agent', 'activity'], true)) {
            return 0;
        }
        $days = max(1, $days);
        $pdo = Database::pdo();
        $total = 0;
        for ($i = 0; $i < 20; $i++) {
            $st = $pdo->prepare(
                'SELECT `id` FROM `base_journal`
                 WHERE `stream` = ? AND `created_at` < DATE_SUB(NOW(), INTERVAL ' . $days . ' DAY)
                 ORDER BY `id` ASC LIMIT 5000'
            );
            $st->execute([$stream]);
            $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []);
            if ($ids === []) {
                break;
            }
            $in = implode(',', $ids);
            $pdo->exec('DELETE FROM `base_journal_detail` WHERE `journal_id` IN (' . $in . ')');
            $pdo->exec('DELETE FROM `base_journal` WHERE `id` IN (' . $in . ')');
            $total += count($ids);
            if (count($ids) < 5000) {
                break;
            }
        }

        return $total;
    }
}
