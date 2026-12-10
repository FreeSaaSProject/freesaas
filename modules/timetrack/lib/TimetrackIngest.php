<?php
declare(strict_types=1);

final class TimetrackIngest
{
    public const MAX_BATCH = 200;

    public const ALLOWED_TYPES = [
        'prompt_start',
        'turn_end',
        'subagent_start',
        'subagent_end',
        'session_end',
        'chat_meta',
    ];

    /**
     * @param array<string,mixed> $deviceRow
     * @param list<array<string,mixed>> $events
     * @return array{accepted_ids:list<string>, duplicate_ids:list<string>, rejected:list<array{event_uid:string, error:string}>, touched_chats:int}
     */
    public static function ingestBatch(array $deviceRow, array $events): array
    {
        $pdo = Database::pdo();
        $userId = (int)$deviceRow['USER_ID'];
        $deviceId = (string)$deviceRow['DEVICE_ID'];
        $defaultSource = (string)($deviceRow['SOURCE'] ?: 'cursor');
        $now = gmdate('Y-m-d H:i:s');

        $accepted = [];
        $duplicates = [];
        $rejected = [];
        $touchedChats = [];

        $insStmt = $pdo->prepare(
            'INSERT IGNORE INTO base_timetrack_raw_events
             (EVENT_UID, USER_ID, SOURCE, DEVICE_ID, CHAT_ID, EXTERNAL_CHAT_ID, GENERATION_ID, SUBAGENT_ID, PARENT_GENERATION_ID, EVENT_TYPE, EVENT_TS, RECEIVED_TS, META_JSON, PROCESSED)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)'
        );

        foreach (array_slice($events, 0, self::MAX_BATCH) as $ev) {
            if (!is_array($ev)) {
                continue;
            }
            $uid = trim((string)($ev['event_uid'] ?? ''));
            $type = strtolower(trim((string)($ev['event_type'] ?? '')));
            $extChatId = trim((string)($ev['chat_id'] ?? $ev['external_chat_id'] ?? ''));
            $source = strtolower(trim((string)($ev['source'] ?? $defaultSource)));
            if ($source === '') {
                $source = $defaultSource;
            }

            if ($uid === '' || $extChatId === '' || !in_array($type, self::ALLOWED_TYPES, true)) {
                $rejected[] = ['event_uid' => $uid, 'error' => 'invalid_event_fields'];
                continue;
            }

            $eventTs = self::parseTimestamp($ev['event_ts'] ?? $ev['ts'] ?? null);
            if ($eventTs === null) {
                $rejected[] = ['event_uid' => $uid, 'error' => 'invalid_timestamp'];
                continue;
            }

            $workspace = trim((string)($ev['workspace_path'] ?? ''));
            $title = trim((string)($ev['title'] ?? $ev['chat_title'] ?? ''));
            $chatId = self::upsertChat($userId, $source, $deviceId, $extChatId, $workspace, $title, $eventTs, $type === 'prompt_start');

            $meta = is_array($ev['meta'] ?? null) ? $ev['meta'] : [];
            $insStmt->execute([
                substr($uid, 0, 128),
                $userId,
                substr($source, 0, 32),
                substr($deviceId, 0, 64),
                $chatId,
                substr($extChatId, 0, 128),
                substr(trim((string)($ev['generation_id'] ?? '')), 0, 128),
                substr(trim((string)($ev['subagent_id'] ?? '')), 0, 128),
                substr(trim((string)($ev['parent_generation_id'] ?? '')), 0, 128),
                $type,
                $eventTs,
                $now,
                json_encode($meta, JSON_UNESCAPED_UNICODE),
            ]);

            if ($insStmt->rowCount() > 0) {
                $accepted[] = $uid;
                $touchedChats[$chatId] = true;
            } else {
                $duplicates[] = $uid;
            }
        }

        foreach (array_keys($touchedChats) as $cid) {
            TimetrackClassifier::classifyChat((int)$cid);
            TimetrackCalculator::recalcChat((int)$cid);
        }

        TimetrackDeviceAuth::recordIngestResult((int)$deviceRow['ID'], count($accepted), null);

        return [
            'accepted_ids' => $accepted,
            'duplicate_ids' => $duplicates,
            'rejected' => $rejected,
            'touched_chats' => count($touchedChats),
        ];
    }

    private static function upsertChat(
        int $userId,
        string $source,
        string $deviceId,
        string $extChatId,
        string $workspace,
        string $title,
        string $eventTs,
        bool $isPromptStart
    ): int {
        $pdo = Database::pdo();
        $now = gmdate('Y-m-d H:i:s');
        $sel = $pdo->prepare(
            'SELECT ID, WORKSPACE_PATH, CURRENT_TITLE, FIRST_EVENT_AT, LAST_EVENT_AT FROM base_timetrack_chats
             WHERE USER_ID = ? AND SOURCE = ? AND DEVICE_ID = ? AND EXTERNAL_CHAT_ID = ? LIMIT 1'
        );
        $sel->execute([$userId, $source, $deviceId, $extChatId]);
        $row = $sel->fetch(PDO::FETCH_ASSOC);

        if (is_array($row)) {
            $cid = (int)$row['ID'];
            $newWs = $workspace !== '' ? mb_substr($workspace, 0, 512, 'UTF-8') : (string)$row['WORKSPACE_PATH'];
            $newTitle = $title !== '' ? mb_substr($title, 0, 255, 'UTF-8') : (string)$row['CURRENT_TITLE'];
            $titleUpd = $title !== '' && $title !== (string)$row['CURRENT_TITLE'] ? $now : null;
            $first = ($row['FIRST_EVENT_AT'] === null || $eventTs < (string)$row['FIRST_EVENT_AT']) ? $eventTs : (string)$row['FIRST_EVENT_AT'];
            $last = ($row['LAST_EVENT_AT'] === null || $eventTs > (string)$row['LAST_EVENT_AT']) ? $eventTs : (string)$row['LAST_EVENT_AT'];

            $sql = 'UPDATE base_timetrack_chats SET WORKSPACE_PATH = ?, CURRENT_TITLE = ?, FIRST_EVENT_AT = ?, LAST_EVENT_AT = ?, UPDATED_AT = ?'
                . ($titleUpd !== null ? ', TITLE_UPDATED_AT = ?' : '')
                . ($isPromptStart ? ', TURNS_COUNT = TURNS_COUNT + 1' : '')
                . ' WHERE ID = ?';
            $params = [$newWs, $newTitle, $first, $last, $now];
            if ($titleUpd !== null) {
                $params[] = $titleUpd;
            }
            $params[] = $cid;
            $pdo->prepare($sql)->execute($params);
            return $cid;
        }

        $ins = $pdo->prepare(
            'INSERT INTO base_timetrack_chats
             (USER_ID, SOURCE, DEVICE_ID, EXTERNAL_CHAT_ID, WORKSPACE_PATH, CURRENT_TITLE, TITLE_UPDATED_AT, FIRST_EVENT_AT, LAST_EVENT_AT, TURNS_COUNT, UPDATED_AT)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $ins->execute([
            $userId,
            substr($source, 0, 32),
            substr($deviceId, 0, 64),
            substr($extChatId, 0, 128),
            mb_substr($workspace, 0, 512, 'UTF-8'),
            mb_substr($title, 0, 255, 'UTF-8'),
            $title !== '' ? $now : null,
            $eventTs,
            $eventTs,
            $isPromptStart ? 1 : 0,
            $now,
        ]);
        return (int)$pdo->lastInsertId();
    }

    /**
     * @param mixed $val
     */
    private static function parseTimestamp($val): ?string
    {
        if (is_int($val) || (is_string($val) && ctype_digit($val))) {
            $n = (int)$val;
            if ($n > 20000000000) {
                $n = (int)floor($n / 1000);
            }
            return $n > 0 ? gmdate('Y-m-d H:i:s', $n) : null;
        }
        $s = trim((string)$val);
        if ($s === '') {
            return null;
        }
        $ts = strtotime($s);
        return $ts !== false ? gmdate('Y-m-d H:i:s', $ts) : null;
    }
}
