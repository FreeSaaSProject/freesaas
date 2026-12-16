<?php
declare(strict_types=1);

/**
 * Staff meetings: base_events rows with KIND='meeting' + base_event_attendees.
 * Meetings are stored with ENABLED=0 / IS_BLOCK=0 so visit load, budget and stock
 * reports ignore them; the spa day/week timeline filters KIND='meeting' out
 * (see visitOnlySql). Google Calendar stays per-user OAuth in the gcal module.
 */
final class CalendarMeetings
{
    public const KIND_VISIT = 'visit';
    public const KIND_MEETING = 'meeting';
    public const KIND_BLOCK = 'block';

    public const STATUS_PENDING = 'pending';
    public const STATUS_ACCEPTED = 'accepted';
    public const STATUS_DECLINED = 'declined';

    /** @var list<string> */
    public const STATUSES = [self::STATUS_PENDING, self::STATUS_ACCEPTED, self::STATUS_DECLINED];

    /** Max meeting length in seconds (guards typos). */
    private const MAX_SECONDS = 14 * 86400;

    public static function columnReady(): bool
    {
        return Database::tableExists('base_events') && Database::columnExists('base_events', 'KIND');
    }

    public static function schemaReady(): bool
    {
        return self::columnReady() && Database::tableExists('base_event_attendees');
    }

    /** Feature flag on and schema migrated. */
    public static function enabled(): bool
    {
        return CalendarConfig::meetingsEnabled() && self::schemaReady();
    }

    /**
     * SQL suffix that hides meetings from visit-oriented queries ('' when KIND is absent).
     *
     * @param string $alias table alias with trailing dot, e.g. 'e.'
     */
    public static function visitOnlySql(string $alias = ''): string
    {
        if (!self::columnReady()) {
            return '';
        }

        return " AND {$alias}KIND <> '" . self::KIND_MEETING . "'";
    }

    /**
     * Meetings overlapping [from, to) where the user organizes or attends.
     *
     * @return list<array<string,mixed>>
     */
    public static function listForUser(int $userId, int $from, int $to): array
    {
        if ($userId < 1 || $to <= $from || !self::schemaReady()) {
            return [];
        }
        $st = Database::pdo()->prepare(
            "SELECT e.ID AS id, e.NAME AS title, e.DESCR AS descr, e.DTSTART AS dtstart, e.DTEND AS dtend,
                    e.ID_OPERATOR AS organizer_id
             FROM base_events e
             WHERE e.KIND = ? AND e.DTSTART < ? AND e.DTEND > ?
               AND (e.ID_OPERATOR = ? OR EXISTS (
                    SELECT 1 FROM base_event_attendees a WHERE a.event_id = e.ID AND a.user_id = ?
               ))
             ORDER BY e.DTSTART ASC, e.ID ASC
             LIMIT 500"
        );
        $st->execute([self::KIND_MEETING, $to, $from, $userId, $userId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $ids = [];
        foreach ($rows as $r) {
            $ids[] = (int)$r['id'];
        }
        $att = self::attendeesFor($ids);
        $out = [];
        foreach ($rows as $r) {
            $id = (int)$r['id'];
            $r['id'] = $id;
            $r['organizer_id'] = (int)$r['organizer_id'];
            $r['dtstart'] = (int)$r['dtstart'];
            $r['dtend'] = (int)$r['dtend'];
            $r['attendees'] = $att[$id] ?? [];
            $mine = '';
            foreach ($r['attendees'] as $a) {
                if ((int)$a['user_id'] === $userId) {
                    $mine = (string)$a['status'];
                    break;
                }
            }
            $r['my_status'] = $mine;
            $out[] = $r;
        }

        return $out;
    }

    /**
     * @param list<int> $eventIds
     * @return array<int,list<array{user_id:int,status:string}>>
     */
    public static function attendeesFor(array $eventIds): array
    {
        $eventIds = array_values(array_unique(array_filter(array_map('intval', $eventIds), static fn(int $i): bool => $i > 0)));
        if ($eventIds === [] || !Database::tableExists('base_event_attendees')) {
            return [];
        }
        $in = implode(',', array_fill(0, count($eventIds), '?'));
        $st = Database::pdo()->prepare(
            "SELECT event_id, user_id, status FROM base_event_attendees WHERE event_id IN ($in) ORDER BY user_id ASC"
        );
        $st->execute($eventIds);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $out[(int)$row['event_id']][] = [
                'user_id' => (int)$row['user_id'],
                'status' => (string)$row['status'],
            ];
        }

        return $out;
    }

    /**
     * @param array{title?:string,descr?:string,dtstart:int,dtend:int,attendees:list<int>} $data
     * @return int new event id
     */
    public static function create(int $organizerId, array $data): int
    {
        if (!self::schemaReady()) {
            throw new RuntimeException(t('calendar.meetings.err.schema'));
        }
        $start = (int)($data['dtstart'] ?? 0);
        $end = (int)($data['dtend'] ?? 0);
        if ($organizerId < 1 || $start <= 0 || $end <= $start) {
            throw new InvalidArgumentException(t('calendar.meetings.err.time'));
        }
        if ($end - $start > self::MAX_SECONDS) {
            throw new InvalidArgumentException(t('calendar.meetings.err.too_long'));
        }
        $title = trim((string)($data['title'] ?? ''));
        if (mb_strlen($title) > 255) {
            $title = mb_substr($title, 0, 255);
        }

        $staff = UsersRepository::staffNamesIncluding([]);
        $attendees = [];
        foreach ((array)($data['attendees'] ?? []) as $uid) {
            $uid = (int)$uid;
            if ($uid > 0 && $uid !== $organizerId && isset($staff[$uid])) {
                $attendees[$uid] = true;
            }
        }
        if ($attendees === []) {
            throw new InvalidArgumentException(t('calendar.meetings.err.attendees'));
        }

        $pdo = Database::pdo();
        $now = time();
        $pdo->beginTransaction();
        try {
            $st = $pdo->prepare(
                "INSERT INTO base_events
                 (ID_OPERATOR, ID_OPERATOR_CREATE, ID_USER, DTCREATE, DTSTART, DTEND, DTUPDATE,
                  DESCR, PHONE, NAME, IS_BLOCK, ENABLED, KIND)
                 VALUES (?, ?, 0, ?, ?, ?, ?, ?, '', ?, 0, 0, ?)"
            );
            $st->execute([
                $organizerId,
                $organizerId,
                $now,
                $start,
                $end,
                $now,
                trim((string)($data['descr'] ?? '')),
                $title,
                self::KIND_MEETING,
            ]);
            $id = (int)$pdo->lastInsertId();
            $ins = $pdo->prepare(
                'INSERT INTO base_event_attendees (event_id, user_id, status, updated_at) VALUES (?, ?, ?, ?)'
            );
            $ins->execute([$id, $organizerId, self::STATUS_ACCEPTED, $now]);
            foreach (array_keys($attendees) as $uid) {
                $ins->execute([$id, (int)$uid, self::STATUS_PENDING, $now]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        EventBus::emit('calendar.meeting.created', [
            'event_id' => $id,
            'organizer_id' => $organizerId,
            'title' => $title,
            'dtstart' => $start,
            'dtend' => $end,
            'attendee_ids' => array_keys($attendees),
        ]);

        return $id;
    }

    /** Attendee answers for their own row. */
    public static function respond(int $eventId, int $userId, string $status): void
    {
        if (!in_array($status, [self::STATUS_ACCEPTED, self::STATUS_DECLINED], true)) {
            throw new InvalidArgumentException(t('calendar.meetings.err.status'));
        }
        if ($eventId < 1 || $userId < 1 || !self::schemaReady()) {
            throw new InvalidArgumentException(t('calendar.meetings.err.not_found'));
        }
        $st = Database::pdo()->prepare(
            'UPDATE base_event_attendees a
             INNER JOIN base_events e ON e.ID = a.event_id AND e.KIND = ?
             SET a.status = ?, a.updated_at = ?
             WHERE a.event_id = ? AND a.user_id = ?'
        );
        $st->execute([self::KIND_MEETING, $status, time(), $eventId, $userId]);
        if ($st->rowCount() < 1) {
            $chk = Database::pdo()->prepare('SELECT 1 FROM base_event_attendees WHERE event_id = ? AND user_id = ?');
            $chk->execute([$eventId, $userId]);
            if (!$chk->fetchColumn()) {
                throw new InvalidArgumentException(t('calendar.meetings.err.not_found'));
            }
        }
        EventBus::emit('calendar.meeting.responded', [
            'event_id' => $eventId,
            'user_id' => $userId,
            'status' => $status,
        ]);
    }

    /** Organizer (or SUPERADMIN_ACCESS) cancels the meeting. */
    public static function cancel(int $eventId, int $userId): void
    {
        if ($eventId < 1 || !self::schemaReady()) {
            throw new InvalidArgumentException(t('calendar.meetings.err.not_found'));
        }
        $st = Database::pdo()->prepare('SELECT ID_OPERATOR FROM base_events WHERE ID = ? AND KIND = ? LIMIT 1');
        $st->execute([$eventId, self::KIND_MEETING]);
        $organizer = $st->fetchColumn();
        if ($organizer === false) {
            throw new InvalidArgumentException(t('calendar.meetings.err.not_found'));
        }
        if ((int)$organizer !== $userId && !Auth::capability('SUPERADMIN_ACCESS')) {
            throw new InvalidArgumentException(t('calendar.meetings.err.forbidden'));
        }
        $pdo = Database::pdo();
        $pdo->prepare('DELETE FROM base_event_attendees WHERE event_id = ?')->execute([$eventId]);
        $pdo->prepare('DELETE FROM base_events WHERE ID = ? AND KIND = ?')->execute([$eventId, self::KIND_MEETING]);
        EventBus::emit('calendar.meeting.cancelled', ['event_id' => $eventId, 'user_id' => $userId]);
    }
}
