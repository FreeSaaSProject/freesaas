<?php
declare(strict_types=1);

final class FullstatsRepository
{
    /** @var array<string,list<array<string,mixed>>> */
    private static $forDayCache = [];

    /** @var bool|null */
    private static $hasOasis = null;

    /** @var bool|null */
    private static $hasClientPhone = null;

    /** @var bool|null */
    private static $hasVisitorCode = null;

    /** @return array<string,string> */
    public static function listSortMap(): array
    {
        if (FullstatsNormalize::canUseNormalizedQueries()) {
            return [
                'id' => 'f.ID',
                'dtstart' => 'f.DTSTART',
                'dtend' => 'f.DTEND',
                'ticket_type' => 'tt.TICKET_TYPE',
                'id_type' => 'tt.ID_TYPE',
            ];
        }
        return [
            'id' => 'ID',
            'dtstart' => 'DTSTART',
            'dtend' => 'DTEND',
            'ticket_type' => 'TICKET_TYPE',
            'id_type' => 'ID_TYPE',
        ];
    }

    public static function hasOasisColumn(): bool
    {
        if (self::$hasOasis !== null) {
            return self::$hasOasis;
        }
        if (!Database::tableExists('base_fullstats')) {
            return self::$hasOasis = false;
        }
        return self::$hasOasis = FullstatsNormalize::columnExists('base_fullstats', 'IS_OASIS');
    }

    public static function hasClientPhoneColumn(): bool
    {
        if (self::$hasClientPhone !== null) {
            return self::$hasClientPhone;
        }
        if (!Database::tableExists('base_fullstats')) {
            return self::$hasClientPhone = false;
        }
        return self::$hasClientPhone = FullstatsNormalize::columnExists('base_fullstats', 'CLIENT_PHONE');
    }

    public static function hasVisitorCodeColumn(): bool
    {
        if (self::$hasVisitorCode !== null) {
            return self::$hasVisitorCode;
        }
        if (!Database::tableExists('base_fullstats')) {
            return self::$hasVisitorCode = false;
        }
        return self::$hasVisitorCode = FullstatsNormalize::columnExists('base_fullstats', 'CLIENT_VISITOR_CODE');
    }

    /**
     * @param array{day?:string,from?:string,to?:string,mark?:string,q?:string,order?:string,limit?:int,offset?:int} $opts
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    public static function list(array $opts = []): array
    {
        if (!Database::tableExists('base_fullstats')) {
            return ['items' => [], 'total' => 0];
        }
        if (FullstatsNormalize::canUseNormalizedQueries()) {
            return self::listNormalized($opts);
        }
        return self::listLegacy($opts);
    }

    /**
     * @param array{day?:string,from?:string,to?:string,mark?:string,q?:string,order?:string,limit?:int,offset?:int} $opts
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    private static function listNormalized(array $opts): array
    {
        $pdo = Database::pdo();
        $where = ['1=1'];
        $params = [];
        [$from, $to] = self::rangeFromOpts($opts);
        if ($from > 0) {
            $where[] = 'f.DTSTART >= ?';
            $params[] = $from;
        }
        if ($to > 0) {
            $where[] = 'f.DTSTART <= ?';
            $params[] = $to;
        }
        $mark = trim((string)($opts['mark'] ?? ''));
        if ($mark === 'unclassified') {
            $where[] = '(tt.ID_TYPE = 0 OR tt.IS_LIMITED = 0 OR tt.IS_PAYER = 0)';
        } elseif ($mark === 'classified') {
            $where[] = '(tt.ID_TYPE > 0 AND tt.IS_LIMITED > 0 AND tt.IS_PAYER > 0)';
        }
        $q = trim((string)($opts['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(tt.TICKET_TYPE LIKE ? OR tt.TITLE_SAMPLE LIKE ? OR CAST(f.ONEC_PACKAGE_ID AS CHAR) LIKE ?)';
            $like = '%' . $q . '%';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }
        $sqlWhere = implode(' AND ', $where);
        $fromSql = 'base_fullstats f
                LEFT JOIN base_fullstats_ticket_types tt ON tt.ID = f.ID_TICKET_TYPE';
        $stc = $pdo->prepare("SELECT COUNT(*) FROM $fromSql WHERE $sqlWhere");
        $stc->execute($params);
        $total = (int)$stc->fetchColumn();

        $order = trim((string)($opts['order'] ?? ''));
        if ($order === '') {
            $order = 'f.DTSTART DESC';
        }
        $limit = max(0, (int)($opts['limit'] ?? 50));
        $offset = max(0, (int)($opts['offset'] ?? 0));
        $hasOasis = self::hasOasisColumn();
        $oasisSel = $hasOasis ? ', f.IS_OASIS AS is_oasis' : ', 0 AS is_oasis';
        $abonSel = FullstatsTicketTypesRepository::hasAbonementColumn()
            ? ', COALESCE(tt.IS_ABONEMENT, 0) AS is_abonement'
            : ', 0 AS is_abonement';
        $sql = "SELECT f.ID AS id, f.DTCREATE AS dtcreate, f.DTSTART AS dtstart, f.DTEND AS dtend,
                       f.DURATION AS duration, f.ID1C_USER AS id1c_user,
                       f.ID_TICKET_TYPE AS id_ticket_type,
                       f.ONEC_PACKAGE_ID AS onec_package_id,
                       f.ONEC_DOC_DATE AS onec_doc_date,
                       f.TITLE_NOTE AS title_note,
                       COALESCE(tt.TICKET_TYPE, '') AS ticket_type,
                       COALESCE(tt.ID_TYPE, 0) AS id_type,
                       COALESCE(tt.IS_LIMITED, 0) AS is_limited,
                       COALESCE(tt.IS_PAYER, 0) AS is_payer
                       $oasisSel
                       $abonSel
                FROM $fromSql
                WHERE $sqlWhere ORDER BY $order";
        if ($limit > 0) {
            $sql .= ' LIMIT ' . $limit . ' OFFSET ' . $offset;
        }
        $st = $pdo->prepare($sql);
        $st->execute($params);
        $items = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($items as &$row) {
            $row['title_full'] = FullstatsTicketTitle::formatFromRow($row);
        }
        unset($row);
        return ['items' => $items, 'total' => $total];
    }

    /**
     * @param array{day?:string,from?:string,to?:string,mark?:string,q?:string,order?:string,limit?:int,offset?:int} $opts
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    private static function listLegacy(array $opts): array
    {
        $pdo = Database::pdo();
        $where = ['1=1'];
        $params = [];
        [$from, $to] = self::rangeFromOpts($opts);
        if ($from > 0) {
            $where[] = 'DTSTART >= ?';
            $params[] = $from;
        }
        if ($to > 0) {
            $where[] = 'DTSTART <= ?';
            $params[] = $to;
        }
        $mark = trim((string)($opts['mark'] ?? ''));
        if ($mark === 'unclassified') {
            $where[] = '(ID_TYPE = 0 OR IS_LIMITED = 0 OR IS_PAYER = 0)';
        } elseif ($mark === 'classified') {
            $where[] = '(ID_TYPE > 0 AND IS_LIMITED > 0 AND IS_PAYER > 0)';
        }
        $q = trim((string)($opts['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(TICKET_TYPE LIKE ? OR TITLE_FULL LIKE ?)';
            $like = '%' . $q . '%';
            $params[] = $like;
            $params[] = $like;
        }
        $sqlWhere = implode(' AND ', $where);
        $stc = $pdo->prepare("SELECT COUNT(*) FROM base_fullstats WHERE $sqlWhere");
        $stc->execute($params);
        $total = (int)$stc->fetchColumn();

        $order = trim((string)($opts['order'] ?? ''));
        if ($order === '') {
            $order = 'DTSTART DESC';
        }
        $limit = max(0, (int)($opts['limit'] ?? 50));
        $offset = max(0, (int)($opts['offset'] ?? 0));
        $hasOasis = self::hasOasisColumn();
        $oasisSel = $hasOasis ? ', IS_OASIS AS is_oasis' : ', 0 AS is_oasis';
        $sql = "SELECT ID AS id, DTCREATE AS dtcreate, DTSTART AS dtstart, DTEND AS dtend,
                       DURATION AS duration, ID1C_USER AS id1c_user, TITLE_FULL AS title_full,
                       TICKET_TYPE AS ticket_type, ID_TYPE AS id_type,
                       IS_LIMITED AS is_limited, IS_PAYER AS is_payer
                       $oasisSel
                FROM base_fullstats WHERE $sqlWhere ORDER BY $order";
        if ($limit > 0) {
            $sql .= ' LIMIT ' . $limit . ' OFFSET ' . $offset;
        }
        $st = $pdo->prepare($sql);
        $st->execute($params);
        return ['items' => $st->fetchAll(PDO::FETCH_ASSOC) ?: [], 'total' => $total];
    }

    /**
     * @return list<array<string,mixed>>
     */
    public static function forDay(string $day): array
    {
        $day = trim($day);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) || !Database::tableExists('base_fullstats')) {
            return [];
        }
        if (isset(self::$forDayCache[$day])) {
            return self::$forDayCache[$day];
        }
        $res = self::list([
            'day' => $day,
            'limit' => 0,
            'order' => FullstatsNormalize::canUseNormalizedQueries()
                ? 'f.DTSTART ASC'
                : 'DTSTART ASC',
        ]);
        return self::$forDayCache[$day] = $res['items'];
    }

    /**
     * @param list<string> $days Y-m-d
     * @return array<string,list<array<string,mixed>>>
     */
    public static function forDays(array $days): array
    {
        $normalized = [];
        foreach ($days as $d) {
            $d = trim((string)$d);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
                $normalized[$d] = $d;
            }
        }
        $normalized = array_values($normalized);
        if ($normalized === [] || !Database::tableExists('base_fullstats')) {
            return [];
        }
        sort($normalized);
        $missing = [];
        foreach ($normalized as $d) {
            if (!isset(self::$forDayCache[$d])) {
                $missing[] = $d;
            }
        }
        if ($missing !== []) {
            $from = $missing[0];
            $to = $missing[count($missing) - 1];
            $res = self::list([
                'from' => $from,
                'to' => $to,
                'limit' => 0,
                'order' => FullstatsNormalize::canUseNormalizedQueries()
                    ? 'f.DTSTART ASC'
                    : 'DTSTART ASC',
            ]);
            $byDay = [];
            foreach ($res['items'] as $row) {
                $ts = (int)($row['dtstart'] ?? 0);
                if ($ts < 1) {
                    continue;
                }
                $d = date('Y-m-d', $ts);
                $byDay[$d][] = $row;
            }
            foreach ($missing as $d) {
                self::$forDayCache[$d] = $byDay[$d] ?? [];
            }
        }
        $out = [];
        foreach ($normalized as $d) {
            $out[$d] = self::$forDayCache[$d] ?? [];
        }
        return $out;
    }

    public static function find(int $id): ?array
    {
        if ($id < 1 || !Database::tableExists('base_fullstats')) {
            return null;
        }
        if (FullstatsNormalize::canUseNormalizedQueries()) {
            $hasOasis = self::hasOasisColumn();
            $oasisSel = $hasOasis ? ', f.IS_OASIS AS is_oasis' : ', 0 AS is_oasis';
            $abonSel = FullstatsTicketTypesRepository::hasAbonementColumn()
                ? ', COALESCE(tt.IS_ABONEMENT, 0) AS is_abonement'
                : ', 0 AS is_abonement';
            $st = Database::pdo()->prepare(
                "SELECT f.ID AS id, f.DTCREATE AS dtcreate, f.DTSTART AS dtstart, f.DTEND AS dtend,
                        f.DURATION AS duration, f.ID1C_USER AS id1c_user,
                        f.ID_TICKET_TYPE AS id_ticket_type,
                        f.ONEC_PACKAGE_ID AS onec_package_id,
                        f.ONEC_DOC_DATE AS onec_doc_date,
                        f.TITLE_NOTE AS title_note,
                        COALESCE(tt.TICKET_TYPE, '') AS ticket_type,
                        COALESCE(tt.ID_TYPE, 0) AS id_type,
                        COALESCE(tt.IS_LIMITED, 0) AS is_limited,
                        COALESCE(tt.IS_PAYER, 0) AS is_payer
                        $oasisSel
                        $abonSel
                 FROM base_fullstats f
                 LEFT JOIN base_fullstats_ticket_types tt ON tt.ID = f.ID_TICKET_TYPE
                 WHERE f.ID = ? LIMIT 1"
            );
            $st->execute([$id]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return null;
            }
            $row['title_full'] = FullstatsTicketTitle::formatFromRow($row);
            return $row;
        }
        $oasisSel = self::hasOasisColumn() ? ', IS_OASIS AS is_oasis' : ', 0 AS is_oasis';
        $st = Database::pdo()->prepare(
            'SELECT ID AS id, DTCREATE AS dtcreate, DTSTART AS dtstart, DTEND AS dtend,
                    DURATION AS duration, ID1C_USER AS id1c_user, TITLE_FULL AS title_full,
                    TICKET_TYPE AS ticket_type, ID_TYPE AS id_type,
                    IS_LIMITED AS is_limited, IS_PAYER AS is_payer
                    ' . $oasisSel . '
             FROM base_fullstats WHERE ID = ? LIMIT 1'
        );
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * @param array<string,mixed> $post
     */
    public static function classify(int $id, array $post): void
    {
        $row = self::find($id);
        if (!$row) {
            throw new InvalidArgumentException(t('terminals.err.fullstat_not_found', ['id' => $id]));
        }
        self::classifyByType(
            (string)$row['ticket_type'],
            (int)($post['id_type'] ?? 0),
            (int)($post['is_limited'] ?? 0),
            (int)($post['is_payer'] ?? 0),
            (int)($post['is_oasis'] ?? 0),
            (int)($post['is_abonement'] ?? 0)
        );
    }

    /**
     * @return int rows affected on visits (type update always attempted)
     */
    public static function classifyByType(
        string $ticketType,
        int $idType,
        int $isLimited,
        int $isPayer,
        int $isOasis = 0,
        int $isAbonement = 0
    ): int {
        $ticketType = trim($ticketType);
        if ($ticketType === '' || !Database::tableExists('base_fullstats')) {
            return 0;
        }
        $idType = TicketTypeEnums::normalizeIdType($idType);
        $isLimited = TicketTypeEnums::normalizeIsLimited($isLimited);
        $isPayer = TicketTypeEnums::normalizeIsPayer($isPayer);
        $isOasis = TicketTypeEnums::normalizeIsOasis($isOasis);
        $isAbonement = TicketTypeEnums::normalizeIsAbonement($isAbonement);
        if ($idType === 1) {
            $isPayer = 2;
        } elseif ($idType === 2 || $idType === 3) {
            $isPayer = 1;
        }

        if (FullstatsTicketTypesRepository::tableExists()) {
            $typeId = FullstatsTicketTypesRepository::classify(
                $ticketType,
                $idType,
                $isLimited,
                $isPayer,
                $isOasis,
                $isAbonement
            );
            $n = 0;
            if ($typeId > 0 && self::hasOasisColumn() && FullstatsNormalize::hasFkColumn()) {
                if ($isOasis === 1) {
                    $st = Database::pdo()->prepare(
                        'UPDATE base_fullstats
                         SET IS_OASIS = IF(DTSTART >= ? AND DTSTART < ?, 1, 2)
                         WHERE ID_TICKET_TYPE = ?'
                    );
                    $st->execute([
                        TicketTypeEnums::oasisWindowStart(),
                        TicketTypeEnums::oasisWindowEndExclusive(),
                        $typeId,
                    ]);
                    $n = (int)$st->rowCount();
                } else {
                    $st = Database::pdo()->prepare(
                        'UPDATE base_fullstats SET IS_OASIS = ? WHERE ID_TICKET_TYPE = ?'
                    );
                    $st->execute([$isOasis > 0 ? $isOasis : 2, $typeId]);
                    $n = (int)$st->rowCount();
                }
            }
            // Legacy dual-write while TITLE_FULL still present.
            if (FullstatsNormalize::hasLegacyTitleColumn()
                && FullstatsNormalize::columnExists('base_fullstats', 'TICKET_TYPE')
            ) {
                $n = max($n, self::classifyByTypeLegacy(
                    $ticketType,
                    $idType,
                    $isLimited,
                    $isPayer,
                    $isOasis
                ));
            }
            self::clearDayCache();
            return $n;
        }
        $n = self::classifyByTypeLegacy($ticketType, $idType, $isLimited, $isPayer, $isOasis); // legacy has no abonement col
        self::clearDayCache();
        return $n;
    }

    private static function classifyByTypeLegacy(
        string $ticketType,
        int $idType,
        int $isLimited,
        int $isPayer,
        int $isOasis
    ): int {
        if (self::hasOasisColumn()) {
            if ($isOasis === 1) {
                $st = Database::pdo()->prepare(
                    'UPDATE base_fullstats
                     SET ID_TYPE = ?, IS_LIMITED = ?, IS_PAYER = ?,
                         IS_OASIS = IF(DTSTART >= ? AND DTSTART < ?, 1, 2)
                     WHERE TICKET_TYPE = ?'
                );
                $st->execute([
                    $idType,
                    $isLimited,
                    $isPayer,
                    TicketTypeEnums::oasisWindowStart(),
                    TicketTypeEnums::oasisWindowEndExclusive(),
                    $ticketType,
                ]);
            } else {
                $st = Database::pdo()->prepare(
                    'UPDATE base_fullstats SET ID_TYPE = ?, IS_LIMITED = ?, IS_PAYER = ?, IS_OASIS = ?
                     WHERE TICKET_TYPE = ?'
                );
                $st->execute([$idType, $isLimited, $isPayer, $isOasis, $ticketType]);
            }
        } else {
            $st = Database::pdo()->prepare(
                'UPDATE base_fullstats SET ID_TYPE = ?, IS_LIMITED = ?, IS_PAYER = ?
                 WHERE TICKET_TYPE = ?'
            );
            $st->execute([$idType, $isLimited, $isPayer, $ticketType]);
        }
        return (int)$st->rowCount();
    }

    /**
     * @return list<array{ticket_type:string,title_sample:string,cnt:int,sample_id:int,avg_min:float,max_min:int}>
     */
    public static function unclassifiedTypes(string $q = ''): array
    {
        if (!Database::tableExists('base_fullstats')) {
            return [];
        }
        if (FullstatsNormalize::canUseNormalizedQueries()) {
            return self::unclassifiedTypesNormalized($q);
        }
        return self::unclassifiedTypesLegacy($q);
    }

    /**
     * @return list<array{ticket_type:string,title_sample:string,cnt:int,sample_id:int,avg_min:float,max_min:int}>
     */
    private static function unclassifiedTypesNormalized(string $q): array
    {
        $visitMin = 'CASE
            WHEN f.DURATION > 0 AND f.DURATION <= 1440 THEN f.DURATION
            WHEN f.DTEND > f.DTSTART THEN ROUND((f.DTEND - f.DTSTART) / 60)
            ELSE NULL
        END';
        $flagGaps = '(tt.ID_TYPE = 0 OR tt.IS_LIMITED = 0 OR tt.IS_PAYER = 0)';
        if (FullstatsTicketTypesRepository::hasAbonementColumn()) {
            $flagGaps = '(' . substr($flagGaps, 1, -1) . ' OR tt.IS_ABONEMENT = 0)';
        }
        $where = [$flagGaps, "tt.TICKET_TYPE <> ''"];
        $params = [];
        $q = trim($q);
        if ($q !== '') {
            $where[] = '(tt.TICKET_TYPE LIKE ? OR tt.TITLE_SAMPLE LIKE ?)';
            $like = '%' . $q . '%';
            $params[] = $like;
            $params[] = $like;
        }
        $sqlWhere = implode(' AND ', $where);
        $sql = "SELECT tt.TICKET_TYPE AS ticket_type,
                       COALESCE(NULLIF(tt.TITLE_SAMPLE, ''), tt.TICKET_TYPE) AS title_sample,
                       COUNT(*) AS cnt,
                       MIN(f.ID) AS sample_id,
                       AVG($visitMin) AS avg_min,
                       MAX($visitMin) AS max_min
                FROM base_fullstats f
                INNER JOIN base_fullstats_ticket_types tt ON tt.ID = f.ID_TICKET_TYPE
                WHERE $sqlWhere
                GROUP BY tt.ID, tt.TICKET_TYPE, tt.TITLE_SAMPLE
                ORDER BY tt.TICKET_TYPE ASC";
        $st = Database::pdo()->prepare($sql);
        $st->execute($params);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'ticket_type' => (string)($r['ticket_type'] ?? ''),
                'title_sample' => (string)($r['title_sample'] ?? ''),
                'cnt' => (int)($r['cnt'] ?? 0),
                'sample_id' => (int)($r['sample_id'] ?? 0),
                'avg_min' => round((float)($r['avg_min'] ?? 0), 1),
                'max_min' => (int)round((float)($r['max_min'] ?? 0)),
            ];
        }
        return $out;
    }

    /**
     * @return list<array{ticket_type:string,title_sample:string,cnt:int,sample_id:int,avg_min:float,max_min:int}>
     */
    private static function unclassifiedTypesLegacy(string $q): array
    {
        $visitMin = 'CASE
            WHEN DURATION > 0 AND DURATION <= 1440 THEN DURATION
            WHEN DTEND > DTSTART THEN ROUND((DTEND - DTSTART) / 60)
            ELSE NULL
        END';
        $where = ['(ID_TYPE = 0 OR IS_LIMITED = 0 OR IS_PAYER = 0)', "TICKET_TYPE <> ''"];
        $params = [];
        $q = trim($q);
        if ($q !== '') {
            $where[] = '(TICKET_TYPE LIKE ? OR TITLE_FULL LIKE ?)';
            $like = '%' . $q . '%';
            $params[] = $like;
            $params[] = $like;
        }
        $sqlWhere = implode(' AND ', $where);
        $sql = "SELECT TICKET_TYPE AS ticket_type,
                       MIN(TITLE_FULL) AS title_sample,
                       COUNT(*) AS cnt,
                       MIN(ID) AS sample_id,
                       AVG($visitMin) AS avg_min,
                       MAX($visitMin) AS max_min
                FROM base_fullstats
                WHERE $sqlWhere
                GROUP BY TICKET_TYPE
                ORDER BY TICKET_TYPE ASC";
        $st = Database::pdo()->prepare($sql);
        $st->execute($params);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'ticket_type' => (string)($r['ticket_type'] ?? ''),
                'title_sample' => (string)($r['title_sample'] ?? ''),
                'cnt' => (int)($r['cnt'] ?? 0),
                'sample_id' => (int)($r['sample_id'] ?? 0),
                'avg_min' => round((float)($r['avg_min'] ?? 0), 1),
                'max_min' => (int)round((float)($r['max_min'] ?? 0)),
            ];
        }
        return $out;
    }

    /**
     * @param list<array<string,mixed>> $rows
     */
    public static function replaceDay(int $dayStart, array $rows, bool $copyClassification = true): int
    {
        if (!Database::tableExists('base_fullstats') || $rows === []) {
            return 0;
        }
        if (FullstatsNormalize::canUseNormalizedQueries()) {
            return self::replaceDayNormalized($dayStart, $rows, $copyClassification);
        }
        return self::replaceDayLegacy($dayStart, $rows, $copyClassification);
    }

    /**
     * @param list<array<string,mixed>> $rows
     */
    private static function replaceDayNormalized(int $dayStart, array $rows, bool $copyClassification): int
    {
        $dayEnd = $dayStart + 86400 - 1;
        $pdo = Database::pdo();
        $hasOasis = self::hasOasisColumn();
        $hasPhone = self::hasClientPhoneColumn();
        $hasVisitor = self::hasVisitorCodeColumn();
        $legacy = FullstatsNormalize::hasLegacyTitleColumn();
        $classByType = [];
        if ($copyClassification) {
            foreach ($rows as $r) {
                $t = trim((string)($r['ticket_type'] ?? ''));
                if ($t === '' && !empty($r['title_full'])) {
                    $t = (string)(FullstatsTicketTitle::parse((string)$r['title_full'])['ticket_type'] ?? '');
                }
                if ($t !== '' && !isset($classByType[$t])) {
                    $classByType[$t] = self::classificationForType($t);
                }
            }
        }
        $pdo->beginTransaction();
        try {
            $del = $pdo->prepare('DELETE FROM base_fullstats WHERE DTSTART BETWEEN ? AND ?');
            $del->execute([$dayStart, $dayEnd]);

            $phoneCol = $hasPhone ? ', CLIENT_PHONE' : '';
            $phonePh = $hasPhone ? ',?' : '';
            $visCol = $hasVisitor ? ', CLIENT_NAMEANONIM, CLIENT_VISITOR_CODE' : '';
            $visPh = $hasVisitor ? ',?,?' : '';
            if ($legacy) {
                $ins = $pdo->prepare(
                    'INSERT INTO base_fullstats
                     (DTCREATE, DTSTART, DTEND, DURATION, ID1C_USER' . $phoneCol . $visCol . ',
                      ID_TICKET_TYPE, ONEC_PACKAGE_ID, ONEC_DOC_DATE, TITLE_NOTE,
                      TITLE_FULL, TICKET_TYPE, ID_TYPE, IS_LIMITED, IS_PAYER'
                    . ($hasOasis ? ', IS_OASIS' : '') . ')
                     VALUES (?,?,?,?,?' . $phonePh . $visPh . ',?,?,?,?,?,?,?,?,?' . ($hasOasis ? ',?' : '') . ')'
                );
            } else {
                $ins = $pdo->prepare(
                    'INSERT INTO base_fullstats
                     (DTCREATE, DTSTART, DTEND, DURATION, ID1C_USER' . $phoneCol . $visCol . ',
                      ID_TICKET_TYPE, ONEC_PACKAGE_ID, ONEC_DOC_DATE, TITLE_NOTE'
                    . ($hasOasis ? ', IS_OASIS' : '') . ')
                     VALUES (?,?,?,?,?' . $phonePh . $visPh . ',?,?,?,?' . ($hasOasis ? ',?' : '') . ')'
                );
            }

            $n = 0;
            $now = time();
            $u32 = static function (int $v): int {
                if ($v < 0) {
                    return 0;
                }
                if ($v > 4294967295) {
                    return 4294967295;
                }
                return $v;
            };
            foreach ($rows as $r) {
                $titleFull = (string)($r['title_full'] ?? '');
                $ticketType = trim((string)($r['ticket_type'] ?? ''));
                $parsed = FullstatsTicketTitle::parse($titleFull, $ticketType);
                if ($ticketType === '') {
                    $ticketType = $parsed['ticket_type'];
                }
                $packageId = (int)($r['onec_package_id'] ?? 0);
                if ($packageId < 1) {
                    $packageId = (int)$parsed['onec_package_id'];
                }
                $docDate = $r['onec_doc_date'] ?? $parsed['onec_doc_date'];
                if (is_string($docDate)) {
                    $docDate = trim($docDate) !== '' ? $docDate : null;
                } else {
                    $docDate = null;
                }
                $note = trim((string)($r['title_note'] ?? ''));
                if ($note === '') {
                    $note = $parsed['title_note'];
                }

                $idType = (int)($r['id_type'] ?? 0);
                $isLimited = (int)($r['is_limited'] ?? 0);
                $isPayer = (int)($r['is_payer'] ?? 0);
                $isOasis = (int)($r['is_oasis'] ?? 0);
                $class = $copyClassification && $ticketType !== ''
                    ? ($classByType[$ticketType] ?? null)
                    : null;
                if (is_array($class)) {
                    $idType = (int)$class['id_type'];
                    $isLimited = (int)$class['is_limited'];
                    $isPayer = (int)$class['is_payer'];
                    $isOasis = (int)($class['is_oasis'] ?? 0);
                }
                if ($isOasis < 1) {
                    $isOasis = 2;
                }
                if ($isOasis === 1 && !TicketTypeEnums::dtInOasisWindow($u32((int)($r['dtstart'] ?? 0)))) {
                    $isOasis = 2;
                }

                $typeId = $ticketType !== ''
                    ? FullstatsTicketTypesRepository::upsert($ticketType, $titleFull !== '' ? $titleFull : $ticketType, null)
                    : 0;
                // Do not overwrite classification on every import upsert — only seed empty type.
                if ($typeId > 0 && is_array($class)) {
                    // keep existing type flags; already loaded via classificationForType
                }

                $vals = [
                    $u32((int)($r['dtcreate'] ?? $now)),
                    $u32((int)($r['dtstart'] ?? 0)),
                    $u32((int)($r['dtend'] ?? 0)),
                    $u32((int)($r['duration'] ?? 0)),
                    (string)($r['id1c_user'] ?? ''),
                ];
                if ($hasPhone) {
                    $vals[] = self::normalizeClientPhone((string)($r['client_phone'] ?? ''));
                }
                if ($hasVisitor) {
                    $anon = trim((string)($r['client_nameanonim'] ?? ''));
                    $vals[] = mb_substr($anon, 0, 120);
                    $code = trim((string)($r['client_visitor_code'] ?? ''));
                    if ($code === '' && class_exists('OnecClient', false)) {
                        $code = OnecClient::extractVisitorCode($anon);
                    }
                    $vals[] = mb_substr($code, 0, 32);
                }
                $vals[] = $typeId;
                $vals[] = $packageId;
                $vals[] = $docDate;
                $vals[] = FullstatsTicketTitle::normalizeNote($note);
                if ($legacy) {
                    $vals[] = $titleFull !== ''
                        ? $titleFull
                        : FullstatsTicketTitle::format(
                            $ticketType,
                            $packageId,
                            $docDate,
                            $note,
                            $u32((int)($r['dtstart'] ?? 0))
                        );
                    $vals[] = $ticketType;
                    $vals[] = $u32($idType);
                    $vals[] = $u32($isLimited);
                    $vals[] = $u32($isPayer);
                }
                if ($hasOasis) {
                    $vals[] = $u32($isOasis);
                }
                $ins->execute($vals);
                $n++;
            }
            $pdo->commit();
            self::clearDayCache();
            return $n;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    private static function normalizeClientPhone(string $raw): string
    {
        if (class_exists('OnecClient', false)) {
            return OnecClient::normalizePhoneDigits($raw);
        }
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if (strlen($digits) === 11 && ($digits[0] === '8' || $digits[0] === '7')) {
            return '7' . substr($digits, 1);
        }
        if (strlen($digits) === 10) {
            return '7' . $digits;
        }
        return strlen($digits) >= 10 ? $digits : '';
    }

    /**
     * @param list<array<string,mixed>> $rows
     */
    private static function replaceDayLegacy(int $dayStart, array $rows, bool $copyClassification): int
    {
        $dayEnd = $dayStart + 86400 - 1;
        $pdo = Database::pdo();
        $hasOasis = self::hasOasisColumn();
        $hasPhone = self::hasClientPhoneColumn();
        $hasVisitor = self::hasVisitorCodeColumn();
        $classByType = [];
        if ($copyClassification) {
            $types = [];
            foreach ($rows as $r) {
                $t = trim((string)($r['ticket_type'] ?? ''));
                if ($t !== '') {
                    $types[$t] = true;
                }
            }
            foreach (array_keys($types) as $ticketType) {
                $classByType[$ticketType] = self::classificationForType($ticketType);
            }
        }
        $pdo->beginTransaction();
        try {
            $del = $pdo->prepare('DELETE FROM base_fullstats WHERE DTSTART BETWEEN ? AND ?');
            $del->execute([$dayStart, $dayEnd]);
            $phoneCol = $hasPhone ? ', CLIENT_PHONE' : '';
            $phonePh = $hasPhone ? ',?' : '';
            $visCol = $hasVisitor ? ', CLIENT_NAMEANONIM, CLIENT_VISITOR_CODE' : '';
            $visPh = $hasVisitor ? ',?,?' : '';
            if ($hasOasis) {
                $ins = $pdo->prepare(
                    'INSERT INTO base_fullstats
                     (DTCREATE, DTSTART, DTEND, DURATION, ID1C_USER' . $phoneCol . $visCol . ', TITLE_FULL, TICKET_TYPE, ID_TYPE, IS_LIMITED, IS_PAYER, IS_OASIS)
                     VALUES (?,?,?,?,?' . $phonePh . $visPh . ',?,?,?,?,?,?)'
                );
            } else {
                $ins = $pdo->prepare(
                    'INSERT INTO base_fullstats
                     (DTCREATE, DTSTART, DTEND, DURATION, ID1C_USER' . $phoneCol . $visCol . ', TITLE_FULL, TICKET_TYPE, ID_TYPE, IS_LIMITED, IS_PAYER)
                     VALUES (?,?,?,?,?' . $phonePh . $visPh . ',?,?,?,?,?)'
                );
            }
            $n = 0;
            $now = time();
            $u32 = static function (int $v): int {
                if ($v < 0) {
                    return 0;
                }
                if ($v > 4294967295) {
                    return 4294967295;
                }
                return $v;
            };
            foreach ($rows as $r) {
                $ticketType = (string)($r['ticket_type'] ?? '');
                $idType = (int)($r['id_type'] ?? 0);
                $isLimited = (int)($r['is_limited'] ?? 0);
                $isPayer = (int)($r['is_payer'] ?? 0);
                $isOasis = (int)($r['is_oasis'] ?? 0);
                if ($copyClassification && $ticketType !== '' && isset($classByType[$ticketType])) {
                    $c = $classByType[$ticketType];
                    if ($c !== null) {
                        $idType = (int)$c['id_type'];
                        $isLimited = (int)$c['is_limited'];
                        $isPayer = (int)$c['is_payer'];
                        $isOasis = (int)($c['is_oasis'] ?? 0);
                    }
                }
                $vals = [
                    $u32((int)($r['dtcreate'] ?? $now)),
                    $u32((int)($r['dtstart'] ?? 0)),
                    $u32((int)($r['dtend'] ?? 0)),
                    $u32((int)($r['duration'] ?? 0)),
                    (string)($r['id1c_user'] ?? ''),
                ];
                if ($hasPhone) {
                    $vals[] = self::normalizeClientPhone((string)($r['client_phone'] ?? ''));
                }
                if ($hasVisitor) {
                    $anon = trim((string)($r['client_nameanonim'] ?? ''));
                    $vals[] = mb_substr($anon, 0, 120);
                    $code = trim((string)($r['client_visitor_code'] ?? ''));
                    if ($code === '' && class_exists('OnecClient', false)) {
                        $code = OnecClient::extractVisitorCode($anon);
                    }
                    $vals[] = mb_substr($code, 0, 32);
                }
                $vals[] = (string)($r['title_full'] ?? '');
                $vals[] = $ticketType;
                $vals[] = $u32($idType);
                $vals[] = $u32($isLimited);
                $vals[] = $u32($isPayer);
                if ($hasOasis) {
                    $vals[] = $isOasis > 0 ? $u32($isOasis) : 2;
                }
                $ins->execute($vals);
                $n++;
            }
            $pdo->commit();
            self::clearDayCache();
            return $n;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * @return array{id_type:int,is_limited:int,is_payer:int,is_oasis:int}|null
     */
    public static function classificationForType(string $ticketType): ?array
    {
        $ticketType = trim($ticketType);
        if ($ticketType === '') {
            return null;
        }
        if (FullstatsTicketTypesRepository::tableExists()) {
            $fromTypes = FullstatsTicketTypesRepository::classificationForType($ticketType);
            if ($fromTypes !== null) {
                return $fromTypes;
            }
        }
        if (!Database::tableExists('base_fullstats')
            || !FullstatsNormalize::columnExists('base_fullstats', 'TICKET_TYPE')
        ) {
            return null;
        }
        $hasOasis = self::hasOasisColumn();
        $oasisSel = $hasOasis ? ', IS_OASIS AS is_oasis' : ', 0 AS is_oasis';
        $mark = $hasOasis
            ? '(ID_TYPE > 0 OR IS_LIMITED > 0 OR IS_PAYER > 0 OR IS_OASIS > 0)'
            : '(ID_TYPE > 0 OR IS_LIMITED > 0 OR IS_PAYER > 0)';
        $st = Database::pdo()->prepare(
            "SELECT ID_TYPE AS id_type, IS_LIMITED AS is_limited, IS_PAYER AS is_payer
                    $oasisSel
             FROM base_fullstats
             WHERE TICKET_TYPE = ?
               AND $mark
             ORDER BY ID DESC
             LIMIT 1"
        );
        $st->execute([$ticketType]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        return [
            'id_type' => (int)$row['id_type'],
            'is_limited' => (int)$row['is_limited'],
            'is_payer' => (int)$row['is_payer'],
            'is_oasis' => (int)($row['is_oasis'] ?? 0),
        ];
    }

    public static function clearDayCache(): void
    {
        self::$forDayCache = [];
        self::$hasOasis = null;
    }

    public static function ensureOasisNamedInWindow(): int
    {
        if (!self::hasOasisColumn()) {
            return 0;
        }
        if (FullstatsNormalize::canUseNormalizedQueries()) {
            $upd = Database::pdo()->prepare(
                'UPDATE base_fullstats f
                 INNER JOIN base_fullstats_ticket_types tt ON tt.ID = f.ID_TICKET_TYPE
                 SET f.IS_OASIS = 1
                 WHERE f.DTSTART >= ? AND f.DTSTART < ?
                   AND f.IS_OASIS <> 1
                   AND (
                     tt.TICKET_TYPE LIKE ?
                     OR tt.TICKET_TYPE LIKE ?
                     OR tt.IS_OASIS = 1
                   )'
            );
            $upd->execute([
                TicketTypeEnums::oasisWindowStart(),
                TicketTypeEnums::oasisWindowEndExclusive(),
                '%оазис%',
                '%oasis%',
            ]);
            return (int)$upd->rowCount();
        }
        if (!FullstatsNormalize::hasLegacyTitleColumn()) {
            return 0;
        }
        $upd = Database::pdo()->prepare(
            'UPDATE base_fullstats SET IS_OASIS = 1
             WHERE DTSTART >= ? AND DTSTART < ?
               AND IS_OASIS <> 1
               AND (
                 TICKET_TYPE LIKE ?
                 OR TICKET_TYPE LIKE ?
                 OR TITLE_FULL LIKE ?
                 OR TITLE_FULL LIKE ?
               )'
        );
        $upd->execute([
            TicketTypeEnums::oasisWindowStart(),
            TicketTypeEnums::oasisWindowEndExclusive(),
            '%оазис%',
            '%oasis%',
            '%оазис%',
            '%oasis%',
        ]);
        return (int)$upd->rowCount();
    }

    /**
     * @return array{updated:int,remaining:int,named:int,done:bool}
     */
    public static function backfillOasisNotChunk(int $limit = 25000): array
    {
        if (!self::hasOasisColumn()) {
            return ['updated' => 0, 'remaining' => 0, 'named' => 0, 'done' => true];
        }
        $limit = max(1000, min(100000, $limit));
        $pdo = Database::pdo();
        $named = self::ensureOasisNamedInWindow();
        $updated = (int)$pdo->exec(
            'UPDATE base_fullstats SET IS_OASIS = 2
             WHERE IS_OASIS = 0
             LIMIT ' . $limit
        );
        $remaining = (int)$pdo->query(
            'SELECT COUNT(*) FROM base_fullstats WHERE IS_OASIS = 0'
        )->fetchColumn();
        return [
            'updated' => $updated,
            'remaining' => $remaining,
            'named' => $named,
            'done' => $remaining < 1,
        ];
    }

    public static function oasisBackfillRemaining(): int
    {
        if (!self::hasOasisColumn()) {
            return 0;
        }
        return (int)Database::pdo()->query(
            'SELECT COUNT(*) FROM base_fullstats WHERE IS_OASIS = 0'
        )->fetchColumn();
    }

    /**
     * @param list<string> $days Y-m-d
     * @return array<string,array{oasis:int,adult:int,child:int}>
     */
    public static function dayTypeCounts(array $days): array
    {
        $normalized = [];
        foreach ($days as $d) {
            $d = trim((string)$d);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
                $normalized[$d] = $d;
            }
        }
        $normalized = array_values($normalized);
        $out = [];
        foreach ($normalized as $d) {
            $out[$d] = ['oasis' => 0, 'adult' => 0, 'child' => 0];
        }
        if ($normalized === [] || !Database::tableExists('base_fullstats')) {
            return $out;
        }
        sort($normalized);
        $from = (int)strtotime($normalized[0] . ' 00:00:00');
        $toExcl = (int)strtotime($normalized[count($normalized) - 1] . ' 00:00:00') + 86400;
        if ($from < 1 || $toExcl <= $from) {
            return $out;
        }

        $hasOasis = self::hasOasisColumn();
        // Prefer join once legacy ID_TYPE is gone; during transition keep visit ID_TYPE.
        if (FullstatsNormalize::isNormalized()
            || (FullstatsNormalize::canUseNormalizedQueries()
                && !FullstatsNormalize::columnExists('base_fullstats', 'ID_TYPE'))
        ) {
            if ($hasOasis) {
                $sql = 'SELECT FROM_UNIXTIME(f.DTSTART, \'%Y-%m-%d\') AS d,
                               SUM(f.IS_OASIS = 1) AS oasis,
                               SUM(f.IS_OASIS <> 1 AND tt.ID_TYPE = 3) AS adult,
                               SUM(f.IS_OASIS <> 1 AND tt.ID_TYPE = 1) AS child
                        FROM base_fullstats f
                        LEFT JOIN base_fullstats_ticket_types tt ON tt.ID = f.ID_TICKET_TYPE
                        WHERE f.DTSTART >= ? AND f.DTSTART < ?
                        GROUP BY d';
            } else {
                $sql = 'SELECT FROM_UNIXTIME(f.DTSTART, \'%Y-%m-%d\') AS d,
                               0 AS oasis,
                               SUM(tt.ID_TYPE = 3) AS adult,
                               SUM(tt.ID_TYPE = 1) AS child
                        FROM base_fullstats f
                        LEFT JOIN base_fullstats_ticket_types tt ON tt.ID = f.ID_TICKET_TYPE
                        WHERE f.DTSTART >= ? AND f.DTSTART < ?
                        GROUP BY d';
            }
        } elseif ($hasOasis) {
            $sql = 'SELECT FROM_UNIXTIME(DTSTART, \'%Y-%m-%d\') AS d,
                           SUM(IS_OASIS = 1) AS oasis,
                           SUM(IS_OASIS <> 1 AND ID_TYPE = 3) AS adult,
                           SUM(IS_OASIS <> 1 AND ID_TYPE = 1) AS child
                    FROM base_fullstats
                    WHERE DTSTART >= ? AND DTSTART < ?
                    GROUP BY d';
        } else {
            $sql = 'SELECT FROM_UNIXTIME(DTSTART, \'%Y-%m-%d\') AS d,
                           0 AS oasis,
                           SUM(ID_TYPE = 3) AS adult,
                           SUM(ID_TYPE = 1) AS child
                    FROM base_fullstats
                    WHERE DTSTART >= ? AND DTSTART < ?
                    GROUP BY d';
        }
        $st = Database::pdo()->prepare($sql);
        $st->execute([$from, $toExcl]);
        while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            $d = (string)($row['d'] ?? '');
            if ($d === '' || !isset($out[$d])) {
                continue;
            }
            $out[$d] = [
                'oasis' => (int)($row['oasis'] ?? 0),
                'adult' => (int)($row['adult'] ?? 0),
                'child' => (int)($row['child'] ?? 0),
            ];
        }
        return $out;
    }

    /**
     * @param array{day?:string,from?:string,to?:string} $opts
     * @return array{0:int,1:int}
     */
    private static function rangeFromOpts(array $opts): array
    {
        $day = trim((string)($opts['day'] ?? ''));
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
            $from = (int)strtotime($day . ' 00:00:00');
            return [$from, $from + 86399];
        }
        $fromS = trim((string)($opts['from'] ?? ''));
        $toS = trim((string)($opts['to'] ?? ''));
        $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromS) ? (int)strtotime($fromS . ' 00:00:00') : 0;
        $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', $toS) ? (int)strtotime($toS . ' 23:59:59') : 0;
        return [$from, $to];
    }
}
