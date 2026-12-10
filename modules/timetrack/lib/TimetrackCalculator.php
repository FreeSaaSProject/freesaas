<?php
declare(strict_types=1);

final class TimetrackCalculator
{
    /**
     * Idempotently recalculate auto entries for a single chat from its raw events.
     * Never deletes manual/MCP entries or entries with IS_MANUAL_OVERRIDE = 1.
     */
    public static function recalcChat(int $chatId): int
    {
        $pdo = Database::pdo();
        $cStmt = $pdo->prepare('SELECT * FROM base_timetrack_chats WHERE ID = ? LIMIT 1');
        $cStmt->execute([$chatId]);
        $chat = $cStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($chat)) {
            return 0;
        }

        $userId = (int)$chat['USER_ID'];
        $projectId = (int)$chat['CURRENT_PROJECT_ID'];
        $source = (string)$chat['SOURCE'];
        $title = (string)($chat['CURRENT_WORK_TITLE'] !== '' ? $chat['CURRENT_WORK_TITLE'] : $chat['CURRENT_TITLE']);
        $excluded = (int)$chat['EXCLUDED'] === 1 ? 1 : 0;
        $needsReview = $projectId === 0 ? 1 : (int)$chat['NEEDS_REVIEW'];
        $reviewReason = $projectId === 0 ? ((string)$chat['REVIEW_REASON'] !== '' ? (string)$chat['REVIEW_REASON'] : 'unassigned') : '';

        $evStmt = $pdo->prepare('SELECT * FROM base_timetrack_raw_events WHERE CHAT_ID = ? ORDER BY EVENT_TS ASC, ID ASC');
        $evStmt->execute([$chatId]);
        $events = $evStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        // Remove previous non-overridden auto entries for this chat before rebuilding.
        $pdo->prepare("DELETE FROM base_timetrack_entries WHERE CHAT_ID = ? AND REG_METHOD = 'auto' AND IS_MANUAL_OVERRIDE = 0")->execute([$chatId]);

        $idleMaxSec = TimetrackConfig::idleGapMinutes() * 60;
        $now = gmdate('Y-m-d H:i:s');

        $genStarts = [];
        $genEnds = [];
        $subStarts = [];
        $subEnds = [];
        $turnTimeline = []; // list of ['type' => 'start'|'end', 'ts' => int, 'dt' => string, 'id' => int]

        foreach ($events as $ev) {
            $type = (string)$ev['EVENT_TYPE'];
            $ts = strtotime((string)$ev['EVENT_TS'] . ' UTC');
            if ($ts === false) {
                continue;
            }
            $gid = trim((string)$ev['GENERATION_ID']);
            $sid = trim((string)$ev['SUBAGENT_ID']);

            if ($type === 'prompt_start') {
                if ($gid !== '' && !isset($genStarts[$gid])) {
                    $genStarts[$gid] = ['ts' => $ts, 'dt' => (string)$ev['EVENT_TS'], 'id' => (int)$ev['ID']];
                }
                $turnTimeline[] = ['type' => 'start', 'ts' => $ts, 'dt' => (string)$ev['EVENT_TS'], 'id' => (int)$ev['ID']];
            } elseif ($type === 'turn_end') {
                if ($gid !== '') {
                    $genEnds[$gid] = ['ts' => $ts, 'dt' => (string)$ev['EVENT_TS'], 'id' => (int)$ev['ID']];
                }
                $turnTimeline[] = ['type' => 'end', 'ts' => $ts, 'dt' => (string)$ev['EVENT_TS'], 'id' => (int)$ev['ID']];
            } elseif ($type === 'subagent_start' && $sid !== '') {
                if (!isset($subStarts[$sid])) {
                    $subStarts[$sid] = ['ts' => $ts, 'dt' => (string)$ev['EVENT_TS'], 'id' => (int)$ev['ID']];
                }
            } elseif ($type === 'subagent_end' && $sid !== '') {
                $subEnds[$sid] = ['ts' => $ts, 'dt' => (string)$ev['EVENT_TS'], 'id' => (int)$ev['ID']];
            }
        }

        $ins = $pdo->prepare(
            "INSERT INTO base_timetrack_entries
             (USER_ID, PROJECT_ID, CHAT_ID, SOURCE, REG_METHOD, ACTOR_KIND, ACTIVITY_KIND, MEASUREMENT_METHOD,
              STARTED_TS, ENDED_TS, DURATION_SEC, TITLE, NOTE, CONTEXT_KEY, IDEMPOTENCY_KEY, SOURCE_EVENT_IDS_JSON,
              IS_MANUAL_OVERRIDE, IS_EXCLUDED, NEEDS_REVIEW, REVIEW_REASON, CREATED_BY, CREATED_AT, UPDATED_AT)
             VALUES (?, ?, ?, ?, 'auto', ?, 'coding', ?, ?, ?, ?, ?, '', '', '', ?, 0, ?, ?, ?, ?, ?, ?)"
        );

        $created = 0;

        // 1. Agent intervals (prompt_start -> turn_end by generation_id)
        foreach ($genStarts as $gid => $st) {
            if (isset($genEnds[$gid]) && $genEnds[$gid]['ts'] >= $st['ts']) {
                $dur = max(1, $genEnds[$gid]['ts'] - $st['ts']);
                $ins->execute([
                    $userId, $projectId, $chatId, $source, 'agent', 'exact',
                    $st['dt'], $genEnds[$gid]['dt'], $dur,
                    mb_substr($title, 0, 255, 'UTF-8'),
                    json_encode([$st['id'], $genEnds[$gid]['id']]),
                    $excluded, $needsReview, $reviewReason, $userId, $now, $now,
                ]);
                $created++;
            } else {
                $ins->execute([
                    $userId, $projectId, $chatId, $source, 'agent', 'incomplete',
                    $st['dt'], null, 0,
                    mb_substr($title, 0, 255, 'UTF-8'),
                    json_encode([$st['id']]),
                    $excluded, 1, 'incomplete_turn', $userId, $now, $now,
                ]);
                $created++;
            }
        }

        // 2. Subagent intervals (subagent_start -> subagent_end by subagent_id)
        foreach ($subStarts as $sid => $st) {
            if (isset($subEnds[$sid]) && $subEnds[$sid]['ts'] >= $st['ts']) {
                $dur = max(1, $subEnds[$sid]['ts'] - $st['ts']);
                $ins->execute([
                    $userId, $projectId, $chatId, $source, 'subagent', 'exact',
                    $st['dt'], $subEnds[$sid]['dt'], $dur,
                    mb_substr($title, 0, 255, 'UTF-8'),
                    json_encode([$st['id'], $subEnds[$sid]['id']]),
                    $excluded, $needsReview, $reviewReason, $userId, $now, $now,
                ]);
                $created++;
            } else {
                $ins->execute([
                    $userId, $projectId, $chatId, $source, 'subagent', 'incomplete',
                    $st['dt'], null, 0,
                    mb_substr($title, 0, 255, 'UTF-8'),
                    json_encode([$st['id']]),
                    $excluded, 1, 'incomplete_subagent', $userId, $now, $now,
                ]);
                $created++;
            }
        }

        // 3. Human estimated intervals: prev turn_end -> next prompt_start if 0 < gap <= idleMaxSec
        $lastEnd = null;
        foreach ($turnTimeline as $item) {
            if ($item['type'] === 'end') {
                $lastEnd = $item;
            } elseif ($item['type'] === 'start' && $lastEnd !== null) {
                $gap = $item['ts'] - $lastEnd['ts'];
                if ($gap > 0 && $gap <= $idleMaxSec) {
                    $ins->execute([
                        $userId, $projectId, $chatId, $source, 'human', 'estimated',
                        $lastEnd['dt'], $item['dt'], $gap,
                        mb_substr($title, 0, 255, 'UTF-8'),
                        json_encode([$lastEnd['id'], $item['id']]),
                        $excluded, $needsReview, $reviewReason, $userId, $now, $now,
                    ]);
                    $created++;
                }
                $lastEnd = null;
            }
        }

        $pdo->prepare('UPDATE base_timetrack_raw_events SET PROCESSED = 1 WHERE CHAT_ID = ?')->execute([$chatId]);
        return $created;
    }

    public static function recalcAll(): int
    {
        $stmt = Database::pdo()->query('SELECT ID FROM base_timetrack_chats ORDER BY ID ASC');
        $total = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $cid) {
            TimetrackClassifier::classifyChat((int)$cid);
            $total += self::recalcChat((int)$cid);
        }
        return $total;
    }
}
