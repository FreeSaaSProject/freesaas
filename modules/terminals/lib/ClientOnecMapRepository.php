<?php
declare(strict_types=1);

/**
 * Durable 1C ticket id (fullstats ID1C_USER) ↔ CRM client_id.
 * Survives fullstats day replace and binding TTL expiry.
 * List UI is visit-centric: ticket type + duration + salon procedures that day.
 */
final class ClientOnecMapRepository
{
    /** @return array<string,string> */
    public static function listSortMap(): array
    {
        // Aliases resolved in listVisitsWithServices ORDER BY (client-day grouping).
        return [
            'dtstart' => 'dtstart',
            'duration' => 'duration',
            'ticket_type' => 'ticket_type',
            'client_name' => 'client_name',
            'client_id' => 'client_id',
            'spa_summ' => 'spa_summ',
            'onec_id' => 'onec_id',
        ];
    }

    public static function tableReady(): bool
    {
        return Database::tableExists('base_client_onec_map');
    }

    /** @var bool|null */
    private static $hasMapVisitorCode = null;

    public static function hasMapVisitorCodeColumn(): bool
    {
        if (self::$hasMapVisitorCode !== null) {
            return self::$hasMapVisitorCode;
        }
        if (!self::tableReady()) {
            return self::$hasMapVisitorCode = false;
        }
        return self::$hasMapVisitorCode = FullstatsNormalize::columnExists('base_client_onec_map', 'visitor_code');
    }

    /**
     * Upsert identity link. Keeps earliest first_seen; refreshes last_seen + client_id.
     *
     * @param string $source short tag: floor|booking|bindings_seed|manual|visit_phone|visitor_code|…
     */
    public static function remember(
        int $clientId,
        string $onecId,
        string $source = 'floor',
        string $visitorCode = ''
    ): void {
        if ($clientId < 1 || !self::tableReady()) {
            return;
        }
        $onecId = self::normalizeOnecId($onecId);
        if ($onecId === '') {
            return;
        }
        $source = self::normalizeSource($source);
        $visitorCode = self::normalizeVisitorCode($visitorCode);
        $now = time();
        if (self::hasMapVisitorCodeColumn()) {
            Database::pdo()->prepare(
                'INSERT INTO base_client_onec_map (onec_id, client_id, first_seen, last_seen, source, visitor_code)
                 VALUES (?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE
                   client_id = VALUES(client_id),
                   last_seen = VALUES(last_seen),
                   source = VALUES(source),
                   visitor_code = IF(VALUES(visitor_code) <> \'\', VALUES(visitor_code), visitor_code)'
            )->execute([$onecId, $clientId, $now, $now, $source, $visitorCode]);
            return;
        }
        Database::pdo()->prepare(
            'INSERT INTO base_client_onec_map (onec_id, client_id, first_seen, last_seen, source)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
               client_id = VALUES(client_id),
               last_seen = VALUES(last_seen),
               source = VALUES(source)'
        )->execute([$onecId, $clientId, $now, $now, $source]);
    }

    /**
     * Floor/booking: guest id + ticket ID1C via phone and/or visitor code (nameanonim).
     * Both glues are local against fullstats — no extra 1C HTTP when $visitorCode is passed in.
     */
    public static function rememberGuestAndTickets(
        int $clientId,
        string $guestOnecId,
        string $source = 'floor',
        string $visitorCode = ''
    ): void {
        $visitorCode = self::normalizeVisitorCode($visitorCode);
        self::remember($clientId, $guestOnecId, $source, $visitorCode);
        self::rememberTicketIdsByClientPhone($clientId, $source . '_phone');
        if ($visitorCode !== '') {
            self::rememberTicketIdsByVisitorCode($clientId, $visitorCode, $source . '_visitor');
        }
    }

    /**
     * Match fullstats.CLIENT_VISITOR_CODE → ticket ID1C_USER for this CRM client.
     *
     * @return int distinct onec ids written
     */
    public static function rememberTicketIdsByVisitorCode(
        int $clientId,
        string $visitorCode,
        string $source = 'floor_visitor'
    ): int {
        $visitorCode = self::normalizeVisitorCode($visitorCode);
        if ($clientId < 1 || $visitorCode === '' || !self::tableReady()) {
            return 0;
        }
        if (!Database::tableExists('base_fullstats')
            || !class_exists('FullstatsRepository', false)
            || !FullstatsRepository::hasVisitorCodeColumn()
        ) {
            return 0;
        }
        $fromTs = (int)strtotime(date('Y-m-d', strtotime('-1 day') ?: time()) . ' 00:00:00');
        $st = Database::pdo()->prepare(
            'SELECT DISTINCT ID1C_USER AS onec_id
             FROM base_fullstats
             WHERE DTSTART >= ?
               AND ID1C_USER <> \'\'
               AND CLIENT_VISITOR_CODE = ?'
        );
        $st->execute([$fromTs, $visitorCode]);
        $n = 0;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $onec = self::normalizeOnecId((string)($row['onec_id'] ?? ''));
            if ($onec === '') {
                continue;
            }
            self::remember($clientId, $onec, $source, $visitorCode);
            $n++;
        }
        return $n;
    }

    /**
     * Link ticket visits already in fullstats whose CLIENT_PHONE matches the CRM client.
     *
     * @return int number of distinct onec ids written
     */
    public static function rememberTicketIdsByClientPhone(int $clientId, string $source = 'floor_phone'): int
    {
        if ($clientId < 1 || !self::tableReady() || !Database::tableExists('base_fullstats')) {
            return 0;
        }
        if (!class_exists('FullstatsRepository', false) || !FullstatsRepository::hasClientPhoneColumn()) {
            return 0;
        }
        if (!class_exists('ClientsRepository', false) || !Database::tableExists('base_clients')) {
            return 0;
        }
        $client = ClientsRepository::find($clientId);
        if ($client === null) {
            return 0;
        }
        $phone = class_exists('OnecClient', false)
            ? OnecClient::normalizePhoneDigits((string)($client['tel'] ?? ''))
            : (preg_replace('/\D+/', '', (string)($client['tel'] ?? '')) ?? '');
        if ($phone === '') {
            return 0;
        }
        $tail = strlen($phone) >= 10 ? substr($phone, -10) : $phone;
        $fromTs = (int)strtotime(date('Y-m-d', strtotime('-1 day') ?: time()) . ' 00:00:00');
        $st = Database::pdo()->prepare(
            'SELECT DISTINCT ID1C_USER AS onec_id
             FROM base_fullstats
             WHERE DTSTART >= ?
               AND ID1C_USER <> \'\'
               AND CLIENT_PHONE <> \'\'
               AND (CLIENT_PHONE = ? OR CLIENT_PHONE = ? OR RIGHT(CLIENT_PHONE, 10) = ?)'
        );
        $st->execute([$fromTs, $phone, '8' . $tail, $tail]);
        $n = 0;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $onec = self::normalizeOnecId((string)($row['onec_id'] ?? ''));
            if ($onec === '') {
                continue;
            }
            self::remember($clientId, $onec, $source);
            $n++;
        }
        return $n;
    }

    /**
     * After tickets import: phone → CRM, then map.visitor_code → ticket ID1C.
     *
     * @param list<array<string,mixed>> $rows workload rows
     * @return array{phone:int,visitor:int}
     */
    public static function linkFromVisitRows(array $rows, string $source = 'visit_phone'): array
    {
        $phoneN = 0;
        $visitorN = 0;
        if (!self::tableReady()) {
            return ['phone' => 0, 'visitor' => 0];
        }
        if (class_exists('ClientsRepository', false)) {
            $seen = [];
            foreach ($rows as $r) {
                if (!is_array($r)) {
                    continue;
                }
                $onec = self::normalizeOnecId((string)($r['id1c_user'] ?? ''));
                $phone = class_exists('OnecClient', false)
                    ? OnecClient::normalizePhoneDigits((string)($r['client_phone'] ?? ''))
                    : (preg_replace('/\D+/', '', (string)($r['client_phone'] ?? '')) ?? '');
                if ($onec === '' || $phone === '') {
                    continue;
                }
                $key = $onec . '|' . $phone;
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $found = ClientsRepository::findByPhoneDigits($phone);
                if ($found === null) {
                    continue;
                }
                $code = self::normalizeVisitorCode((string)($r['client_visitor_code'] ?? ''));
                self::remember((int)$found['id'], $onec, $source, $code);
                $phoneN++;
            }
        }
        $visitorN = self::linkMappedGuestsByVisitorCode();
        return ['phone' => $phoneN, 'visitor' => $visitorN];
    }

    /**
     * Fill map.visitor_code for guest onec ids via client_by_id (1C). Use sparingly for backfill.
     *
     * @return int rows updated
     */
    public static function backfillVisitorCodesFromOnec(int $limit = 40): int
    {
        if (!self::tableReady()
            || !self::hasMapVisitorCodeColumn()
            || !class_exists('OnecClient', false)
            || !TerminalsConfig::onecLive()
        ) {
            return 0;
        }
        $limit = max(1, min(100, $limit));
        $st = Database::pdo()->prepare(
            'SELECT onec_id FROM base_client_onec_map
             WHERE visitor_code = \'\'
               AND source IN (\'booking\', \'floor\', \'bindings_seed\')
             ORDER BY last_seen DESC
             LIMIT ' . $limit
        );
        $st->execute();
        $n = 0;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $onec = self::normalizeOnecId((string)($row['onec_id'] ?? ''));
            if ($onec === '' || str_starts_with($onec, 'stub-')) {
                continue;
            }
            $raw = OnecClient::raw('GET', 'client_by_id/?client_id=' . rawurlencode($onec));
            $j = json_decode((string)($raw['body'] ?? $raw['raw'] ?? ''), true);
            $detail = is_array($j['data'] ?? null) ? $j['data'] : [];
            $code = OnecClient::extractVisitorCodeFromGuestDetail($detail);
            if ($code === '') {
                continue;
            }
            $upd = Database::pdo()->prepare(
                'UPDATE base_client_onec_map SET visitor_code = ? WHERE onec_id = ? AND visitor_code = \'\''
            );
            $upd->execute([$code, $onec]);
            if ($upd->rowCount() > 0) {
                $n++;
            }
        }
        return $n;
    }

    /**
     * Guests remembered on floor/booking with visitor_code → ticket ID1C after import filled CLIENT_VISITOR_CODE.
     *
     * @return int links written
     */
    public static function linkMappedGuestsByVisitorCode(): int
    {
        if (!self::tableReady()
            || !self::hasMapVisitorCodeColumn()
            || !Database::tableExists('base_fullstats')
            || !class_exists('FullstatsRepository', false)
            || !FullstatsRepository::hasVisitorCodeColumn()
        ) {
            return 0;
        }
        $fromTs = (int)strtotime(date('Y-m-d', strtotime('-1 day') ?: time()) . ' 00:00:00');
        $st = Database::pdo()->prepare(
            'SELECT DISTINCT m.client_id, f.ID1C_USER AS onec_id, m.visitor_code
             FROM base_client_onec_map m
             INNER JOIN base_fullstats f
               ON f.CLIENT_VISITOR_CODE = m.visitor_code
              AND f.DTSTART >= ?
              AND f.ID1C_USER <> \'\'
             WHERE m.visitor_code <> \'\'
               AND m.client_id > 0'
        );
        $st->execute([$fromTs]);
        $n = 0;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $clientId = (int)$row['client_id'];
            $onec = self::normalizeOnecId((string)($row['onec_id'] ?? ''));
            $code = self::normalizeVisitorCode((string)($row['visitor_code'] ?? ''));
            if ($clientId < 1 || $onec === '') {
                continue;
            }
            self::remember($clientId, $onec, 'visitor_code', $code);
            $n++;
        }
        return $n;
    }

    private static function normalizeVisitorCode(string $code): string
    {
        $code = trim($code);
        if ($code === '') {
            return '';
        }
        if (class_exists('OnecClient', false)) {
            $from = OnecClient::extractVisitorCode($code);
            if ($from !== '') {
                return mb_substr($from, 0, 32);
            }
        }
        if (preg_match('/^0\d{5,}$/', $code) === 1) {
            return mb_substr($code, 0, 32);
        }
        return '';
    }

    public static function findClientId(string $onecId): int
    {
        $row = self::find($onecId);
        return $row !== null ? (int)$row['client_id'] : 0;
    }

    /** @return array{onec_id:string,client_id:int,first_seen:int,last_seen:int,source:string,client_name?:string,client_tel?:string}|null */
    public static function find(string $onecId): ?array
    {
        $onecId = self::normalizeOnecId($onecId);
        if ($onecId === '' || !self::tableReady()) {
            return null;
        }
        $joinClients = Database::tableExists('base_clients');
        $sql = 'SELECT m.onec_id, m.client_id, m.first_seen, m.last_seen, m.source';
        if ($joinClients) {
            $sql .= ', c.name AS client_name, c.tel AS client_tel';
        }
        $sql .= ' FROM base_client_onec_map m';
        if ($joinClients) {
            $sql .= ' LEFT JOIN base_clients c ON c.id = m.client_id';
        }
        $sql .= ' WHERE m.onec_id = ? LIMIT 1';
        $st = Database::pdo()->prepare($sql);
        $st->execute([$onecId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        return [
            'onec_id' => (string)$row['onec_id'],
            'client_id' => (int)$row['client_id'],
            'first_seen' => (int)$row['first_seen'],
            'last_seen' => (int)$row['last_seen'],
            'source' => (string)$row['source'],
            'client_name' => (string)($row['client_name'] ?? ''),
            'client_tel' => (string)($row['client_tel'] ?? ''),
        ];
    }

    /**
     * One row per CRM client × calendar day: ticket(s) + all salon procedures that day (via map).
     *
     * @param array{
     *   day?:string,from?:string,to?:string,q?:string,
     *   ticket_type_id?:int,product_id?:int,
     *   order?:string,limit?:int,offset?:int
     * } $opts
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    public static function listVisitsWithServices(array $opts = []): array
    {
        if (!self::tableReady()
            || !Database::tableExists('base_fullstats')
            || !Database::tableExists('base_procedures')
        ) {
            return ['items' => [], 'total' => 0];
        }

        [$fromTs, $toTsExcl] = self::periodBounds($opts);
        $ticketTypeId = max(0, (int)($opts['ticket_type_id'] ?? 0));
        $productId = max(0, (int)($opts['product_id'] ?? 0));
        $q = trim((string)($opts['q'] ?? ''));

        $pdo = Database::pdo();
        $hasTypes = Database::tableExists('base_fullstats_ticket_types');
        $hasClients = Database::tableExists('base_clients');
        $hasProducts = Database::tableExists('base_products');
        $hasAbon = $hasTypes
            && class_exists('FullstatsTicketTypesRepository', false)
            && FullstatsTicketTypesRepository::hasAbonementColumn();

        // Visits: one aggregate per client × day (ticket side).
        $visitParams = [$fromTs, $toTsExcl];
        $visitWhere = [
            'f.DTSTART >= ?',
            'f.DTSTART < ?',
            'f.ID1C_USER <> \'\'',
        ];
        if ($ticketTypeId > 0) {
            $visitWhere[] = 'f.ID_TICKET_TYPE = ?';
            $visitParams[] = $ticketTypeId;
        }
        $visitFrom = ' FROM base_fullstats f
            INNER JOIN base_client_onec_map m ON m.onec_id = f.ID1C_USER';
        if ($hasTypes) {
            $visitFrom .= ' LEFT JOIN base_fullstats_ticket_types tt ON tt.ID = f.ID_TICKET_TYPE';
        }
        $ticketExpr = $hasTypes
            ? 'GROUP_CONCAT(DISTINCT NULLIF(tt.TICKET_TYPE, \'\') ORDER BY tt.TICKET_TYPE SEPARATOR \' · \')'
            : '\'\'';
        $limExpr = $hasTypes ? 'MAX(tt.IS_LIMITED)' : '0';
        $abonExpr = $hasAbon ? 'MAX(tt.IS_ABONEMENT)' : '0';
        $visitsSql = 'SELECT
                m.client_id AS client_id,
                UNIX_TIMESTAMP(FROM_UNIXTIME(f.DTSTART, \'%Y-%m-%d\')) AS day_start,
                MIN(f.DTSTART) AS dtstart,
                MAX(f.DURATION) AS duration_min,
                COUNT(DISTINCT f.ID) AS visit_count,
                SUBSTRING_INDEX(
                    GROUP_CONCAT(f.ID1C_USER ORDER BY f.DURATION DESC, f.DTSTART ASC SEPARATOR \'\n\'),
                    \'\n\', 1
                ) AS onec_id,
                ' . $ticketExpr . ' AS ticket_type,
                ' . $limExpr . ' AS is_limited,
                ' . $abonExpr . ' AS is_abonement
            ' . $visitFrom . '
            WHERE ' . implode(' AND ', $visitWhere) . '
            GROUP BY m.client_id, UNIX_TIMESTAMP(FROM_UNIXTIME(f.DTSTART, \'%Y-%m-%d\'))';

        // Procedures: all services that day for the client (once — no visit cartesian).
        $procParams = [$fromTs, $toTsExcl];
        $procWhere = [
            'p.DTSTART >= ?',
            'p.DTSTART < ?',
            'p.ENABLED > 0',
            'p.RESTORED < 1',
            'EXISTS (
                SELECT 1 FROM base_client_onec_map mx
                INNER JOIN base_fullstats fx ON fx.ID1C_USER = mx.onec_id
                WHERE mx.client_id = p.ID_USER
                  AND fx.DTSTART >= UNIX_TIMESTAMP(FROM_UNIXTIME(p.DTSTART, \'%Y-%m-%d\'))
                  AND fx.DTSTART < UNIX_TIMESTAMP(FROM_UNIXTIME(p.DTSTART, \'%Y-%m-%d\')) + 86400
            )',
        ];
        if ($productId > 0) {
            $procWhere[] = 'EXISTS (
                SELECT 1 FROM base_procedures px
                WHERE px.ID_USER = p.ID_USER
                  AND px.ENABLED > 0 AND px.RESTORED < 1
                  AND px.ID_GOOD = ?
                  AND px.DTSTART >= UNIX_TIMESTAMP(FROM_UNIXTIME(p.DTSTART, \'%Y-%m-%d\'))
                  AND px.DTSTART < UNIX_TIMESTAMP(FROM_UNIXTIME(p.DTSTART, \'%Y-%m-%d\')) + 86400
            )';
            $procParams[] = $productId;
        }
        $procFrom = ' FROM base_procedures p';
        if ($hasProducts) {
            $procFrom .= ' LEFT JOIN base_products pr ON pr.id = p.ID_GOOD';
            $svcExpr = 'GROUP_CONCAT(
                DISTINCT CONCAT(
                    COALESCE(NULLIF(pr.name, \'\'), CONCAT(\'#\', p.ID_GOOD)),
                    \' · \',
                    ROUND(p.SUMM)
                )
                ORDER BY p.DTSTART SEPARATOR \'; \'
            )';
        } else {
            $svcExpr = 'GROUP_CONCAT(
                DISTINCT CONCAT(\'#\', p.ID_GOOD, \' · \', ROUND(p.SUMM))
                ORDER BY p.DTSTART SEPARATOR \'; \'
            )';
        }
        $procsSql = 'SELECT
                p.ID_USER AS client_id,
                UNIX_TIMESTAMP(FROM_UNIXTIME(p.DTSTART, \'%Y-%m-%d\')) AS day_start,
                COUNT(*) AS spa_count,
                SUM(p.SUMM) AS spa_summ,
                ' . $svcExpr . ' AS services
            ' . $procFrom . '
            WHERE ' . implode(' AND ', $procWhere) . '
            GROUP BY p.ID_USER, UNIX_TIMESTAMP(FROM_UNIXTIME(p.DTSTART, \'%Y-%m-%d\'))';

        $joinSql = ' FROM (' . $visitsSql . ') v
            INNER JOIN (' . $procsSql . ') s
              ON s.client_id = v.client_id AND s.day_start = v.day_start';
        if ($hasClients) {
            $joinSql .= ' LEFT JOIN base_clients c ON c.id = v.client_id';
        }

        $outerWhere = ['1=1'];
        $outerParams = array_merge($visitParams, $procParams);
        if ($q !== '') {
            $like = '%' . $q . '%';
            $parts = ['v.onec_id LIKE ?', 'CAST(v.client_id AS CHAR) = ?', 'v.ticket_type LIKE ?'];
            $outerParams[] = $like;
            $outerParams[] = $q;
            $outerParams[] = $like;
            if ($hasClients) {
                $parts[] = 'c.name LIKE ?';
                $parts[] = 'c.tel LIKE ?';
                $outerParams[] = $like;
                $outerParams[] = $like;
            }
            $outerWhere[] = '(' . implode(' OR ', $parts) . ')';
        }
        $outerWhereSql = implode(' AND ', $outerWhere);

        $stc = $pdo->prepare('SELECT COUNT(*)' . $joinSql . ' WHERE ' . $outerWhereSql);
        $stc->execute($outerParams);
        $total = (int)$stc->fetchColumn();

        $orderRaw = trim((string)($opts['order'] ?? ''));
        if ($orderRaw === '') {
            $orderRaw = 'dtstart DESC';
        }
        $orderMap = [
            'dtstart' => 'v.dtstart',
            'duration' => 'v.duration_min',
            'ticket_type' => 'v.ticket_type',
            'client_name' => $hasClients ? 'c.name' : 'v.client_id',
            'client_id' => 'v.client_id',
            'spa_summ' => 's.spa_summ',
            'onec_id' => 'v.onec_id',
        ];
        $order = $orderRaw;
        foreach ($orderMap as $alias => $col) {
            if ($order === $alias || str_starts_with($order, $alias . ' ')) {
                $order = preg_replace('/^' . preg_quote($alias, '/') . '\b/', $col, $order) ?? $order;
                break;
            }
        }

        $select = 'SELECT
            v.client_id,
            v.day_start,
            v.dtstart,
            v.duration_min,
            v.visit_count,
            v.onec_id,
            v.ticket_type,
            v.is_limited,
            v.is_abonement,
            s.spa_count,
            s.spa_summ,
            s.services';
        $select .= $hasClients
            ? ', c.name AS client_name, c.tel AS client_tel'
            : ', \'\' AS client_name, \'\' AS client_tel';

        $limit = max(0, (int)($opts['limit'] ?? 50));
        $offset = max(0, (int)($opts['offset'] ?? 0));
        $sql = $select . $joinSql . ' WHERE ' . $outerWhereSql
            . ' ORDER BY ' . $order;
        if ($limit > 0) {
            $sql .= ' LIMIT ' . $limit . ' OFFSET ' . $offset;
        }
        $st = $pdo->prepare($sql);
        $st->execute($outerParams);
        $items = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $items[] = self::normalizeVisitRow($row);
        }
        return ['items' => $items, 'total' => $total];
    }

    /**
     * Ticket types that appear in visits-with-services for the period (ignore other filters).
     *
     * @param array{day?:string,from?:string,to?:string} $opts
     * @return list<array{id:int,label:string}>
     */
    public static function ticketTypeFilterOptions(array $opts, int $selectedId = 0): array
    {
        if (!self::tableReady()
            || !Database::tableExists('base_fullstats')
            || !Database::tableExists('base_procedures')
            || !Database::tableExists('base_fullstats_ticket_types')
        ) {
            return self::ensureSelectedOption([], $selectedId, static function (int $id): string {
                return '#' . $id;
            });
        }
        [$fromTs, $toTsExcl] = self::periodBounds($opts);
        $sql = 'SELECT DISTINCT tt.ID AS id, tt.TICKET_TYPE AS label
                FROM base_fullstats f
                INNER JOIN base_client_onec_map m ON m.onec_id = f.ID1C_USER
                INNER JOIN base_procedures p ON p.ID_USER = m.client_id
                INNER JOIN base_fullstats_ticket_types tt ON tt.ID = f.ID_TICKET_TYPE
                WHERE f.DTSTART >= ? AND f.DTSTART < ?
                  AND f.ID_TICKET_TYPE > 0
                  AND p.ENABLED > 0 AND p.RESTORED < 1
                  AND p.DTSTART >= UNIX_TIMESTAMP(FROM_UNIXTIME(f.DTSTART, \'%Y-%m-%d\'))
                  AND p.DTSTART < UNIX_TIMESTAMP(FROM_UNIXTIME(f.DTSTART, \'%Y-%m-%d\')) + 86400
                ORDER BY tt.TICKET_TYPE ASC
                LIMIT 500';
        $st = Database::pdo()->prepare($sql);
        $st->execute([$fromTs, $toTsExcl]);
        $out = [];
        $seen = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $id = (int)$row['id'];
            $seen[$id] = true;
            $out[] = ['id' => $id, 'label' => (string)$row['label']];
        }
        if ($selectedId > 0 && empty($seen[$selectedId])) {
            $st2 = Database::pdo()->prepare(
                'SELECT ID AS id, TICKET_TYPE AS label FROM base_fullstats_ticket_types WHERE ID = ? LIMIT 1'
            );
            $st2->execute([$selectedId]);
            $extra = $st2->fetch(PDO::FETCH_ASSOC);
            if ($extra) {
                array_unshift($out, ['id' => (int)$extra['id'], 'label' => (string)$extra['label']]);
            }
        }
        return $out;
    }

    /**
     * Products that appear as salon procedures on mapped visits for the period.
     *
     * @param array{day?:string,from?:string,to?:string} $opts
     * @return list<array{id:int,label:string}>
     */
    public static function productFilterOptions(array $opts, int $selectedId = 0): array
    {
        if (!self::tableReady()
            || !Database::tableExists('base_fullstats')
            || !Database::tableExists('base_procedures')
        ) {
            return [];
        }
        [$fromTs, $toTsExcl] = self::periodBounds($opts);
        $hasProducts = Database::tableExists('base_products');
        $labelExpr = $hasProducts
            ? 'COALESCE(NULLIF(pr.name, \'\'), CONCAT(\'#\', p.ID_GOOD))'
            : 'CONCAT(\'#\', p.ID_GOOD)';
        $sql = 'SELECT DISTINCT p.ID_GOOD AS id, ' . $labelExpr . ' AS label
                FROM base_fullstats f
                INNER JOIN base_client_onec_map m ON m.onec_id = f.ID1C_USER
                INNER JOIN base_procedures p ON p.ID_USER = m.client_id';
        if ($hasProducts) {
            $sql .= ' LEFT JOIN base_products pr ON pr.id = p.ID_GOOD';
        }
        $sql .= ' WHERE f.DTSTART >= ? AND f.DTSTART < ?
                  AND p.ID_GOOD > 0
                  AND p.ENABLED > 0 AND p.RESTORED < 1
                  AND p.DTSTART >= UNIX_TIMESTAMP(FROM_UNIXTIME(f.DTSTART, \'%Y-%m-%d\'))
                  AND p.DTSTART < UNIX_TIMESTAMP(FROM_UNIXTIME(f.DTSTART, \'%Y-%m-%d\')) + 86400
                ORDER BY label ASC
                LIMIT 500';
        $st = Database::pdo()->prepare($sql);
        $st->execute([$fromTs, $toTsExcl]);
        $out = [];
        $seen = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $id = (int)$row['id'];
            $seen[$id] = true;
            $out[] = ['id' => $id, 'label' => (string)$row['label']];
        }
        if ($selectedId > 0 && empty($seen[$selectedId]) && $hasProducts) {
            $st2 = Database::pdo()->prepare('SELECT id, name FROM base_products WHERE id = ? LIMIT 1');
            $st2->execute([$selectedId]);
            $extra = $st2->fetch(PDO::FETCH_ASSOC);
            if ($extra) {
                array_unshift($out, [
                    'id' => (int)$extra['id'],
                    'label' => (string)($extra['name'] !== '' ? $extra['name'] : ('#' . $extra['id'])),
                ]);
            }
        }
        return $out;
    }

    /**
     * Drop map rows older than $days with no salon procedures ever.
     * Clients with any procedure stay — needed for historical ticket↔service joins.
     */
    public static function purgeWithoutServices(int $days = 3): int
    {
        if (!self::tableReady() || $days < 1) {
            return 0;
        }
        $cutoff = time() - ($days * 86400);
        if (!Database::tableExists('base_procedures')) {
            $st = Database::pdo()->prepare(
                'DELETE FROM base_client_onec_map WHERE last_seen > 0 AND last_seen < ?'
            );
            $st->execute([$cutoff]);
            return (int)$st->rowCount();
        }
        $st = Database::pdo()->prepare(
            'DELETE m FROM base_client_onec_map m
             WHERE m.last_seen > 0 AND m.last_seen < ?
               AND NOT EXISTS (
                 SELECT 1 FROM base_procedures p
                 WHERE p.ID_USER = m.client_id
                   AND p.ENABLED > 0
                   AND p.RESTORED < 1
                 LIMIT 1
               )'
        );
        $st->execute([$cutoff]);
        return (int)$st->rowCount();
    }

    /**
     * Create or replace a map row (manual CRUD).
     *
     * @param array{onec_id?:string,client_id?:int|string,source?:string} $data
     */
    public static function save(array $data, ?string $previousOnecId = null): string
    {
        if (!self::tableReady()) {
            throw new RuntimeException('base_client_onec_map missing');
        }
        $onecId = self::normalizeOnecId((string)($data['onec_id'] ?? ''));
        if ($onecId === '') {
            throw new InvalidArgumentException(t('terminals.err.onec_id_required'));
        }
        $clientId = (int)($data['client_id'] ?? 0);
        if ($clientId < 1) {
            throw new InvalidArgumentException(t('terminals.onec_map.err.client_required'));
        }
        $source = self::normalizeSource((string)($data['source'] ?? 'manual'));
        if ($source === '' || $source === 'unknown') {
            $source = 'manual';
        }
        $now = time();
        $pdo = Database::pdo();
        $prev = $previousOnecId !== null ? self::normalizeOnecId($previousOnecId) : '';

        if ($prev !== '' && $prev !== $onecId) {
            $pdo->prepare('DELETE FROM base_client_onec_map WHERE onec_id = ?')->execute([$prev]);
        }

        $existing = self::find($onecId);
        $first = $existing !== null ? (int)$existing['first_seen'] : $now;
        if ($first < 1) {
            $first = $now;
        }
        $pdo->prepare(
            'INSERT INTO base_client_onec_map (onec_id, client_id, first_seen, last_seen, source)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
               client_id = VALUES(client_id),
               last_seen = VALUES(last_seen),
               source = VALUES(source)'
        )->execute([$onecId, $clientId, $first, $now, $source]);
        return $onecId;
    }

    public static function delete(string $onecId): bool
    {
        $onecId = self::normalizeOnecId($onecId);
        if ($onecId === '' || !self::tableReady()) {
            return false;
        }
        $st = Database::pdo()->prepare('DELETE FROM base_client_onec_map WHERE onec_id = ?');
        $st->execute([$onecId]);
        return $st->rowCount() > 0;
    }

    /**
     * @param list<string|int> $onecIds
     */
    public static function deleteByOnecIds(array $onecIds): int
    {
        if (!self::tableReady() || $onecIds === []) {
            return 0;
        }
        $done = 0;
        foreach ($onecIds as $id) {
            if (self::delete((string)$id)) {
                $done++;
            }
        }
        return $done;
    }

    /** @param array{onec_id?:string,client_id?:int|string,source?:string} $post */
    public static function dataFromPost(array $post): array
    {
        return [
            'onec_id' => trim((string)($post['onec_id'] ?? '')),
            'client_id' => (int)($post['client_id'] ?? 0),
            'source' => trim((string)($post['source'] ?? 'manual')),
        ];
    }

    public static function normalizeOnecId(string $onecId): string
    {
        $onecId = trim($onecId);
        if ($onecId === '' || strlen($onecId) > 60) {
            return '';
        }
        return $onecId;
    }

    /**
     * @param array{day?:string,from?:string,to?:string} $opts
     * @return array{0:int,1:int} [fromInclusive, toExclusive]
     */
    private static function periodBounds(array $opts): array
    {
        $day = trim((string)($opts['day'] ?? ''));
        $from = trim((string)($opts['from'] ?? ''));
        $to = trim((string)($opts['to'] ?? ''));
        if ($day === '' && $from === '' && $to === '') {
            $day = date('Y-m-d');
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
            $fromTs = (int)strtotime($day . ' 00:00:00');
            return [$fromTs, $fromTs + 86400];
        }
        $fromTs = preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)
            ? (int)strtotime($from . ' 00:00:00')
            : (int)strtotime(date('Y-m-d') . ' 00:00:00');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            $toTsExcl = (int)strtotime($to . ' 00:00:00') + 86400;
        } else {
            $toTsExcl = $fromTs + 86400;
        }
        if ($toTsExcl <= $fromTs) {
            $toTsExcl = $fromTs + 86400;
        }
        // Cap range to 93 days to keep the list responsive.
        if ($toTsExcl - $fromTs > 93 * 86400) {
            $toTsExcl = $fromTs + 93 * 86400;
        }
        return [$fromTs, $toTsExcl];
    }

    private static function normalizeSource(string $source): string
    {
        $source = preg_replace('/[^a-z0-9_.\-]+/i', '', $source) ?? '';
        if ($source === '') {
            return 'unknown';
        }
        if (strlen($source) > 32) {
            return substr($source, 0, 32);
        }
        return $source;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function normalizeVisitRow(array $row): array
    {
        return [
            'day_start' => (int)($row['day_start'] ?? 0),
            'dtstart' => (int)($row['dtstart'] ?? 0),
            'duration_min' => (int)($row['duration_min'] ?? 0),
            'visit_count' => (int)($row['visit_count'] ?? 1),
            'onec_id' => (string)($row['onec_id'] ?? ''),
            'client_id' => (int)($row['client_id'] ?? 0),
            'client_name' => (string)($row['client_name'] ?? ''),
            'client_tel' => (string)($row['client_tel'] ?? ''),
            'ticket_type' => (string)($row['ticket_type'] ?? ''),
            'is_limited' => (int)($row['is_limited'] ?? 0),
            'is_abonement' => (int)($row['is_abonement'] ?? 0),
            'services' => (string)($row['services'] ?? ''),
            'spa_count' => (int)($row['spa_count'] ?? 0),
            'spa_summ' => (float)($row['spa_summ'] ?? 0),
        ];
    }

    /**
     * @param list<array{id:int,label:string}> $options
     * @param callable(int):string $labelFn
     * @return list<array{id:int,label:string}>
     */
    private static function ensureSelectedOption(array $options, int $selectedId, callable $labelFn): array
    {
        if ($selectedId < 1) {
            return $options;
        }
        foreach ($options as $o) {
            if ((int)$o['id'] === $selectedId) {
                return $options;
            }
        }
        array_unshift($options, ['id' => $selectedId, 'label' => $labelFn($selectedId)]);
        return $options;
    }
}
