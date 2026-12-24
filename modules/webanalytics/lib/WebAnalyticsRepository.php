<?php
declare(strict_types=1);

final class WebAnalyticsRepository
{
    public static function ready(): bool
    {
        return Database::tableExists('base_webanalytics_hosts')
            && Database::tableExists('base_site_hosts');
    }

    public static function newSiteKey(): string
    {
        return bin2hex(random_bytes(8));
    }

    /** @return array<string,mixed>|null */
    public static function hostBinding(int $hostId): ?array
    {
        if ($hostId < 1 || !self::ready()) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT host_id, site_key, timezone, tracking_enabled, uniques_enabled
             FROM base_webanalytics_hosts WHERE host_id = ? LIMIT 1'
        );
        $st->execute([$hostId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** @return array<string,mixed>|null binding + site host row */
    public static function findBySiteKey(string $key): ?array
    {
        $key = strtolower(trim($key));
        if ($key === '' || !preg_match('/^[a-f0-9]{16}$/', $key) || !self::ready()) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT w.host_id, w.site_key, w.timezone, w.tracking_enabled, w.uniques_enabled,
                    h.host, h.enabled, h.kind, h.origins, h.name
             FROM base_webanalytics_hosts w
             INNER JOIN base_site_hosts h ON h.id = w.host_id
             WHERE w.site_key = ? LIMIT 1'
        );
        $st->execute([$key]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $row['origins'] = SiteHostsRepository::parseOrigins($row['origins'] ?? '');
        $row['kind'] = SiteHostsRepository::normalizeKind((string)($row['kind'] ?? 'storefront'));
        return $row;
    }

    public static function ensureBinding(int $hostId): array
    {
        $row = self::hostBinding($hostId);
        if ($row !== null) {
            return $row;
        }
        $key = self::newSiteKey();
        Database::pdo()->prepare(
            'INSERT INTO base_webanalytics_hosts (host_id, site_key, timezone, tracking_enabled, uniques_enabled)
             VALUES (?, ?, ?, 0, 0)'
        )->execute([$hostId, $key, '']);
        return self::hostBinding($hostId) ?? [
            'host_id' => $hostId,
            'site_key' => $key,
            'timezone' => '',
            'tracking_enabled' => 0,
            'uniques_enabled' => 0,
        ];
    }

    /** @param array<string,mixed> $data */
    public static function saveBinding(int $hostId, array $data): void
    {
        self::ensureBinding($hostId);
        $tz = trim((string)($data['timezone'] ?? ''));
        if ($tz !== '' && !in_array($tz, timezone_identifiers_list(), true)) {
            $tz = '';
        }
        $tracking = !empty($data['tracking_enabled']) ? 1 : 0;
        $uniques = !empty($data['uniques_enabled']) ? 1 : 0;
        if ($uniques === 1 && empty($data['uniques_confirm'])) {
            $cur = self::hostBinding($hostId);
            if ($cur === null || (int)$cur['uniques_enabled'] !== 1) {
                throw new InvalidArgumentException(t('webanalytics.uniques.err.confirm'));
            }
        }
        $before = self::hostBinding($hostId);
        Database::pdo()->prepare(
            'UPDATE base_webanalytics_hosts
             SET timezone = ?, tracking_enabled = ?, uniques_enabled = ?
             WHERE host_id = ?'
        )->execute([$tz, $tracking, $uniques, $hostId]);
        if ($uniques === 0 && !empty($data['purge_uniques'])) {
            self::purgeUniques($hostId);
        }
        $prevUniques = $before !== null ? (int)$before['uniques_enabled'] : 0;
        if ($prevUniques !== $uniques) {
            EventBus::emit('security.event', [
                'type' => $uniques === 1 ? 'webanalytics.uniques_on' : 'webanalytics.uniques_off',
                'severity' => 'info',
                'data' => ['host_id' => $hostId],
            ]);
        }
    }

    public static function purgeUniques(int $hostId): void
    {
        $pdo = Database::pdo();
        $pdo->prepare('DELETE FROM base_webanalytics_uniques WHERE host_id = ?')->execute([$hostId]);
        $pdo->prepare('DELETE FROM base_webanalytics_salts WHERE host_id = ?')->execute([$hostId]);
        $pdo->prepare('UPDATE base_webanalytics_daily SET uniques = 0 WHERE host_id = ?')->execute([$hostId]);
    }

    public static function rotateKey(int $hostId): string
    {
        self::ensureBinding($hostId);
        $key = self::newSiteKey();
        Database::pdo()->prepare('UPDATE base_webanalytics_hosts SET site_key = ? WHERE host_id = ?')
            ->execute([$key, $hostId]);
        return $key;
    }

    /** @return list<array<string,mixed>> */
    public static function listTrackedHosts(): array
    {
        if (!self::ready()) {
            return [];
        }
        $sql = 'SELECT h.id, h.host, h.name, h.kind, h.enabled,
                       w.site_key, w.timezone, w.tracking_enabled, w.uniques_enabled
                FROM base_site_hosts h
                LEFT JOIN base_webanalytics_hosts w ON w.host_id = h.id
                ORDER BY h.is_default DESC, h.num ASC, h.host ASC';
        $rows = Database::pdo()->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return $rows;
    }

    public static function canSeeHost(int $hostId): bool
    {
        if ($hostId < 1) {
            return false;
        }
        if (Auth::capability('SUPERADMIN_ACCESS') || Auth::can('webanalytics.admin')) {
            return true;
        }
        if (!Auth::can('webanalytics.view')) {
            return false;
        }
        $uid = Auth::userId();
        $st = Database::pdo()->prepare(
            'SELECT COUNT(*) FROM base_webanalytics_host_acl WHERE user_id = ?'
        );
        $st->execute([$uid]);
        if ((int)$st->fetchColumn() === 0) {
            return true;
        }
        $st = Database::pdo()->prepare(
            'SELECT 1 FROM base_webanalytics_host_acl WHERE user_id = ? AND host_id = ? LIMIT 1'
        );
        $st->execute([$uid, $hostId]);
        return (bool)$st->fetchColumn();
    }

    /** Hosts that appear in tracking bindings and the user may see. */
    public static function visibleHostOptions(?int $selectedId = null): array
    {
        $out = [];
        foreach (self::listTrackedHosts() as $row) {
            $id = (int)$row['id'];
            if (!self::canSeeHost($id) && $id !== (int)$selectedId) {
                continue;
            }
            if ((int)($row['tracking_enabled'] ?? 0) !== 1 && $id !== (int)$selectedId) {
                continue;
            }
            $label = (string)$row['host'];
            $n = trim((string)($row['name'] ?? ''));
            if ($n !== '') {
                $label .= ' — ' . $n;
            }
            $out[$id] = $label;
        }
        return $out;
    }

    /** @return list<int> */
    public static function aclForUser(int $userId): array
    {
        $st = Database::pdo()->prepare(
            'SELECT host_id FROM base_webanalytics_host_acl WHERE user_id = ?'
        );
        $st->execute([$userId]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }

    /** @param list<int> $hostIds */
    public static function saveAcl(int $userId, array $hostIds): void
    {
        $pdo = Database::pdo();
        $pdo->prepare('DELETE FROM base_webanalytics_host_acl WHERE user_id = ?')->execute([$userId]);
        $ins = $pdo->prepare(
            'INSERT INTO base_webanalytics_host_acl (user_id, host_id) VALUES (?, ?)'
        );
        foreach ($hostIds as $hid) {
            $hid = (int)$hid;
            if ($hid > 0) {
                $ins->execute([$userId, $hid]);
            }
        }
    }

    /** @return list<array<string,mixed>> */
    public static function goals(int $hostId): array
    {
        $st = Database::pdo()->prepare(
            'SELECT id, host_id, name, enabled FROM base_webanalytics_goals WHERE host_id = ? ORDER BY name ASC'
        );
        $st->execute([$hostId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public static function goalEnabled(int $hostId, string $name): bool
    {
        $st = Database::pdo()->prepare(
            'SELECT 1 FROM base_webanalytics_goals WHERE host_id = ? AND name = ? AND enabled = 1 LIMIT 1'
        );
        $st->execute([$hostId, $name]);
        return (bool)$st->fetchColumn();
    }

    public static function saveGoal(int $hostId, string $name, bool $enabled = true): void
    {
        $name = self::normalizeGoal($name);
        if ($name === '') {
            throw new InvalidArgumentException(t('webanalytics.goals.err.name'));
        }
        Database::pdo()->prepare(
            'INSERT INTO base_webanalytics_goals (host_id, name, enabled) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE enabled = VALUES(enabled)'
        )->execute([$hostId, $name, $enabled ? 1 : 0]);
    }

    public static function deleteGoal(int $id): void
    {
        Database::pdo()->prepare('DELETE FROM base_webanalytics_goals WHERE id = ?')->execute([$id]);
    }

    public static function normalizeGoal(string $name): string
    {
        $name = strtolower(trim($name));
        $name = preg_replace('/[^a-z0-9_\\-]/', '', $name) ?? '';
        return mb_substr($name, 0, 64);
    }

    public static function dayForHost(array $binding): string
    {
        $tz = trim((string)($binding['timezone'] ?? ''));
        if ($tz === '') {
            $tz = (string)Config::get('app', 'timezone', 'UTC');
        }
        try {
            $dt = new DateTimeImmutable('now', new DateTimeZone($tz !== '' ? $tz : 'UTC'));
        } catch (Throwable $e) {
            $dt = new DateTimeImmutable('now');
        }
        return $dt->format('Y-m-d');
    }

    public static function bump(string $table, array $pk, array $inc): void
    {
        $cols = array_keys($pk);
        $vals = array_values($pk);
        $updates = [];
        foreach ($inc as $col => $n) {
            $updates[] = $col . ' = ' . $col . ' + ' . (int)$n;
            $cols[] = $col;
            $vals[] = (int)$n;
        }
        $place = implode(',', array_fill(0, count($cols), '?'));
        $sql = 'INSERT INTO ' . $table . ' (' . implode(',', $cols) . ') VALUES (' . $place . ')
                ON DUPLICATE KEY UPDATE ' . implode(', ', $updates);
        Database::pdo()->prepare($sql)->execute($vals);
    }

    public static function distinctCount(string $table, int $hostId, string $day, string $col): int
    {
        $allowed = ['path', 'referrer_host', 'source', 'country', 'goal'];
        if (!in_array($col, $allowed, true)) {
            $col = 'path';
        }
        $st = Database::pdo()->prepare(
            "SELECT COUNT(DISTINCT {$col}) FROM {$table} WHERE host_id = ? AND day = ?"
        );
        $st->execute([$hostId, $day]);
        return (int)$st->fetchColumn();
    }

    /** @return array<string,true> */
    public static function distinctSet(string $table, int $hostId, string $day, string $col): array
    {
        $allowed = ['path', 'referrer_host'];
        if (!in_array($col, $allowed, true)) {
            return [];
        }
        $st = Database::pdo()->prepare(
            "SELECT DISTINCT {$col} FROM {$table} WHERE host_id = ? AND day = ?"
        );
        $st->execute([$hostId, $day]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $v) {
            $out[(string)$v] = true;
        }
        return $out;
    }

    /** @return array<string,true> */
    public static function utmTupleSet(int $hostId, string $day): array
    {
        $st = Database::pdo()->prepare(
            'SELECT source, medium, campaign, content, term
             FROM base_webanalytics_utm WHERE host_id = ? AND day = ?'
        );
        $st->execute([$hostId, $day]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $out[implode("\t", [
                (string)$row['source'],
                (string)$row['medium'],
                (string)$row['campaign'],
                (string)$row['content'],
                (string)$row['term'],
            ])] = true;
        }
        return $out;
    }

    public static function rowExists(string $table, array $pk): bool
    {
        $where = [];
        $vals = [];
        foreach ($pk as $c => $v) {
            $where[] = $c . ' = ?';
            $vals[] = $v;
        }
        $st = Database::pdo()->prepare(
            'SELECT 1 FROM ' . $table . ' WHERE ' . implode(' AND ', $where) . ' LIMIT 1'
        );
        $st->execute($vals);
        return (bool)$st->fetchColumn();
    }

    public static function saltFor(int $hostId, string $day): string
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare(
            'SELECT salt FROM base_webanalytics_salts WHERE host_id = ? AND day = ? LIMIT 1'
        );
        $st->execute([$hostId, $day]);
        $salt = $st->fetchColumn();
        if (is_string($salt) && $salt !== '') {
            return $salt;
        }
        $salt = bin2hex(random_bytes(32));
        try {
            $pdo->prepare(
                'INSERT INTO base_webanalytics_salts (host_id, day, salt) VALUES (?, ?, ?)'
            )->execute([$hostId, $day, $salt]);
        } catch (Throwable $e) {
            $st->execute([$hostId, $day]);
            $again = $st->fetchColumn();
            if (is_string($again) && $again !== '') {
                return $again;
            }
        }
        return $salt;
    }

    public static function addUnique(int $hostId, string $day, string $visitorHash): int
    {
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $st = $pdo->prepare(
                'SELECT hll FROM base_webanalytics_uniques WHERE host_id = ? AND day = ? FOR UPDATE'
            );
            $st->execute([$hostId, $day]);
            $blob = $st->fetchColumn();
            if (!is_string($blob) || $blob === '') {
                $blob = WebAnalyticsHll::empty();
                $pdo->prepare(
                    'INSERT INTO base_webanalytics_uniques (host_id, day, hll) VALUES (?, ?, ?)'
                )->execute([$hostId, $day, $blob]);
                $st->execute([$hostId, $day]);
                $blob = (string)$st->fetchColumn();
            }
            $blob = WebAnalyticsHll::add($blob, $visitorHash);
            $est = WebAnalyticsHll::estimate($blob);
            $pdo->prepare(
                'UPDATE base_webanalytics_uniques SET hll = ? WHERE host_id = ? AND day = ?'
            )->execute([$blob, $hostId, $day]);
            $pdo->prepare(
                'INSERT INTO base_webanalytics_daily (host_id, day, pageviews, events, uniques)
                 VALUES (?, ?, 0, 0, ?)
                 ON DUPLICATE KEY UPDATE uniques = VALUES(uniques)'
            )->execute([$hostId, $day, $est]);
            $pdo->commit();
            return $est;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function purgeOlderThan(int $days): int
    {
        $cut = (new DateTimeImmutable('now'))->modify('-' . $days . ' days')->format('Y-m-d');
        $n = 0;
        foreach (
            [
                'base_webanalytics_daily',
                'base_webanalytics_pages',
                'base_webanalytics_countries',
                'base_webanalytics_sources',
                'base_webanalytics_utm',
                'base_webanalytics_tech',
                'base_webanalytics_events',
                'base_webanalytics_uniques',
            ] as $table
        ) {
            $n += (int)Database::pdo()->exec(
                "DELETE FROM {$table} WHERE day < " . Database::pdo()->quote($cut)
            );
        }
        $yest = (new DateTimeImmutable('now'))->modify('-1 day')->format('Y-m-d');
        $n += (int)Database::pdo()->exec(
            'DELETE FROM base_webanalytics_salts WHERE day < ' . Database::pdo()->quote($yest)
        );
        return $n;
    }

    public static function trackingEnabledCount(): int
    {
        if (!self::ready()) {
            return 0;
        }
        return (int)Database::pdo()->query(
            'SELECT COUNT(*) FROM base_webanalytics_hosts WHERE tracking_enabled = 1'
        )->fetchColumn();
    }

    public static function uniquesEnabledCount(): int
    {
        if (!self::ready()) {
            return 0;
        }
        return (int)Database::pdo()->query(
            'SELECT COUNT(*) FROM base_webanalytics_hosts WHERE uniques_enabled = 1'
        )->fetchColumn();
    }
}
