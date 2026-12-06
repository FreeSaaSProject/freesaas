<?php
declare(strict_types=1);

/** Pull Clientics clients into base_clients (day-scoped list API). */
final class ClienticsClientsImporter
{
    /**
     * @return array{
     *   ok:bool,
     *   dry_run:bool,
     *   from:string,
     *   to:string,
     *   days:int,
     *   fetched:int,
     *   created:int,
     *   updated:int,
     *   linked:int,
     *   skipped:int,
     *   error?:string,
     *   sample_errors?:list<string>
     * }
     */
    public static function run(string $from, string $to, bool $dryRun = false): array
    {
        $stats = [
            'ok' => false,
            'dry_run' => $dryRun,
            'from' => $from,
            'to' => $to,
            'days' => 0,
            'fetched' => 0,
            'created' => 0,
            'updated' => 0,
            'linked' => 0,
            'skipped' => 0,
            'sample_errors' => [],
        ];

        if (!ClienticsConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            ClienticsSyncStateRepository::mark('import_clients', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!ClienticsConfig::apiReady()) {
            $stats['error'] = 'api config incomplete';
            ClienticsSyncStateRepository::mark('import_clients', false, 'api config incomplete', $stats);
            return $stats;
        }
        if (!ClienticsIdMapRepository::tableReady()) {
            $stats['error'] = 'import id map missing — enable import module and migrate';
            ClienticsSyncStateRepository::mark('import_clients', false, (string)$stats['error'], $stats);
            return $stats;
        }
        if (!Database::tableExists('base_clients')) {
            $stats['error'] = 'base_clients missing';
            ClienticsSyncStateRepository::mark('import_clients', false, 'base_clients missing', $stats);
            return $stats;
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            $stats['error'] = 'from/to must be YYYY-MM-DD';
            ClienticsSyncStateRepository::mark('import_clients', false, (string)$stats['error'], $stats);
            return $stats;
        }
        if ($from > $to) {
            $stats['error'] = 'from > to';
            ClienticsSyncStateRepository::mark('import_clients', false, 'from > to', $stats);
            return $stats;
        }

        try {
            $ts = strtotime($from . ' 00:00:00');
            $end = strtotime($to . ' 00:00:00');
            if ($ts === false || $end === false) {
                $stats['error'] = 'invalid date range';
                ClienticsSyncStateRepository::mark('import_clients', false, (string)$stats['error'], $stats);
                return $stats;
            }
            $dayCount = (int)(($end - $ts) / 86400) + 1;
            if ($dayCount > 400) {
                $stats['error'] = 'date range too large (max 400 days)';
                ClienticsSyncStateRepository::mark('import_clients', false, (string)$stats['error'], $stats);
                return $stats;
            }

            $day = $from;
            $offset = 0;
            $stats['to'] = $to;
            while (true) {
                $chunk = self::importPage($day, $offset, $dryRun, $stats);
                if (!$chunk['ok']) {
                    return $stats;
                }
                if (!empty($chunk['done'])) {
                    break;
                }
                $day = (string)$chunk['day'];
                $offset = (int)$chunk['offset'];
            }

            $stats['ok'] = true;
            ClienticsSyncStateRepository::mark('import_clients', true, '', $stats, $to);
            return $stats;
        } catch (Throwable $e) {
            $stats['error'] = $e->getMessage();
            ClienticsSyncStateRepository::mark('import_clients', false, $e->getMessage(), $stats);
            return $stats;
        }
    }

    /**
     * One API page for a day (LongJob crumb). Dedup via $stats['seen_ext'].
     *
     * @param array<string,mixed> $stats
     * @return array{ok:bool,done:bool,day:string,offset:int,error?:string}
     */
    public static function importPage(string $day, int $offset, bool $dryRun, array &$stats): array
    {
        $to = (string)($stats['to'] ?? $day);
        $offset = max(0, $offset);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
            $stats['error'] = 'invalid day';
            return ['ok' => false, 'done' => true, 'day' => $day, 'offset' => $offset, 'error' => (string)$stats['error']];
        }
        if ($day > $to) {
            return ['ok' => true, 'done' => true, 'day' => $day, 'offset' => 0];
        }

        $accountId = ClienticsConfig::accountId();
        if (!isset($stats['seen_ext']) || !is_array($stats['seen_ext'])) {
            $stats['seen_ext'] = [];
        }
        $seenExt = &$stats['seen_ext'];
        $limit = ClienticsConfig::pageLimit();
        $stats['pages'] = (int)($stats['pages'] ?? 0) + 1;

        $res = ClienticsApiClient::listClientsForDate($day, $offset, $limit);
        if (!$res['ok']) {
            $stats['error'] = (string)($res['error'] ?? 'fetch failed') . ' @' . $day;
            ClienticsSyncStateRepository::mark('import_clients', false, (string)$stats['error'], $stats, $day);
            return ['ok' => false, 'done' => true, 'day' => $day, 'offset' => $offset, 'error' => (string)$stats['error']];
        }
        $items = $res['items'] ?? [];
        if ($items !== []) {
            if (!isset($stats['days_seen']) || !is_array($stats['days_seen'])) {
                $stats['days_seen'] = [];
            }
            if (empty($stats['days_seen'][$day])) {
                $stats['days_seen'][$day] = true;
                $stats['days'] = (int)($stats['days'] ?? 0) + 1;
            }
            foreach ($items as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $extId = (string)($row['id'] ?? '');
                if ($extId !== '' && isset($seenExt[$extId])) {
                    continue;
                }
                if ($extId !== '') {
                    $seenExt[$extId] = true;
                }
                $stats['fetched'] = (int)($stats['fetched'] ?? 0) + 1;
                try {
                    $r = self::upsertOne($accountId, $row, $dryRun);
                    $stats[$r] = (int)($stats[$r] ?? 0) + 1;
                } catch (Throwable $e) {
                    $stats['skipped'] = (int)($stats['skipped'] ?? 0) + 1;
                    if (!isset($stats['sample_errors']) || !is_array($stats['sample_errors'])) {
                        $stats['sample_errors'] = [];
                    }
                    if (count($stats['sample_errors']) < 5) {
                        $stats['sample_errors'][] = $e->getMessage();
                    }
                }
            }
        }

        if ($items === [] || count($items) < $limit) {
            $nextDay = self::nextDay($day);
            if ($nextDay > $to) {
                return ['ok' => true, 'done' => true, 'day' => $nextDay, 'offset' => 0];
            }
            return ['ok' => true, 'done' => false, 'day' => $nextDay, 'offset' => 0];
        }
        $nextOffset = $offset + $limit;
        if ($nextOffset > 100000) {
            $nextDay = self::nextDay($day);
            if ($nextDay > $to) {
                return ['ok' => true, 'done' => true, 'day' => $nextDay, 'offset' => 0];
            }
            return ['ok' => true, 'done' => false, 'day' => $nextDay, 'offset' => 0];
        }
        return ['ok' => true, 'done' => false, 'day' => $day, 'offset' => $nextOffset];
    }

    private static function nextDay(string $day): string
    {
        $ts = strtotime($day . ' 00:00:00');
        if ($ts === false) {
            return $day;
        }
        return date('Y-m-d', $ts + 86400);
    }

    /**
     * @param array<string,mixed> $row
     * @return 'created'|'updated'|'linked'|'skipped'
     */
    private static function upsertOne(string $accountId, array $row, bool $dryRun): string
    {
        $extId = (string)($row['id'] ?? '');
        if ($extId === '' || $extId === '0') {
            return 'skipped';
        }
        if (!empty($row['deleted'])) {
            return 'skipped';
        }

        $phoneRaw = (string)($row['phone'] ?? $row['_phone'] ?? '');
        $tel = ClienticsPhone::normalize($phoneRaw);
        if ($tel === null) {
            return 'skipped';
        }

        $first = self::nullableStr($row['first_name'] ?? null);
        $second = self::nullableStr($row['second_name'] ?? null);
        $patron = self::nullableStr($row['patron_name'] ?? null);
        $name = trim((string)($row['name'] ?? ''));
        if ($name === '') {
            $parts = array_filter([$second, $first, $patron]);
            $name = $parts !== [] ? implode(' ', $parts) : $tel;
        }

        $mail = trim((string)($row['email'] ?? ''));
        $birthday = self::birthday($row['birth_date'] ?? null);
        $notes = self::nullableStr($row['client_memo'] ?? $row['comment'] ?? null);
        $enabled = empty($row['blocked']) ? 1 : 0;

        $mappedLocal = ClienticsIdMapRepository::findLocalId($accountId, 'client', $extId);
        $existing = $mappedLocal !== null ? ClientsRepository::find($mappedLocal) : null;
        if ($existing === null) {
            $existing = ClientsRepository::findByTel($tel);
        }

        $data = [
            'name' => $name,
            'tel' => $tel,
            'mail' => $mail,
            'birthday' => $birthday,
            'gender' => isset($existing['gender']) ? (is_numeric($existing['gender']) ? (int)$existing['gender'] : null) : null,
            'enabled' => $enabled,
            'status_id' => (int)($existing['status_id'] ?? 0),
            'staff_user_id' => isset($existing['staff_user_id']) && (int)$existing['staff_user_id'] > 0
                ? (int)$existing['staff_user_id']
                : null,
            'surname' => $second,
            'pname' => $first,
            'patronymic' => $patron,
            'passport_serie' => $existing['passport_serie'] ?? null,
            'passport_number' => $existing['passport_number'] ?? null,
            'passport_issued_by' => $existing['passport_issued_by'] ?? null,
            'passport_issued_at' => $existing['passport_issued_at'] ?? null,
            'passport_birthday' => $existing['passport_birthday'] ?? null,
            'address_passport' => $existing['address_passport'] ?? null,
            'address_fact' => $existing['address_fact'] ?? null,
            'subscribe' => (int)($existing['subscribe'] ?? 1),
            'notes' => $notes !== null ? $notes : ($existing['notes'] ?? null),
        ];

        if ($dryRun) {
            return $existing !== null ? 'updated' : 'created';
        }

        ClienticsSyncContext::begin('clientics');
        try {
            if ($existing !== null) {
                $localId = (int)$existing['id'];
                ClientsRepository::update($localId, $data);
                ClienticsIdMapRepository::upsert($accountId, 'client', $extId, $localId);
                return $mappedLocal === $localId ? 'updated' : 'linked';
            }

            $localId = ClientsRepository::create($data);
            ClienticsIdMapRepository::upsert($accountId, 'client', $extId, $localId);
            return 'created';
        } finally {
            ClienticsSyncContext::end();
        }
    }

    private static function nullableStr($v): ?string
    {
        if ($v === null) {
            return null;
        }
        $s = trim((string)$v);
        return $s === '' ? null : $s;
    }

    private static function birthday($raw): ?string
    {
        if ($raw === null || $raw === '' || $raw === '0000-00-00' || $raw === false) {
            return null;
        }
        $s = trim((string)$raw);
        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $s, $m)) {
            return substr($m[0], 0, 10);
        }
        $ts = strtotime($s);
        if ($ts === false || $ts <= 0) {
            return null;
        }
        return date('Y-m-d', $ts);
    }
}
