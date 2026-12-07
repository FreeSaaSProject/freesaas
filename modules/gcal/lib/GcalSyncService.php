<?php
declare(strict_types=1);

final class GcalSyncService
{
    public static function maybeEnqueue(int $taskId, string $reason = 'update', int $userId = 0, bool $force = false): void
    {
        if ($taskId <= 0 || !GcalConfig::enabled() || !GcalConfig::appConfigured() || !GcalConfig::syncTasks()) {
            return;
        }
        $row = self::taskRow($taskId);
        if ($row === null || (int)$row['TYPE'] !== 2) {
            return;
        }
        if (self::isMirrorNews($taskId)) {
            return;
        }
        GcalSyncRepository::enqueue($taskId, $reason, $userId, $force);
        EventBus::emit('gcal.sync.enqueued', [
            'news_id' => $taskId,
            'kind' => 'task',
            'reason' => $reason,
            'user_id' => $userId,
            'force' => $force,
        ]);
    }

    public static function maybeEnqueueKind(
        string $kind,
        int $sourceId,
        string $reason = 'update',
        int $userId = 0,
        bool $force = false
    ): void {
        if ($sourceId <= 0 || !GcalConfig::enabled() || !GcalConfig::appConfigured()) {
            return;
        }
        if ($kind === 'task' && !GcalConfig::syncTasks()) {
            return;
        }
        if ($kind === 'event' && !GcalConfig::syncEvents()) {
            return;
        }
        if ($kind === 'order' && !GcalConfig::syncOrders()) {
            return;
        }
        if ($kind === 'availability' && !GcalConfig::exportAvailability()) {
            return;
        }
        if ($kind === 'task' && self::isMirrorNews($sourceId)) {
            return;
        }
        GcalSyncRepository::enqueueKind($kind, $sourceId, $reason, $userId, $force);
        EventBus::emit('gcal.sync.enqueued', [
            'kind' => $kind,
            'source_id' => $sourceId,
            'news_id' => $kind === 'task' ? $sourceId : 0,
            'reason' => $reason,
            'user_id' => $userId,
            'force' => $force,
        ]);
    }

    public static function enqueueDelete(int $taskId, int $userId = 0): void
    {
        if ($taskId <= 0 || !GcalConfig::enabled()) {
            return;
        }
        GcalSyncRepository::enqueueKind('task', $taskId, 'delete', $userId, true);
    }

    /**
     * @return array{processed:int,ok:int,fail:int,reconciled:int,mirrors:int,availability:int}
     */
    public static function drain(int $limit = 20, bool $reconcile = true, int $reconcileLimit = 25): array
    {
        $processed = 0;
        $ok = 0;
        $fail = 0;
        foreach (GcalSyncRepository::claimBatch($limit) as $item) {
            $processed++;
            if (self::processQueueItem($item)) {
                $ok++;
            } else {
                $fail++;
            }
        }
        $reconciled = 0;
        $mirrors = 0;
        $availability = 0;
        if ($reconcile) {
            $reconciled = self::reconcileDeadlines($reconcileLimit);
            $mirrors = self::pullForeignMirrors($reconcileLimit);
            if (GcalConfig::exportAvailability()) {
                $availability = self::rebuildAvailabilityHorizon();
            }
        }
        return [
            'processed' => $processed,
            'ok' => $ok,
            'fail' => $fail,
            'reconciled' => $reconciled,
            'mirrors' => $mirrors,
            'availability' => $availability,
        ];
    }

    /**
     * @param array<string,mixed> $item
     */
    public static function processQueueItem(array $item): bool
    {
        $qid = (int)$item['ID'];
        $kind = trim((string)($item['KIND'] ?? 'task'));
        if ($kind === '') {
            $kind = 'task';
        }
        $sourceId = (int)$item['ID_TASK'];
        $reason = trim((string)($item['REASON'] ?? 'update'));

        if ($reason === 'delete' || $reason === 'soft_delete') {
            $ok = self::deleteGoogleForKind($kind, $sourceId, (int)($item['ID_USER'] ?? 0));
            if ($ok) {
                GcalSyncRepository::markDone($qid);
            } else {
                GcalSyncRepository::markFail($qid, 'delete failed');
            }
            return $ok;
        }

        if ($kind === 'event') {
            $ok = self::syncCalendarEvent($sourceId, (int)($item['ID_USER'] ?? 0));
            if ($ok) {
                GcalSyncRepository::markDone($qid);
            } else {
                GcalSyncRepository::markFail($qid, 'event sync failed');
            }
            return $ok;
        }
        if ($kind === 'order') {
            $ok = self::syncOrder($sourceId, (int)($item['ID_USER'] ?? 0));
            if ($ok) {
                GcalSyncRepository::markDone($qid);
            } else {
                GcalSyncRepository::markFail($qid, 'order sync failed');
            }
            return $ok;
        }
        if ($kind === 'availability') {
            $ok = self::syncAvailabilitySource($sourceId, (int)($item['ID_USER'] ?? 0));
            if ($ok) {
                GcalSyncRepository::markDone($qid);
            } else {
                GcalSyncRepository::markFail($qid, 'availability sync failed');
            }
            return $ok;
        }

        $task = self::taskRow($sourceId);
        if ($task === null) {
            GcalSyncRepository::markDone($qid, 'task not found');
            return false;
        }
        if ((int)$task['TYPE'] !== 2) {
            GcalSyncRepository::markDone($qid, 'not a task TYPE');
            return true;
        }
        if (!empty($task['DISABLED'])) {
            $ok = self::deleteGoogleForKind('task', $sourceId, (int)($item['ID_USER'] ?? 0));
            GcalSyncRepository::markDone($qid, $ok ? '' : 'disabled delete failed');
            return $ok;
        }
        if (self::isMirrorNews($sourceId)) {
            GcalSyncRepository::markDone($qid, 'mirror readonly');
            return true;
        }
        $status = (int)$task['STATUS'];
        if (!GcalConfig::isSyncedStatus($status)) {
            GcalSyncRepository::markDone($qid, 'status not synced to calendar');
            return true;
        }
        $users = self::taskUsers($task);
        if ((int)$item['ID_USER'] > 0) {
            $users = [(int)$item['ID_USER']];
        }
        if ($users === []) {
            GcalSyncRepository::markDone($qid);
            return true;
        }
        $okAny = false;
        $lastErr = '';
        foreach ($users as $uid) {
            $tokenRow = GcalSyncRepository::getToken($uid);
            if ($tokenRow === null || trim((string)$tokenRow['ACTIVE_CALENDAR_ID']) === '') {
                continue;
            }
            $ok = GcalConfig::isTerminalStatus($status)
                ? self::syncDoneTask($task, $uid, $tokenRow)
                : self::syncActiveTask($task, $uid, $tokenRow);
            if ($ok) {
                $okAny = true;
            } else {
                $lastErr = 'sync failed for user ' . $uid;
            }
        }
        if ($okAny) {
            GcalSyncRepository::markDone($qid);
            return true;
        }
        GcalSyncRepository::markFail($qid, $lastErr !== '' ? $lastErr : 'no connected assignees');
        return false;
    }

    /**
     * @return list<int>
     */
    public static function taskUsers(array $task): array
    {
        $users = [];
        foreach (NewsRepository::parseUserList((string)($task['USERS_RESP'] ?? '')) as $uid) {
            if ($uid > 0) {
                $users[$uid] = $uid;
            }
        }
        $curator = (int)($task['ID_CURATOR'] ?? 0);
        if ($curator > 0) {
            $users[$curator] = $curator;
        }
        return array_values($users);
    }

    public static function userHasLink(int $taskId, int $userId): bool
    {
        $link = GcalSyncRepository::getLink($taskId, $userId);
        return $link !== null && trim((string)$link['EVENT_ID']) !== '';
    }

    public static function isMirrorNews(int $newsId): bool
    {
        if ($newsId <= 0 || !Database::tableExists('base_gcal_mirrors')) {
            return false;
        }
        $st = Database::pdo()->prepare('SELECT 1 FROM base_gcal_mirrors WHERE ID_NEWS = ? LIMIT 1');
        $st->execute([$newsId]);
        return (bool)$st->fetchColumn();
    }

    /**
     * @return array<string,mixed>|null
     */
    private static function taskRow(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $cols = 'ID, TYPE, NAME, STATUS, DT_DEADLINE, DT_STARTLINE, DT_UPDATE, USERS_RESP, ID_CURATOR,
                 DISABLED, HAS_CHILDREN, PID, SHORT, BIG';
        if (Database::columnExists('base_news', 'TIME_SEC')) {
            $cols .= ', TIME_SEC, ALLOW_PARALLEL';
        }
        $st = Database::pdo()->prepare(
            'SELECT ' . $cols . ' FROM base_news WHERE ID = ? LIMIT 1'
        );
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private static function taskHasExactTime(array $task): bool
    {
        return (int)($task['TIME_SEC'] ?? 0) > 0 && (int)($task['DT_STARTLINE'] ?? 0) > 0;
    }

    /**
     * @return list<array<string,mixed>>
     */
    private static function dayTasksDeadlineOnly(int $userId, int $dayStart): array
    {
        $dayEnd = $dayStart + 86400;
        $stIn = implode(',', array_map('intval', GcalConfig::activeStatusIds()));
        $like = '%#' . $userId . '#%';
        $timeFilter = Database::columnExists('base_news', 'TIME_SEC')
            ? ' AND (TIME_SEC = 0 OR TIME_SEC IS NULL OR DT_STARTLINE = 0 OR DT_STARTLINE IS NULL)'
            : '';
        $sql = "SELECT ID, NAME, STATUS, DT_DEADLINE, DT_STARTLINE, USERS_RESP, ID_CURATOR"
            . (Database::columnExists('base_news', 'TIME_SEC') ? ', TIME_SEC, ALLOW_PARALLEL' : '')
            . " FROM base_news
                WHERE TYPE = 2
                  AND (DISABLED = 0 OR DISABLED IS NULL)
                  AND (HAS_CHILDREN = 0 OR HAS_CHILDREN IS NULL)
                  AND STATUS IN ($stIn)
                  AND DT_DEADLINE >= ? AND DT_DEADLINE < ?
                  AND (USERS_RESP LIKE ? OR USERS_RESP = ? OR ID_CURATOR = ?)
                  $timeFilter
                ORDER BY DT ASC, ID ASC";
        $st = Database::pdo()->prepare($sql);
        $st->execute([$dayStart, $dayEnd, $like, (string)$userId, $userId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $out = [];
        foreach ($rows as $r) {
            if (!self::isMirrorNews((int)$r['ID'])) {
                $out[] = $r;
            }
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $task
     * @param array<string,mixed> $tokenRow
     */
    private static function syncActiveTask(array $task, int $userId, array $tokenRow): bool
    {
        if (self::taskHasExactTime($task)) {
            return self::syncTimedTask($task, $userId, $tokenRow);
        }
        return self::syncDayForUser($task, $userId, $tokenRow);
    }

    /**
     * @param array<string,mixed> $task
     * @param array<string,mixed> $tokenRow
     */
    private static function syncTimedTask(array $task, int $userId, array $tokenRow): bool
    {
        $idTask = (int)$task['ID'];
        $activeCal = trim((string)$tokenRow['ACTIVE_CALENDAR_ID']);
        if ($activeCal === '') {
            return false;
        }
        $start = (int)$task['DT_STARTLINE'];
        $end = $start + (int)$task['TIME_SEC'];
        $event = self::buildEvent($task, $start, $end, $userId);
        return self::upsertGoogleEvent('task', $idTask, $userId, $tokenRow, $event, 0);
    }

    /**
     * @param array<string,mixed> $task
     * @param array<string,mixed> $tokenRow
     */
    private static function syncDoneTask(array $task, int $userId, array $tokenRow): bool
    {
        $idTask = (int)$task['ID'];
        $activeCal = trim((string)$tokenRow['ACTIVE_CALENDAR_ID']);
        $doneCal = trim((string)$tokenRow['DONE_CALENDAR_ID']);
        if ($activeCal === '') {
            return false;
        }
        if ($doneCal === '') {
            $doneCal = $activeCal;
        }
        $link = GcalSyncRepository::getLink($idTask, $userId);
        $eventId = $link ? trim((string)$link['EVENT_ID']) : '';
        $eventEtag = $link ? trim((string)$link['EVENT_ETAG']) : '';

        if ($eventId !== '' && $doneCal !== $activeCal) {
            $moved = GcalApi::moveEvent($userId, $activeCal, $eventId, $doneCal);
            if ($moved === null) {
                $moved = GcalApi::moveEvent($userId, $doneCal, $eventId, $doneCal);
            }
            if (is_array($moved)) {
                GcalSyncRepository::upsertLink($idTask, $userId, [
                    'active_calendar_id' => $activeCal,
                    'done_calendar_id' => $doneCal,
                    'event_id' => (string)($moved['id'] ?? $eventId),
                    'event_etag' => (string)($moved['etag'] ?? $eventEtag),
                    'slot_index' => 0,
                    'sync_hash' => md5($idTask . '|done|' . $eventId),
                    'last_sync_dir' => 'outbound',
                ]);
                return true;
            }
        }
        $dayTs = self::taskHasExactTime($task)
            ? (int)$task['DT_STARTLINE']
            : ((int)$task['DT_DEADLINE'] > 0 ? (int)$task['DT_DEADLINE'] : time());
        $endTs = self::taskHasExactTime($task)
            ? $dayTs + (int)$task['TIME_SEC']
            : $dayTs + 3600;
        $created = GcalApi::insertEvent(
            $userId,
            $doneCal,
            self::buildEvent($task, $dayTs, $endTs, $userId)
        );
        if ($created === null) {
            return false;
        }
        GcalSyncRepository::upsertLink($idTask, $userId, [
            'active_calendar_id' => $activeCal,
            'done_calendar_id' => $doneCal,
            'event_id' => (string)($created['id'] ?? ''),
            'event_etag' => (string)($created['etag'] ?? ''),
            'slot_index' => 0,
            'sync_hash' => md5($idTask . '|done|create'),
            'last_sync_dir' => 'outbound',
        ]);
        return true;
    }

    /**
     * @param array<string,mixed> $task
     * @param array<string,mixed> $tokenRow
     */
    private static function syncDayForUser(array $task, int $userId, array $tokenRow): bool
    {
        $dayStart = (int)$task['DT_DEADLINE'];
        if ($dayStart <= 0) {
            return false;
        }
        $dayStart = (int)mktime(0, 0, 0, (int)date('n', $dayStart), (int)date('j', $dayStart), (int)date('Y', $dayStart));
        $activeCal = trim((string)$tokenRow['ACTIVE_CALENDAR_ID']);
        if ($activeCal === '') {
            return false;
        }
        $tasks = self::dayTasksDeadlineOnly($userId, $dayStart);
        if ($tasks === []) {
            return true;
        }
        [$sh, $sm] = self::parseHhmm(GcalConfig::workdayStart(), 9, 0);
        [$eh, $em] = self::parseHhmm(GcalConfig::workdayEnd(), 18, 0);
        $wStart = (int)mktime($sh, $sm, 0, (int)date('n', $dayStart), (int)date('j', $dayStart), (int)date('Y', $dayStart));
        $wEnd = (int)mktime($eh, $em, 0, (int)date('n', $dayStart), (int)date('j', $dayStart), (int)date('Y', $dayStart));
        if ($wEnd <= $wStart) {
            $wEnd = $wStart + 9 * 3600;
        }
        $count = count($tasks);
        $slotSize = (int)floor(($wEnd - $wStart) / $count);
        if ($slotSize < 15 * 60) {
            $slotSize = 15 * 60;
        }
        $doneCal = trim((string)$tokenRow['DONE_CALENDAR_ID']);
        for ($i = 0; $i < $count; $i++) {
            $t = $tasks[$i];
            $tid = (int)$t['ID'];
            $slotStart = $wStart + ($i * $slotSize);
            $slotEnd = min($slotStart + $slotSize, $wEnd);
            if ($slotEnd <= $slotStart) {
                $slotEnd = $slotStart + 15 * 60;
            }
            $event = self::buildEvent($t, $slotStart, $slotEnd, $userId);
            self::upsertGoogleEvent('task', $tid, $userId, $tokenRow, $event, $i + 1, $doneCal);
        }
        return true;
    }

    /**
     * @param array<string,mixed> $tokenRow
     * @param array<string,mixed> $event
     */
    private static function upsertGoogleEvent(
        string $kind,
        int $sourceId,
        int $userId,
        array $tokenRow,
        array $event,
        int $slotIndex = 0,
        ?string $doneCal = null
    ): bool {
        $activeCal = trim((string)$tokenRow['ACTIVE_CALENDAR_ID']);
        if ($activeCal === '') {
            return false;
        }
        if ($doneCal === null) {
            $doneCal = trim((string)$tokenRow['DONE_CALENDAR_ID']);
        }
        $link = GcalSyncRepository::getLinkByKind($kind, $sourceId, $userId);
        $eventId = $link ? trim((string)$link['EVENT_ID']) : '';
        $eventEtag = $link ? trim((string)$link['EVENT_ETAG']) : '';

        if ($eventId !== '' && $doneCal !== '' && $link
            && trim((string)$link['DONE_CALENDAR_ID']) === $doneCal
            && trim((string)$link['ACTIVE_CALENDAR_ID']) === $activeCal
            && $doneCal !== $activeCal
        ) {
            $mv = GcalApi::moveEvent($userId, $doneCal, $eventId, $activeCal);
            if (is_array($mv)) {
                $eventId = (string)($mv['id'] ?? $eventId);
                $eventEtag = (string)($mv['etag'] ?? $eventEtag);
            }
        }

        if ($eventId === '') {
            $resp = GcalApi::insertEvent($userId, $activeCal, $event);
            if (is_array($resp)) {
                $eventId = (string)($resp['id'] ?? '');
                $eventEtag = (string)($resp['etag'] ?? '');
            }
        } else {
            $resp = GcalApi::patchEvent($userId, $activeCal, $eventId, $event);
            if (is_array($resp)) {
                $eventEtag = (string)($resp['etag'] ?? $eventEtag);
            }
        }
        if ($eventId === '') {
            return false;
        }
        $start = (string)(($event['start']['dateTime'] ?? ''));
        $end = (string)(($event['end']['dateTime'] ?? ''));
        GcalSyncRepository::upsertLinkByKind($kind, $sourceId, $userId, [
            'active_calendar_id' => $activeCal,
            'done_calendar_id' => $doneCal,
            'event_id' => $eventId,
            'event_etag' => $eventEtag,
            'slot_index' => $slotIndex,
            'sync_hash' => md5($kind . '|' . $sourceId . '|' . $userId . '|' . $start . '|' . $end),
            'last_sync_dir' => 'outbound',
        ]);
        return true;
    }

    private static function deleteGoogleForKind(string $kind, int $sourceId, int $userId = 0): bool
    {
        $links = $userId > 0
            ? array_filter([GcalSyncRepository::getLinkByKind($kind, $sourceId, $userId)])
            : GcalSyncRepository::linksForKind($kind, $sourceId);
        $ok = true;
        foreach ($links as $link) {
            if (!is_array($link)) {
                continue;
            }
            $uid = (int)$link['ID_USER'];
            $eventId = trim((string)$link['EVENT_ID']);
            $cals = array_unique(array_filter([
                trim((string)$link['ACTIVE_CALENDAR_ID']),
                trim((string)$link['DONE_CALENDAR_ID']),
            ]));
            if ($eventId !== '') {
                $deleted = false;
                foreach ($cals as $cal) {
                    if (GcalApi::deleteEvent($uid, $cal, $eventId)) {
                        $deleted = true;
                        break;
                    }
                }
                if (!$deleted) {
                    $ok = false;
                }
            }
            GcalSyncRepository::deleteLinkByKind($kind, $sourceId, $uid);
        }
        return $ok;
    }

    private static function syncCalendarEvent(int $eventId, int $forceUser = 0): bool
    {
        if ($eventId <= 0 || !class_exists('EventsRepository', false)) {
            return false;
        }
        $ev = EventsRepository::find($eventId);
        if (!$ev) {
            return self::deleteGoogleForKind('event', $eventId, $forceUser);
        }
        $op = (int)($ev['id_operator'] ?? 0);
        if ($forceUser > 0) {
            $op = $forceUser;
        }
        if ($op <= 0) {
            return true;
        }
        $tokenRow = GcalSyncRepository::getToken($op);
        if ($tokenRow === null || trim((string)$tokenRow['ACTIVE_CALENDAR_ID']) === '') {
            return false;
        }
        $start = (int)($ev['dtstart'] ?? 0);
        $end = (int)($ev['dtend'] ?? 0);
        if ($start <= 0 || $end <= $start) {
            return false;
        }
        $name = trim((string)($ev['name'] ?? ''));
        if ($name === '') {
            $name = t('gcal.event.default_title', ['id' => (string)$eventId]);
        }
        $body = self::buildGenericEvent(
            'event',
            $eventId,
            $op,
            $name,
            (string)($ev['descr'] ?? ''),
            $start,
            $end,
            false
        );
        return self::upsertGoogleEvent('event', $eventId, $op, $tokenRow, $body);
    }

    private static function syncOrder(int $orderId, int $forceUser = 0): bool
    {
        if ($orderId <= 0 || !class_exists('OrdersRepository', false)) {
            return false;
        }
        $ord = OrdersRepository::find($orderId);
        if (!$ord) {
            return self::deleteGoogleForKind('order', $orderId, $forceUser);
        }
        $eventUse = (int)($ord['id_event_use'] ?? $ord['ID_EVENT_USE'] ?? 0);
        if ($eventUse > 0 && GcalConfig::syncEvents()) {
            // Prefer calendar event link — drop order Google event if any.
            self::deleteGoogleForKind('order', $orderId, $forceUser);
            return true;
        }
        $status = (string)($ord['status'] ?? $ord['STATUS'] ?? '');
        if (class_exists('OrdersRepository', false)
            && !in_array($status, OrdersRepository::NEW_STATUSES, true)
        ) {
            return self::deleteGoogleForKind('order', $orderId, $forceUser);
        }
        $op = (int)($ord['id_cosmetolog'] ?? $ord['ID_COSMETOLOG'] ?? 0);
        if ($forceUser > 0) {
            $op = $forceUser;
        }
        if ($op <= 0) {
            return true;
        }
        $tokenRow = GcalSyncRepository::getToken($op);
        if ($tokenRow === null || trim((string)$tokenRow['ACTIVE_CALENDAR_ID']) === '') {
            return false;
        }
        $start = (int)($ord['dt_event'] ?? $ord['DT_EVENT_NEW'] ?? 0);
        if ($start <= 0) {
            return false;
        }
        $lines = OrdersRepository::decodeCart((string)($ord['cart'] ?? $ord['CART'] ?? ''));
        $duration = 3600;
        if (class_exists('BookingOccupancy', false) && method_exists('BookingOccupancy', 'cartDurationSecPublic')) {
            $duration = max(900, BookingOccupancy::cartDurationSecPublic($lines));
        } elseif (class_exists('BookingSlots', false)) {
            $duration = (int)BookingSlots::DEFAULT_DURATION_SEC;
        }
        $name = t('gcal.order.default_title', ['id' => (string)$orderId]);
        $body = self::buildGenericEvent('order', $orderId, $op, $name, '', $start, $start + $duration, false);
        return self::upsertGoogleEvent('order', $orderId, $op, $tokenRow, $body);
    }

    private static function syncAvailabilitySource(int $workweekId, int $forceUser = 0): bool
    {
        if ($workweekId <= 0 || !class_exists('WorkweeksRepository', false)) {
            return false;
        }
        $row = WorkweeksRepository::find($workweekId);
        if (!$row) {
            return self::deleteGoogleForKind('availability', $workweekId, $forceUser);
        }
        $op = (int)($row['id_operator'] ?? $row['ID_OPERATOR'] ?? 0);
        if ($forceUser > 0) {
            $op = $forceUser;
        }
        if ($op <= 0) {
            return true;
        }
        $tokenRow = GcalSyncRepository::getToken($op);
        if ($tokenRow === null || trim((string)$tokenRow['ACTIVE_CALENDAR_ID']) === '') {
            return false;
        }
        $day = (int)($row['dt'] ?? $row['DT'] ?? 0);
        $priceCol = (int)($row['price_col'] ?? $row['PRICE_COL'] ?? 1);
        [$startHm, $endHm] = self::shiftWindow($priceCol);
        [$sh, $sm] = self::parseHhmm($startHm, 9, 0);
        [$eh, $em] = self::parseHhmm($endHm, 18, 0);
        $start = (int)mktime($sh, $sm, 0, (int)date('n', $day), (int)date('j', $day), (int)date('Y', $day));
        $end = (int)mktime($eh, $em, 0, (int)date('n', $day), (int)date('j', $day), (int)date('Y', $day));
        if ($end <= $start) {
            $end = $start + 8 * 3600;
        }
        $title = t('gcal.availability.title');
        $body = self::buildGenericEvent(
            'availability',
            $workweekId,
            $op,
            $title,
            t('gcal.availability.descr'),
            $start,
            $end,
            true
        );
        return self::upsertGoogleEvent('availability', $workweekId, $op, $tokenRow, $body);
    }

    /**
     * @return array{0:string,1:string}
     */
    private static function shiftWindow(int $priceCol): array
    {
        $n = max(1, min(9, $priceCol));
        $start = trim((string)Config::get('workweeks', 'shift_' . $n . '_start', ''));
        $end = trim((string)Config::get('workweeks', 'shift_' . $n . '_end', ''));
        if ($start === '' || $end === '') {
            return [GcalConfig::workdayStart(), GcalConfig::workdayEnd()];
        }
        return [$start, $end];
    }

    private static function rebuildAvailabilityHorizon(): int
    {
        if (!class_exists('WorkweeksRepository', false) || !Database::tableExists('base_workweeks')) {
            return 0;
        }
        $n = 0;
        $from = (int)mktime(0, 0, 0);
        $to = $from + GcalConfig::availabilityHorizonDays() * 86400;
        $byDay = WorkweeksRepository::listForDayRange($from, $to);
        foreach ($byDay as $rows) {
            if (!is_array($rows)) {
                continue;
            }
            foreach ($rows as $row) {
                $id = (int)($row['id'] ?? $row['ID'] ?? 0);
                $op = (int)($row['id_operator'] ?? $row['ID_OPERATOR'] ?? 0);
                if ($id <= 0 || $op <= 0 || !GcalConfig::staffCalendarReady($op)) {
                    continue;
                }
                if (self::syncAvailabilitySource($id, $op)) {
                    $n++;
                }
            }
        }
        return $n;
    }

    /**
     * Pull Google event start → update local only when Google etag changed and no pending outbound.
     */
    private static function reconcileDeadlines(int $limit): int
    {
        if ($limit <= 0 || !GcalConfig::enabled()) {
            return 0;
        }
        $activeIn = implode(',', array_map('intval', GcalConfig::activeStatusIds()));
        $table = GcalSyncRepository::useKindLinks() ? 'base_gcal_links' : 'base_gcal_task_links';
        $joinCol = GcalSyncRepository::useKindLinks() ? 'l.SOURCE_ID' : 'l.ID_TASK';
        $kindFilter = GcalSyncRepository::useKindLinks() ? " AND l.KIND = 'task'" : '';
        $sql = "SELECT l.*, n.STATUS, n.DT_DEADLINE, n.DT_STARTLINE, n.NAME, n.DISABLED"
            . (Database::columnExists('base_news', 'TIME_SEC') ? ', n.TIME_SEC' : '')
            . " FROM $table l
                INNER JOIN base_news n ON n.ID = $joinCol
                WHERE n.TYPE = 2 AND n.DISABLED = 0
                  AND n.STATUS IN ($activeIn)
                  AND l.EVENT_ID <> ''
                  AND l.LAST_SYNC_DIR NOT IN ('inbound', 'outbound_pending')
                  $kindFilter
                ORDER BY l.DT_UPDATE ASC
                LIMIT " . max(1, $limit);
        $rows = Database::pdo()->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $n = 0;
        foreach ($rows as $link) {
            $sourceId = (int)($link['SOURCE_ID'] ?? $link['ID_TASK'] ?? 0);
            if (self::isMirrorNews($sourceId)) {
                continue;
            }
            if (GcalSyncRepository::hasPendingQueue('task', $sourceId)) {
                continue;
            }
            if (self::reconcileOne($link)) {
                $n++;
            }
        }
        return $n;
    }

    /**
     * @param array<string,mixed> $link
     */
    private static function reconcileOne(array $link): bool
    {
        $userId = (int)$link['ID_USER'];
        $taskId = (int)($link['SOURCE_ID'] ?? $link['ID_TASK'] ?? 0);
        $eventId = trim((string)$link['EVENT_ID']);
        $storedEtag = trim((string)($link['EVENT_ETAG'] ?? ''));
        $cals = array_unique(array_filter([
            trim((string)$link['ACTIVE_CALENDAR_ID']),
            trim((string)$link['DONE_CALENDAR_ID']),
        ]));
        $ev = null;
        $calUsed = '';
        foreach ($cals as $cal) {
            $ev = GcalApi::getEvent($userId, $cal, $eventId);
            if ($ev !== null) {
                $calUsed = $cal;
                break;
            }
        }
        if ($ev === null || $calUsed === '') {
            return false;
        }
        $remoteEtag = trim((string)($ev['etag'] ?? ''));
        // Etag unchanged → Google did not edit; do not overwrite local.
        if ($storedEtag !== '' && $remoteEtag !== '' && $storedEtag === $remoteEtag) {
            return false;
        }
        if ($storedEtag !== '' && $remoteEtag === '') {
            return false;
        }

        $start = self::eventStartTs($ev);
        $end = self::eventEndTs($ev);
        if ($start <= 0) {
            return false;
        }

        $task = self::taskRow($taskId);
        if ($task === null || !empty($task['DISABLED'])) {
            return false;
        }

        $patch = [];
        if (self::taskHasExactTime($task) || (GcalConfig::taskTimesEnabled() && $end > $start)) {
            $patch['DT_STARTLINE'] = $start;
            if (Database::columnExists('base_news', 'TIME_SEC')) {
                $patch['TIME_SEC'] = max(60, $end > $start ? $end - $start : 3600);
            }
            $dayStart = (int)mktime(0, 0, 0, (int)date('n', $start), (int)date('j', $start), (int)date('Y', $start));
            if ((int)$task['DT_DEADLINE'] !== $dayStart) {
                $patch['DT_DEADLINE'] = $dayStart;
            }
        } else {
            $dayStart = (int)mktime(0, 0, 0, (int)date('n', $start), (int)date('j', $start), (int)date('Y', $start));
            $oldDl = (int)$link['DT_DEADLINE'];
            $oldDay = $oldDl > 0
                ? (int)mktime(0, 0, 0, (int)date('n', $oldDl), (int)date('j', $oldDl), (int)date('Y', $oldDl))
                : 0;
            if ($dayStart === $oldDay) {
                GcalSyncRepository::upsertLink($taskId, $userId, [
                    'event_etag' => $remoteEtag !== '' ? $remoteEtag : (string)($ev['etag'] ?? $link['EVENT_ETAG']),
                    'last_sync_dir' => 'outbound',
                ]);
                return false;
            }
            $patch['DT_DEADLINE'] = $dayStart;
        }

        // Direct SQL — avoid NewsRepository::update enqueue / outbound_pending loop.
        $sets = [];
        $params = [];
        foreach ($patch as $col => $val) {
            if (!Database::columnExists('base_news', $col)) {
                continue;
            }
            $sets[] = '`' . $col . '` = ?';
            $params[] = $val;
        }
        if ($sets !== []) {
            $sets[] = 'DT_UPDATE = ?';
            $params[] = time();
            $params[] = $taskId;
            Database::pdo()->prepare(
                'UPDATE base_news SET ' . implode(', ', $sets) . ' WHERE ID = ?'
            )->execute($params);
        }
        GcalSyncRepository::upsertLink($taskId, $userId, [
            'event_etag' => $remoteEtag !== '' ? $remoteEtag : (string)($ev['etag'] ?? ''),
            'last_sync_dir' => 'inbound',
            'sync_hash' => md5($taskId . '|in|' . $start . '|' . $end),
        ]);
        if (class_exists('CommentsRepository')) {
            try {
                CommentsRepository::add(
                    $taskId,
                    $userId,
                    t('gcal.inbound.deadline', ['date' => date('d.m.Y H:i', $start)])
                );
            } catch (Throwable $e) {
                // optional
            }
        }
        return true;
    }

    private static function pullForeignMirrors(int $limit): int
    {
        if ($limit <= 0 || !GcalConfig::enabled() || !Database::tableExists('base_gcal_mirrors')) {
            return 0;
        }
        $localInstance = GcalConfig::instanceId();
        $n = 0;
        $checked = 0;
        foreach (GcalSyncRepository::staffOverview() as $s) {
            if ($checked >= $limit) {
                break;
            }
            if (empty($s['connected']) || trim((string)$s['active_cal']) === '') {
                continue;
            }
            $uid = (int)$s['ID'];
            $cal = trim((string)$s['active_cal']);
            $checked++;
            $timeMin = gmdate('Y-m-d\TH:i:s\Z', time() - 7 * 86400);
            $timeMax = gmdate('Y-m-d\TH:i:s\Z', time() + 60 * 86400);
            $page = GcalApi::listEvents($uid, $cal, [
                'timeMin' => $timeMin,
                'timeMax' => $timeMax,
                'singleEvents' => 'true',
                'maxResults' => 50,
            ]);
            if ($page === null || empty($page['items']) || !is_array($page['items'])) {
                continue;
            }
            $seenRemote = [];
            foreach ($page['items'] as $ev) {
                if (!is_array($ev)) {
                    continue;
                }
                $priv = is_array($ev['extendedProperties']['private'] ?? null)
                    ? $ev['extendedProperties']['private']
                    : [];
                $integration = (string)($priv['integration'] ?? '');
                if ($integration !== 'freesaas_gcal' && $integration !== 'freesaas_gcal_my_tasks') {
                    continue;
                }
                $remoteInstance = trim((string)($priv['instance_id'] ?? ''));
                if ($remoteInstance === '' || $remoteInstance === $localInstance) {
                    continue;
                }
                $sourceKind = trim((string)($priv['source_kind'] ?? 'task'));
                if ($sourceKind === 'availability') {
                    continue;
                }
                $remoteEventId = trim((string)($ev['id'] ?? ''));
                if ($remoteEventId === '') {
                    continue;
                }
                $seenRemote[$remoteEventId] = true;
                if (self::upsertForeignMirror($uid, $cal, $ev, $priv, $remoteInstance)) {
                    $n++;
                }
            }
            foreach (GcalSyncRepository::mirrorsForUser($uid) as $m) {
                $rid = trim((string)$m['REMOTE_EVENT_ID']);
                if ($rid !== '' && !isset($seenRemote[$rid])
                    && trim((string)$m['CALENDAR_ID']) === $cal
                ) {
                    // Soft-disable local mirror when remote gone from window (best-effort).
                    $newsId = (int)$m['ID_NEWS'];
                    if ($newsId > 0) {
                        NewsRepository::softDelete($newsId, $uid);
                    }
                    GcalSyncRepository::deleteMirror((int)$m['ID']);
                }
            }
        }
        return $n;
    }

    /**
     * @param array<string,mixed> $ev
     * @param array<string,mixed> $priv
     */
    private static function upsertForeignMirror(
        int $userId,
        string $calendarId,
        array $ev,
        array $priv,
        string $remoteInstance
    ): bool {
        $remoteEventId = trim((string)($ev['id'] ?? ''));
        $start = self::eventStartTs($ev);
        $end = self::eventEndTs($ev);
        if ($remoteEventId === '' || $start <= 0) {
            return false;
        }
        if ($end <= $start) {
            $end = $start + 3600;
        }
        $allowParallel = ((string)($priv['allow_parallel'] ?? '0')) === '1' ? 1 : 0;
        $summary = trim((string)($ev['summary'] ?? ''));
        if ($summary === '') {
            $summary = t('gcal.mirror.default_title');
        }
        $descr = trim((string)($ev['description'] ?? ''));
        $hash = md5($remoteEventId . '|' . $start . '|' . $end . '|' . $summary . '|' . $allowParallel);
        $exist = GcalSyncRepository::findMirrorByRemote($userId, $remoteEventId);
        $folderId = self::ensureMirrorFolder();
        if ($exist) {
            if ((string)$exist['LAST_HASH'] === $hash) {
                return false;
            }
            $newsId = (int)$exist['ID_NEWS'];
            if ($newsId > 0) {
                $pdo = Database::pdo();
                $sets = ['NAME = ?', 'BIG = ?', 'DT_STARTLINE = ?', 'DT_DEADLINE = ?', 'DT_UPDATE = ?'];
                $params = [$summary, $descr, $start, (int)mktime(0, 0, 0, (int)date('n', $start), (int)date('j', $start), (int)date('Y', $start)), time()];
                if (Database::columnExists('base_news', 'TIME_SEC')) {
                    $sets[] = 'TIME_SEC = ?';
                    $params[] = $end - $start;
                }
                if (Database::columnExists('base_news', 'ALLOW_PARALLEL')) {
                    $sets[] = 'ALLOW_PARALLEL = ?';
                    $params[] = $allowParallel;
                }
                $params[] = $newsId;
                $pdo->prepare('UPDATE base_news SET ' . implode(', ', $sets) . ' WHERE ID = ?')->execute($params);
            }
            GcalSyncRepository::upsertMirror([
                'id_news' => $newsId,
                'id_user' => $userId,
                'remote_instance' => $remoteInstance,
                'remote_event_id' => $remoteEventId,
                'calendar_id' => $calendarId,
                'allow_parallel' => $allowParallel,
                'last_hash' => $hash,
            ]);
            return true;
        }

        $newsId = NewsRepository::create([
            'NAME' => $summary,
            'SHORT' => '[sys:gcal_ext]',
            'BIG' => $descr,
            'TYPE' => 2,
            'STATUS' => 1,
            'ID_CURATOR' => $userId,
            'USERS_RESP' => '#' . $userId . '#',
            'DT_DEADLINE' => (int)mktime(0, 0, 0, (int)date('n', $start), (int)date('j', $start), (int)date('Y', $start)),
            'DT_STARTLINE' => $start,
            'TIME_SEC' => $end - $start,
            'ALLOW_PARALLEL' => $allowParallel,
            'PID' => $folderId,
            'HAS_CHILDREN' => 0,
        ], $userId);
        // create() enqueues gcal — remove queue noise for mirrors
        GcalSyncRepository::upsertMirror([
            'id_news' => $newsId,
            'id_user' => $userId,
            'remote_instance' => $remoteInstance,
            'remote_event_id' => $remoteEventId,
            'calendar_id' => $calendarId,
            'allow_parallel' => $allowParallel,
            'last_hash' => $hash,
        ]);
        return true;
    }

    private static function ensureMirrorFolder(): int
    {
        if (method_exists('NewsRepository', 'ensureSysFolder')) {
            return (int)NewsRepository::ensureSysFolder('gcal_ext', t('gcal.mirror.folder'));
        }
        $code = '[sys:gcal_ext]';
        $st = Database::pdo()->prepare(
            "SELECT ID FROM base_news
             WHERE TYPE = 2 AND HAS_CHILDREN = 1 AND DISABLED = 0 AND SHORT = ?
             LIMIT 1"
        );
        $st->execute([$code]);
        $id = (int)$st->fetchColumn();
        if ($id > 0) {
            return $id;
        }
        return NewsRepository::create([
            'NAME' => t('gcal.mirror.folder'),
            'SHORT' => $code,
            'BIG' => '',
            'TYPE' => 2,
            'HAS_CHILDREN' => 1,
            'IGNORE_FOLDER' => 1,
            'PID' => 0,
        ], Auth::userId() > 0 ? Auth::userId() : 1);
    }

    /**
     * @param array<string,mixed> $task
     * @return array<string,mixed>
     */
    private static function buildEvent(array $task, int $slotStart, int $slotEnd, int $userId): array
    {
        $tid = (int)$task['ID'];
        $name = trim((string)$task['NAME']);
        if ($name === '') {
            $name = 'Task';
        }
        $allow = (int)($task['ALLOW_PARALLEL'] ?? 1) === 1;
        return self::buildGenericEvent(
            'task',
            $tid,
            $userId,
            '#' . $tid . ' ' . $name,
            "FreeSaaS gcal task sync\nTask ID: " . $tid,
            $slotStart,
            $slotEnd,
            $allow
        );
    }

    /**
     * @return array<string,mixed>
     */
    private static function buildGenericEvent(
        string $kind,
        int $sourceId,
        int $userId,
        string $summary,
        string $description,
        int $start,
        int $end,
        bool $allowParallel
    ): array {
        return [
            'summary' => $summary,
            'description' => $description,
            'start' => ['dateTime' => gmdate('Y-m-d\TH:i:s\Z', $start), 'timeZone' => 'UTC'],
            'end' => ['dateTime' => gmdate('Y-m-d\TH:i:s\Z', $end), 'timeZone' => 'UTC'],
            'transparency' => $allowParallel ? 'transparent' : 'opaque',
            'extendedProperties' => [
                'private' => [
                    'integration' => 'freesaas_gcal',
                    'instance_id' => GcalConfig::instanceId(),
                    'source_kind' => $kind,
                    'source_id' => (string)$sourceId,
                    'task_id' => $kind === 'task' ? (string)$sourceId : '',
                    'assignee_user_id' => (string)$userId,
                    'allow_parallel' => $allowParallel ? '1' : '0',
                ],
            ],
        ];
    }

    /**
     * @param array<string,mixed> $ev
     */
    private static function eventStartTs(array $ev): int
    {
        return self::eventPartTs($ev['start'] ?? null);
    }

    /**
     * @param array<string,mixed> $ev
     */
    private static function eventEndTs(array $ev): int
    {
        return self::eventPartTs($ev['end'] ?? null);
    }

    /**
     * @param mixed $s
     */
    private static function eventPartTs($s): int
    {
        if (!is_array($s)) {
            return 0;
        }
        if (!empty($s['dateTime'])) {
            $t = strtotime((string)$s['dateTime']);
            return $t !== false ? $t : 0;
        }
        if (!empty($s['date'])) {
            $t = strtotime((string)$s['date'] . ' 00:00:00');
            return $t !== false ? $t : 0;
        }
        return 0;
    }

    /**
     * @return array{0:int,1:int}
     */
    private static function parseHhmm(string $v, int $dh, int $dm): array
    {
        if (preg_match('/^(\d{1,2}):(\d{2})$/', $v, $m)) {
            return [(int)$m[1], (int)$m[2]];
        }
        return [$dh, $dm];
    }
}
