<?php
declare(strict_types=1);

/**
 * Delivery "one by one": a step at a time, the next channel after a failure or a timeout.
 *
 * A plain message ends once it is delivered. A question (TASK_ID > 0) also moves on when it was delivered
 * but nobody pressed a button for `answer_wait_min`; an answer stops the run (stopByTask).
 * OPTS_JSON keeps the recipient, buttons and channel texts of the first step for the later ones.
 */
final class NotifyCascade
{
    public static function tableReady(): bool
    {
        return Database::tableExists('base_notify_cascade');
    }

    /**
     * @param array<string,mixed> $rule
     * @param array<string,mixed> $rcpt from NotifyTargets
     * @param list<string> $steps
     * @param array<string,mixed> $p
     * @param array<string,mixed> $o options of NotifyChannels::deliver
     * @return list<array<string,mixed>>
     */
    public static function start(array $rule, array $rcpt, array $steps, string $text, array $p, array $o): array
    {
        $steps = array_values(array_filter($steps, static fn ($s) => in_array($s, NotifyRulesRepository::CHANNELS, true)));
        if ($steps === [] || !self::tableReady()) {
            $rcpt['channels'] = $steps !== [] ? $steps : ['bot'];
            $rcpt['strategy'] = 'first_available';
            return NotifyChannels::deliver($rcpt, $text, $o);
        }
        $dedupe = substr(
            'c:' . (int)$rule['id'] . ':' . $rcpt['rcpt_kind'] . ':' . $rcpt['rcpt_id'] . ':' . $p['entity'] . ':' . $p['entity_id'] . ':' . (string)($o['dedupe'] ?? ''),
            0,
            191
        );
        // One run per recipient and occasion, whatever its state: a repeated tick must not start it again.
        if (self::findByDedupe($dedupe) !== null) {
            return [];
        }
        $now = time();
        $cols = 'RULE_ID, EVENT, ENTITY, ENTITY_ID, CLIENT_ID, TASK_ID, STEPS_JSON, STEP_INDEX, STATUS, WAIT_SEC, NEXT_TS, TEXT, DEDUPE_KEY, DTCREATE, DTUPDATE';
        $vals = [
            (int)$rule['id'], $p['event'], $p['entity'], $p['entity_id'], $p['client_id'], (int)($o['task_id'] ?? 0),
            json_encode($steps, JSON_UNESCAPED_UNICODE), 0, 'pending', NotifyConfig::cascadeWaitSec(), $now, $text, $dedupe, $now, $now,
        ];
        if (Database::columnExists('base_notify_cascade', 'OPTS_JSON')) {
            $cols .= ', OPTS_JSON';
            $vals[] = json_encode(
                ['rcpt' => $rcpt, 'buttons' => $o['buttons'] ?? null, 'images' => $o['images'] ?? null, 'texts' => $o['texts'] ?? []],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
        }
        Database::pdo()->prepare(
            'INSERT IGNORE INTO base_notify_cascade (' . $cols . ') VALUES (' . implode(',', array_fill(0, count($vals), '?')) . ')'
        )->execute($vals);
        $id = (int)Database::pdo()->lastInsertId();
        return $id > 0 ? self::fireStep($id, $rcpt, $o) : [];
    }

    /** @return int advanced runs */
    public static function tick(int $limit = 50): int
    {
        if (!self::tableReady()) {
            return 0;
        }
        $n = 0;
        $st = Database::pdo()->prepare(
            "SELECT * FROM base_notify_cascade WHERE STATUS IN ('pending','waiting') AND NEXT_TS <= ? ORDER BY ID ASC LIMIT " . (int)$limit
        );
        $st->execute([time()]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            self::advance($row);
            $n++;
        }
        return $n;
    }

    public static function stopByTask(int $taskId, string $reason = 'answered'): void
    {
        if ($taskId < 1 || !self::tableReady()) {
            return;
        }
        Database::pdo()->prepare(
            "UPDATE base_notify_cascade SET STATUS = 'stopped', DTUPDATE = ? WHERE TASK_ID = ? AND STATUS IN ('pending','waiting')"
        )->execute([time(), $taskId]);
    }

    public static function stopByEntity(string $entity, int $entityId): void
    {
        if ($entity === '' || $entityId < 1 || !self::tableReady()) {
            return;
        }
        Database::pdo()->prepare(
            "UPDATE base_notify_cascade SET STATUS = 'stopped', DTUPDATE = ? WHERE ENTITY = ? AND ENTITY_ID = ? AND STATUS IN ('pending','waiting')"
        )->execute([time(), $entity, $entityId]);
    }

    /** @param array<string,mixed> $row */
    private static function advance(array $row): void
    {
        $id = (int)$row['ID'];
        $steps = self::steps($row);
        $idx = (int)$row['STEP_INDEX'];
        $taskId = (int)$row['TASK_ID'];
        $task = $taskId > 0 ? NotifyTasksRepository::find($taskId) : null;
        if ($taskId > 0 && ($task === null || (string)$task['STATUS'] !== 'pending')) {
            self::mark($id, 'stopped', $idx, 0);
            return;
        }
        $last = $idx + 1 >= count($steps);
        if (self::stepStatus($row, (string)($steps[$idx] ?? '')) === 'sent') {
            if ($taskId < 1 || $last) {
                self::mark($id, 'done', $idx, 0);
                return;
            }
            $askAgain = (int)$row['DTUPDATE'] + NotifyConfig::answerWaitSec();
            if ($askAgain > time()) {
                // DTUPDATE stays the moment the step left, so the wait is counted once.
                Database::pdo()->prepare("UPDATE base_notify_cascade SET STATUS='waiting', NEXT_TS=? WHERE ID=?")->execute([$askAgain, $id]);
                return;
            }
        }
        if ($last) {
            self::mark($id, 'failed', $idx, 0);
            return;
        }
        self::mark($id, 'pending', $idx + 1, time());
        $saved = json_decode((string)($row['OPTS_JSON'] ?? ''), true);
        $saved = is_array($saved) ? $saved : [];
        $rcpt = is_array($saved['rcpt'] ?? null) ? $saved['rcpt'] : [
            'rcpt_kind' => 'client',
            'rcpt_id' => (string)(int)$row['CLIENT_ID'],
            'client_id' => (int)$row['CLIENT_ID'],
        ];
        $rule = NotifyRulesRepository::find((int)$row['RULE_ID']);
        $o = [
            'rule_id' => (int)$row['RULE_ID'],
            'event' => (string)$row['EVENT'],
            'entity' => (string)$row['ENTITY'],
            'entity_id' => (int)$row['ENTITY_ID'],
            'client_id' => (int)$row['CLIENT_ID'],
            'task_id' => $taskId,
            'dedupe' => 'c' . $id . ':s' . ($idx + 1),
            'dtsend' => NotifyEngine::quietUntil($rule ?? [], (string)$rcpt['rcpt_kind']),
            'texts' => is_array($saved['texts'] ?? null) ? $saved['texts'] : [],
        ];
        foreach (['buttons', 'images'] as $k) {
            if (is_array($saved[$k] ?? null)) {
                $o[$k] = $saved[$k];
            }
        }
        self::fireStep($id, $rcpt, $o);
    }

    /**
     * @param array<string,mixed> $rcpt
     * @param array<string,mixed> $o
     * @return list<array<string,mixed>>
     */
    private static function fireStep(int $id, array $rcpt, array $o): array
    {
        $row = self::find($id);
        if ($row === null) {
            return [];
        }
        $idx = (int)$row['STEP_INDEX'];
        $channel = (string)(self::steps($row)[$idx] ?? '');
        if ($channel === '') {
            self::mark($id, 'failed', $idx, 0);
            return [];
        }
        $rcpt['channels'] = [$channel];
        $rcpt['strategy'] = 'all';
        if (in_array($channel, ['sms', 'email'], true)) {
            unset($o['buttons']);
        }
        $results = NotifyChannels::deliver($rcpt, (string)$row['TEXT'], $o);
        $accepted = array_filter($results, static fn ($r) => in_array($r['status'] ?? '', ['queued', 'sent'], true));
        if ($accepted !== []) {
            // A message held by quiet hours leaves later: the pause starts from that moment.
            $from = max(time(), (int)($o['dtsend'] ?? 0));
            self::mark($id, 'waiting', $idx, $from + (int)$row['WAIT_SEC'], $from);
        } else {
            self::advance(array_merge($row, ['STATUS' => 'pending']));
        }
        return $results;
    }

    /** @param array<string,mixed> $row @return list<string> */
    private static function steps(array $row): array
    {
        $steps = json_decode((string)($row['STEPS_JSON'] ?? ''), true);
        return is_array($steps) ? array_values(array_map('strval', $steps)) : [];
    }

    /** @param array<string,mixed> $row */
    private static function stepStatus(array $row, string $channel): string
    {
        if ($channel === '' || !Database::tableExists('base_notify_deliveries')) {
            return 'error';
        }
        $saved = json_decode((string)($row['OPTS_JSON'] ?? ''), true);
        $rcptId = (string)($saved['rcpt']['rcpt_id'] ?? (int)$row['CLIENT_ID']);
        $st = Database::pdo()->prepare(
            'SELECT STATUS FROM base_notify_deliveries
             WHERE RULE_ID = ? AND ENTITY = ? AND ENTITY_ID = ? AND RCPT_ID = ? AND CHANNEL = ? AND TASK_ID = ? AND DTCREATE >= ?
             ORDER BY ID DESC LIMIT 1'
        );
        $st->execute([
            (int)$row['RULE_ID'], (string)$row['ENTITY'], (int)$row['ENTITY_ID'], $rcptId, $channel, (int)$row['TASK_ID'], (int)$row['DTCREATE'],
        ]);
        return (string)($st->fetchColumn() ?: '');
    }

    private static function mark(int $id, string $status, int $idx, int $next, int $at = 0): void
    {
        Database::pdo()->prepare(
            'UPDATE base_notify_cascade SET STATUS=?, STEP_INDEX=?, NEXT_TS=?, DTUPDATE=? WHERE ID=?'
        )->execute([$status, $idx, $next, $at > 0 ? $at : time(), $id]);
    }

    /** @return array<string,mixed>|null */
    private static function find(int $id): ?array
    {
        $st = Database::pdo()->prepare('SELECT * FROM base_notify_cascade WHERE ID = ?');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /** @return array<string,mixed>|null */
    private static function findByDedupe(string $key): ?array
    {
        $st = Database::pdo()->prepare('SELECT * FROM base_notify_cascade WHERE DEDUPE_KEY = ?');
        $st->execute([$key]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }
}
