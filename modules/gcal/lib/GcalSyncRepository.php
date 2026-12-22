<?php
declare(strict_types=1);

final class GcalSyncRepository
{
    public static function linksTable(): string
    {
        return Database::tableExists('base_gcal_links') ? 'base_gcal_links' : 'base_gcal_task_links';
    }

    public static function useKindLinks(): bool
    {
        return Database::tableExists('base_gcal_links');
    }

    public static function getToken(int $userId): ?array
    {
        if ($userId <= 0) {
            return null;
        }
        $st = Database::pdo()->prepare('SELECT * FROM base_gcal_tokens WHERE ID_USER = ? LIMIT 1');
        $st->execute([$userId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ? Secrets::openRow($row, 'base_gcal_tokens', ['ACCESS_TOKEN' => 'ACCESS_TOKEN', 'REFRESH_TOKEN' => 'REFRESH_TOKEN']) : null;
    }

    private static function sealToken(string $column, string $value): string
    {
        return (string)Secrets::protectDb($value, 'base_gcal_tokens', $column);
    }

    /**
     * @param array{access_token:string,refresh_token?:string,expires_at:int} $tok
     */
    public static function upsertToken(int $userId, array $tok): void
    {
        $now = time();
        $exist = self::getToken($userId);
        if ($exist) {
            $refresh = trim((string)($tok['refresh_token'] ?? '')) !== ''
                ? (string)$tok['refresh_token']
                : (string)$exist['REFRESH_TOKEN'];
            $st = Database::pdo()->prepare(
                'UPDATE base_gcal_tokens
                 SET ACCESS_TOKEN = ?, REFRESH_TOKEN = ?, EXPIRES_AT = ?, DT_UPDATE = ?
                 WHERE ID_USER = ?'
            );
            $st->execute([
                self::sealToken('ACCESS_TOKEN', (string)$tok['access_token']),
                self::sealToken('REFRESH_TOKEN', $refresh),
                (int)$tok['expires_at'],
                $now,
                $userId,
            ]);
            return;
        }
        $st = Database::pdo()->prepare(
            'INSERT INTO base_gcal_tokens
             (ID_USER, ACCESS_TOKEN, REFRESH_TOKEN, EXPIRES_AT, DT_CREATE, DT_UPDATE)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $st->execute([
            $userId,
            self::sealToken('ACCESS_TOKEN', (string)$tok['access_token']),
            self::sealToken('REFRESH_TOKEN', (string)($tok['refresh_token'] ?? '')),
            (int)$tok['expires_at'],
            $now,
            $now,
        ]);
    }

    public static function setCalendars(int $userId, string $activeId, string $doneId): void
    {
        $st = Database::pdo()->prepare(
            'UPDATE base_gcal_tokens
             SET ACTIVE_CALENDAR_ID = ?, DONE_CALENDAR_ID = ?, DT_UPDATE = ?
             WHERE ID_USER = ?'
        );
        $st->execute([$activeId, $doneId, time(), $userId]);
    }

    public static function setSyncToken(int $userId, string $syncToken): void
    {
        if (!Database::columnExists('base_gcal_tokens', 'SYNC_TOKEN')) {
            return;
        }
        $st = Database::pdo()->prepare(
            'UPDATE base_gcal_tokens SET SYNC_TOKEN = ?, DT_UPDATE = ? WHERE ID_USER = ?'
        );
        $st->execute([$syncToken, time(), $userId]);
    }

    public static function getLink(int $taskId, int $userId): ?array
    {
        return self::getLinkByKind('task', $taskId, $userId);
    }

    public static function getLinkByKind(string $kind, int $sourceId, int $userId): ?array
    {
        if ($sourceId <= 0 || $userId <= 0) {
            return null;
        }
        if (self::useKindLinks()) {
            $st = Database::pdo()->prepare(
                'SELECT * FROM base_gcal_links WHERE KIND = ? AND SOURCE_ID = ? AND ID_USER = ? LIMIT 1'
            );
            $st->execute([$kind, $sourceId, $userId]);
        } else {
            if ($kind !== 'task') {
                return null;
            }
            $st = Database::pdo()->prepare(
                'SELECT * FROM base_gcal_task_links WHERE ID_TASK = ? AND ID_USER = ? LIMIT 1'
            );
            $st->execute([$sourceId, $userId]);
        }
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * @return list<array<string,mixed>>
     */
    public static function linksForTask(int $taskId): array
    {
        return self::linksForKind('task', $taskId);
    }

    /**
     * @return list<array<string,mixed>>
     */
    public static function linksForKind(string $kind, int $sourceId): array
    {
        if ($sourceId <= 0) {
            return [];
        }
        if (self::useKindLinks()) {
            $st = Database::pdo()->prepare(
                'SELECT * FROM base_gcal_links WHERE KIND = ? AND SOURCE_ID = ?'
            );
            $st->execute([$kind, $sourceId]);
        } else {
            if ($kind !== 'task') {
                return [];
            }
            $st = Database::pdo()->prepare('SELECT * FROM base_gcal_task_links WHERE ID_TASK = ?');
            $st->execute([$sourceId]);
        }
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * @param array<string,mixed> $fields
     */
    public static function upsertLink(int $taskId, int $userId, array $fields): void
    {
        self::upsertLinkByKind('task', $taskId, $userId, $fields);
    }

    /**
     * @param array<string,mixed> $fields
     */
    public static function upsertLinkByKind(string $kind, int $sourceId, int $userId, array $fields): void
    {
        $now = time();
        $exist = self::getLinkByKind($kind, $sourceId, $userId);
        $active = (string)($fields['active_calendar_id'] ?? ($exist['ACTIVE_CALENDAR_ID'] ?? ''));
        $done = (string)($fields['done_calendar_id'] ?? ($exist['DONE_CALENDAR_ID'] ?? ''));
        $eventId = (string)($fields['event_id'] ?? ($exist['EVENT_ID'] ?? ''));
        $etag = (string)($fields['event_etag'] ?? ($exist['EVENT_ETAG'] ?? ''));
        $slot = (int)($fields['slot_index'] ?? ($exist['SLOT_INDEX'] ?? 0));
        $hash = (string)($fields['sync_hash'] ?? ($exist['SYNC_HASH'] ?? ''));
        $dir = (string)($fields['last_sync_dir'] ?? ($exist['LAST_SYNC_DIR'] ?? 'out'));

        if (self::useKindLinks()) {
            if ($exist) {
                $st = Database::pdo()->prepare(
                    'UPDATE base_gcal_links SET
                     ACTIVE_CALENDAR_ID = ?, DONE_CALENDAR_ID = ?, EVENT_ID = ?, EVENT_ETAG = ?,
                     SLOT_INDEX = ?, SYNC_HASH = ?, LAST_SYNC_DIR = ?, DT_UPDATE = ?
                     WHERE KIND = ? AND SOURCE_ID = ? AND ID_USER = ?'
                );
                $st->execute([$active, $done, $eventId, $etag, $slot, $hash, $dir, $now, $kind, $sourceId, $userId]);
                return;
            }
            $st = Database::pdo()->prepare(
                'INSERT INTO base_gcal_links
                 (KIND, SOURCE_ID, ID_USER, ACTIVE_CALENDAR_ID, DONE_CALENDAR_ID, EVENT_ID, EVENT_ETAG,
                  SLOT_INDEX, SYNC_HASH, LAST_SYNC_DIR, DT_UPDATE)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $st->execute([$kind, $sourceId, $userId, $active, $done, $eventId, $etag, $slot, $hash, $dir, $now]);
            return;
        }

        if ($kind !== 'task') {
            return;
        }
        if ($exist) {
            $st = Database::pdo()->prepare(
                'UPDATE base_gcal_task_links SET
                 ACTIVE_CALENDAR_ID = ?, DONE_CALENDAR_ID = ?, EVENT_ID = ?, EVENT_ETAG = ?,
                 SLOT_INDEX = ?, SYNC_HASH = ?, LAST_SYNC_DIR = ?, DT_UPDATE = ?
                 WHERE ID_TASK = ? AND ID_USER = ?'
            );
            $st->execute([$active, $done, $eventId, $etag, $slot, $hash, $dir, $now, $sourceId, $userId]);
            return;
        }
        $st = Database::pdo()->prepare(
            'INSERT INTO base_gcal_task_links
             (ID_TASK, ID_USER, ACTIVE_CALENDAR_ID, DONE_CALENDAR_ID, EVENT_ID, EVENT_ETAG,
              SLOT_INDEX, SYNC_HASH, LAST_SYNC_DIR, DT_UPDATE)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $st->execute([$sourceId, $userId, $active, $done, $eventId, $etag, $slot, $hash, $dir, $now]);
    }

    public static function deleteLink(int $taskId, int $userId): void
    {
        self::deleteLinkByKind('task', $taskId, $userId);
    }

    public static function deleteLinkByKind(string $kind, int $sourceId, int $userId): void
    {
        if (self::useKindLinks()) {
            $st = Database::pdo()->prepare(
                'DELETE FROM base_gcal_links WHERE KIND = ? AND SOURCE_ID = ? AND ID_USER = ?'
            );
            $st->execute([$kind, $sourceId, $userId]);
            return;
        }
        if ($kind !== 'task') {
            return;
        }
        $st = Database::pdo()->prepare(
            'DELETE FROM base_gcal_task_links WHERE ID_TASK = ? AND ID_USER = ?'
        );
        $st->execute([$sourceId, $userId]);
    }

    public static function markOutboundPending(string $kind, int $sourceId, int $userId = 0): void
    {
        if ($sourceId <= 0) {
            return;
        }
        if (self::useKindLinks()) {
            if ($userId > 0) {
                $st = Database::pdo()->prepare(
                    'UPDATE base_gcal_links SET LAST_SYNC_DIR = ?, DT_UPDATE = ?
                     WHERE KIND = ? AND SOURCE_ID = ? AND ID_USER = ?'
                );
                $st->execute(['outbound_pending', time(), $kind, $sourceId, $userId]);
            } else {
                $st = Database::pdo()->prepare(
                    'UPDATE base_gcal_links SET LAST_SYNC_DIR = ?, DT_UPDATE = ?
                     WHERE KIND = ? AND SOURCE_ID = ?'
                );
                $st->execute(['outbound_pending', time(), $kind, $sourceId]);
            }
            return;
        }
        if ($kind !== 'task') {
            return;
        }
        if ($userId > 0) {
            $st = Database::pdo()->prepare(
                'UPDATE base_gcal_task_links SET LAST_SYNC_DIR = ?, DT_UPDATE = ?
                 WHERE ID_TASK = ? AND ID_USER = ?'
            );
            $st->execute(['outbound_pending', time(), $sourceId, $userId]);
        } else {
            $st = Database::pdo()->prepare(
                'UPDATE base_gcal_task_links SET LAST_SYNC_DIR = ?, DT_UPDATE = ?
                 WHERE ID_TASK = ?'
            );
            $st->execute(['outbound_pending', time(), $sourceId]);
        }
    }

    public static function hasPendingQueue(string $kind, int $sourceId): bool
    {
        if ($sourceId <= 0 || !Database::tableExists('base_gcal_sync_queue')) {
            return false;
        }
        if (Database::columnExists('base_gcal_sync_queue', 'KIND')) {
            $st = Database::pdo()->prepare(
                'SELECT 1 FROM base_gcal_sync_queue
                 WHERE KIND = ? AND ID_TASK = ? AND STATUS IN (0, 1) LIMIT 1'
            );
            $st->execute([$kind, $sourceId]);
        } else {
            if ($kind !== 'task') {
                return false;
            }
            $st = Database::pdo()->prepare(
                'SELECT 1 FROM base_gcal_sync_queue
                 WHERE ID_TASK = ? AND STATUS IN (0, 1) LIMIT 1'
            );
            $st->execute([$sourceId]);
        }
        return (bool)$st->fetchColumn();
    }

    public static function enqueue(int $taskId, string $reason = 'update', int $userId = 0, bool $force = false): void
    {
        self::enqueueKind('task', $taskId, $reason, $userId, $force);
    }

    public static function enqueueKind(
        string $kind,
        int $sourceId,
        string $reason = 'update',
        int $userId = 0,
        bool $force = false
    ): void {
        if ($sourceId <= 0 || !GcalConfig::enabled()) {
            return;
        }
        $now = time();
        if (Database::columnExists('base_gcal_sync_queue', 'KIND')) {
            $st = Database::pdo()->prepare(
                'INSERT INTO base_gcal_sync_queue
                 (KIND, ID_TASK, ID_USER, REASON, FORCE_SYNC, STATUS, ATTEMPTS, LAST_ERROR, DT_CREATE, DT_UPDATE)
                 VALUES (?, ?, ?, ?, ?, 0, 0, \'\', ?, ?)'
            );
            $st->execute([$kind, $sourceId, $userId, $reason, $force ? 1 : 0, $now, $now]);
        } else {
            if ($kind !== 'task') {
                return;
            }
            $st = Database::pdo()->prepare(
                'INSERT INTO base_gcal_sync_queue
                 (ID_TASK, ID_USER, REASON, FORCE_SYNC, STATUS, ATTEMPTS, LAST_ERROR, DT_CREATE, DT_UPDATE)
                 VALUES (?, ?, ?, ?, 0, 0, \'\', ?, ?)'
            );
            $st->execute([$sourceId, $userId, $reason, $force ? 1 : 0, $now, $now]);
        }
        self::markOutboundPending($kind, $sourceId, $userId);
    }

    public static function pendingCount(): int
    {
        return (int)Database::pdo()->query(
            'SELECT COUNT(*) FROM base_gcal_sync_queue WHERE STATUS = 0'
        )->fetchColumn();
    }

    /**
     * @return list<array<string,mixed>>
     */
    public static function claimBatch(int $limit = 20): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare(
            'SELECT * FROM base_gcal_sync_queue WHERE STATUS = 0 ORDER BY ID ASC LIMIT ' . max(1, $limit)
        );
        $st->execute();
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if ($rows === []) {
            return [];
        }
        $ids = array_map(static function ($r) {
            return (int)$r['ID'];
        }, $rows);
        $in = implode(',', $ids);
        $pdo->exec(
            'UPDATE base_gcal_sync_queue SET STATUS = 1, DT_UPDATE = ' . time()
            . ' WHERE ID IN (' . $in . ')'
        );
        return $rows;
    }

    public static function markDone(int $id, string $error = ''): void
    {
        $st = Database::pdo()->prepare(
            'UPDATE base_gcal_sync_queue SET STATUS = 2, LAST_ERROR = ?, DT_UPDATE = ? WHERE ID = ?'
        );
        $st->execute([$error, time(), $id]);
    }

    public static function markFail(int $id, string $error): void
    {
        $st = Database::pdo()->prepare(
            'UPDATE base_gcal_sync_queue
             SET STATUS = 3, ATTEMPTS = ATTEMPTS + 1, LAST_ERROR = ?, DT_UPDATE = ?
             WHERE ID = ?'
        );
        $st->execute([$error, time(), $id]);
    }

    /**
     * @param list<int> $newsIds
     * @return array<int,true>
     */
    public static function linkedNewsIds(array $newsIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $newsIds))));
        if ($ids === []) {
            return [];
        }
        $in = implode(',', $ids);
        if (self::useKindLinks()) {
            $st = Database::pdo()->query(
                "SELECT DISTINCT SOURCE_ID FROM base_gcal_links
                 WHERE KIND = 'task' AND SOURCE_ID IN ($in) AND EVENT_ID <> ''"
            );
        } elseif (Database::tableExists('base_gcal_task_links')) {
            $st = Database::pdo()->query(
                "SELECT DISTINCT ID_TASK FROM base_gcal_task_links
                 WHERE ID_TASK IN ($in) AND EVENT_ID <> ''"
            );
        } else {
            return [];
        }
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) {
            $out[(int)$id] = true;
        }
        return $out;
    }

    /**
     * @return list<array{ID:int,NAME:string,connected:bool,active_cal:string,done_cal:string}>
     */
    public static function staffOverview(): array
    {
        $out = [];
        foreach (UsersRepository::listEnabledStaff() as $u) {
            $uid = (int)$u['id'];
            $t = self::getToken($uid);
            $label = trim((string)$u['name']) !== '' ? (string)$u['name'] : (string)$u['login'];
            $out[] = [
                'ID' => $uid,
                'NAME' => $label,
                'connected' => $t !== null && trim((string)$t['REFRESH_TOKEN']) !== '',
                'active_cal' => $t ? (string)$t['ACTIVE_CALENDAR_ID'] : '',
                'done_cal' => $t ? (string)$t['DONE_CALENDAR_ID'] : '',
            ];
        }
        return $out;
    }

    public static function findMirrorByRemote(int $userId, string $remoteEventId): ?array
    {
        if ($userId <= 0 || $remoteEventId === '' || !Database::tableExists('base_gcal_mirrors')) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT * FROM base_gcal_mirrors WHERE ID_USER = ? AND REMOTE_EVENT_ID = ? LIMIT 1'
        );
        $st->execute([$userId, $remoteEventId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * @param array<string,mixed> $fields
     */
    public static function upsertMirror(array $fields): void
    {
        if (!Database::tableExists('base_gcal_mirrors')) {
            return;
        }
        $userId = (int)($fields['id_user'] ?? 0);
        $remoteEventId = trim((string)($fields['remote_event_id'] ?? ''));
        if ($userId <= 0 || $remoteEventId === '') {
            return;
        }
        $exist = self::findMirrorByRemote($userId, $remoteEventId);
        $now = time();
        if ($exist) {
            $st = Database::pdo()->prepare(
                'UPDATE base_gcal_mirrors SET
                 ID_NEWS = ?, REMOTE_INSTANCE = ?, CALENDAR_ID = ?, ALLOW_PARALLEL = ?,
                 LAST_HASH = ?, DT_UPDATE = ?
                 WHERE ID = ?'
            );
            $st->execute([
                (int)($fields['id_news'] ?? $exist['ID_NEWS']),
                (string)($fields['remote_instance'] ?? $exist['REMOTE_INSTANCE']),
                (string)($fields['calendar_id'] ?? $exist['CALENDAR_ID']),
                (int)($fields['allow_parallel'] ?? $exist['ALLOW_PARALLEL']),
                (string)($fields['last_hash'] ?? $exist['LAST_HASH']),
                $now,
                (int)$exist['ID'],
            ]);
            return;
        }
        $st = Database::pdo()->prepare(
            'INSERT INTO base_gcal_mirrors
             (ID_NEWS, ID_USER, REMOTE_INSTANCE, REMOTE_EVENT_ID, CALENDAR_ID, ALLOW_PARALLEL, LAST_HASH, DT_UPDATE)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $st->execute([
            (int)($fields['id_news'] ?? 0),
            $userId,
            (string)($fields['remote_instance'] ?? ''),
            $remoteEventId,
            (string)($fields['calendar_id'] ?? ''),
            (int)($fields['allow_parallel'] ?? 0),
            (string)($fields['last_hash'] ?? ''),
            $now,
        ]);
    }

    public static function deleteMirror(int $id): void
    {
        if ($id <= 0 || !Database::tableExists('base_gcal_mirrors')) {
            return;
        }
        Database::pdo()->prepare('DELETE FROM base_gcal_mirrors WHERE ID = ?')->execute([$id]);
    }

    /**
     * @return list<array<string,mixed>>
     */
    public static function mirrorsForUser(int $userId): array
    {
        if ($userId <= 0 || !Database::tableExists('base_gcal_mirrors')) {
            return [];
        }
        $st = Database::pdo()->prepare('SELECT * FROM base_gcal_mirrors WHERE ID_USER = ?');
        $st->execute([$userId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * Strict timed local tasks + mirrors for occupancy.
     *
     * @return list<array{op:int,start:int,end:int,key:string}>
     */
    public static function busyIntervalsForRange(int $dayStart, int $dayEnd): array
    {
        $out = [];
        if (!Database::tableExists('base_news') || !Database::columnExists('base_news', 'TIME_SEC')) {
            return $out;
        }
        $stIn = implode(',', array_map('intval', GcalConfig::activeStatusIds()));
        $sql = "SELECT ID, DT_STARTLINE, TIME_SEC, ALLOW_PARALLEL, USERS_RESP, ID_CURATOR
                FROM base_news
                WHERE TYPE = 2 AND (DISABLED = 0 OR DISABLED IS NULL)
                  AND (HAS_CHILDREN = 0 OR HAS_CHILDREN IS NULL)
                  AND STATUS IN ($stIn)
                  AND TIME_SEC > 0 AND DT_STARTLINE > 0
                  AND DT_STARTLINE < ? AND (DT_STARTLINE + TIME_SEC) > ?
                  AND ALLOW_PARALLEL = 0";
        $st = Database::pdo()->prepare($sql);
        $st->execute([$dayEnd, $dayStart]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $start = (int)$row['DT_STARTLINE'];
            $end = $start + (int)$row['TIME_SEC'];
            $tid = (int)$row['ID'];
            $users = [];
            foreach (NewsRepository::parseUserList((string)($row['USERS_RESP'] ?? '')) as $uid) {
                if ($uid > 0) {
                    $users[$uid] = $uid;
                }
            }
            $cur = (int)($row['ID_CURATOR'] ?? 0);
            if ($cur > 0) {
                $users[$cur] = $cur;
            }
            foreach ($users as $uid) {
                $out[] = [
                    'op' => $uid,
                    'start' => $start,
                    'end' => $end,
                    'key' => 'gt' . $tid,
                ];
            }
        }

        if (Database::tableExists('base_gcal_mirrors')) {
            $st = Database::pdo()->query(
                'SELECT m.ID, m.ID_USER, m.ALLOW_PARALLEL, n.DT_STARTLINE, n.TIME_SEC, n.DISABLED
                 FROM base_gcal_mirrors m
                 INNER JOIN base_news n ON n.ID = m.ID_NEWS
                 WHERE m.ALLOW_PARALLEL = 0 AND n.TIME_SEC > 0 AND n.DT_STARTLINE > 0
                   AND (n.DISABLED = 0 OR n.DISABLED IS NULL)'
            );
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $start = (int)$row['DT_STARTLINE'];
                $end = $start + (int)$row['TIME_SEC'];
                if ($end <= $dayStart || $start >= $dayEnd) {
                    continue;
                }
                $out[] = [
                    'op' => (int)$row['ID_USER'],
                    'start' => $start,
                    'end' => $end,
                    'key' => 'gm' . (int)$row['ID'],
                ];
            }
        }
        return $out;
    }
}
