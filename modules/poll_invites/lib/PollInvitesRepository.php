<?php
declare(strict_types=1);

final class PollInvitesRepository
{
    /** @return array<string,string> */
    public static function listSortMap(): array
    {
        return [
            'id' => 'i.ID',
            'created' => 'i.DT_CREATE',
            'expire' => 'i.DT_EXPIRE',
            'completed' => 'i.DT_COMPLETED',
            'poll' => 'i.ID_POLL',
            'client' => 'i.ID_USER',
        ];
    }

    /**
     * Shared list filter predicate (alias `i`).
     *
     * @param array{
     *   q?:string,id_poll?:int|string,progress?:string,id_operator?:int|string,id_resp?:int|string,
     *   day?:string,user_id?:int
     * } $opts
     * @return array{sql:string,params:list<mixed>}
     */
    public static function listWhere(array $opts = []): array
    {
        $where = ['1=1'];
        $params = [];
        $hasProcStaff = Database::columnExists('base_poll_invites', 'ID_PROC_OPERATOR');

        $day = trim((string)($opts['day'] ?? ''));
        if ($day !== '' && $day !== 'all' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)
            && Database::tableExists('base_procedures')
        ) {
            $from = (int)strtotime($day . ' 00:00:00');
            $to = (int)strtotime($day . ' 23:59:59');
            $where[] = 'EXISTS (
                SELECT 1 FROM base_procedures prd
                WHERE prd.ID = i.ID_PROC AND prd.DTSTART >= ? AND prd.DTSTART <= ?
            )';
            $params[] = $from;
            $params[] = $to;
        }

        $q = trim((string)($opts['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(CAST(i.ID AS CHAR) = ? OR i.CODE LIKE ? OR CAST(i.ID_USER AS CHAR) = ?)';
            $params[] = $q;
            $params[] = '%' . $q . '%';
            $params[] = $q;
        }
        $pollId = (int)($opts['id_poll'] ?? 0);
        if ($pollId > 0) {
            $where[] = 'i.ID_POLL = ?';
            $params[] = $pollId;
        }
        $op = (int)($opts['id_operator'] ?? 0);
        $respId = (int)($opts['id_resp'] ?? 0);
        if ($respId > 0) {
            if ($hasProcStaff) {
                $where[] = '(i.ID_PROC_OPERATOR = ? OR i.ID_PROC_ADMIN = ? OR i.RESP_USERS LIKE ?)';
                $params[] = $respId;
                $params[] = $respId;
                $params[] = '%#' . $respId . '#%';
            } else {
                $where[] = 'i.RESP_USERS LIKE ?';
                $params[] = '%#' . $respId . '#%';
            }
        }
        $uidScope = (int)($opts['user_id'] ?? Auth::userId());
        $progress = (string)($opts['progress'] ?? '');
        $now = time();
        if ($progress === 'open') {
            // Shared open predicate (STATUS!=2 + linked scope); optional id_operator narrows further for super.
            $open = self::openWhereSql('i', $uidScope);
            $where[] = '(' . $open['sql'] . ')';
            foreach ($open['params'] as $p) {
                $params[] = $p;
            }
            if ($op > 0 && Auth::capability('SUPERADMIN_ACCESS')) {
                $where[] = 'i.ID_OPERATOR_LINKED = ?';
                $params[] = $op;
            }
        } else {
            // progress=unviewed is scoped by responsibility (RESP_USERS / proc staff),
            // same as countUnviewedForUser — do NOT also require ID_OPERATOR_LINKED
            // (executor may differ from linked fill operator; badge would show empty list).
            if ($progress !== 'unviewed') {
                if ($op > 0) {
                    $where[] = 'i.ID_OPERATOR_LINKED = ?';
                    $params[] = $op;
                } elseif (!Auth::capability('SUPERADMIN_ACCESS')) {
                    // Non-super: only invites linked to self (unassigned = director only).
                    $where[] = 'i.ID_OPERATOR_LINKED = ?';
                    $params[] = $uidScope;
                }
            } elseif ($op > 0) {
                // Optional further narrow on unviewed (super filter UI).
                $where[] = 'i.ID_OPERATOR_LINKED = ?';
                $params[] = $op;
            }
            if ($progress === 'done') {
                $where[] = 'i.DT_COMPLETED > 0';
            } elseif ($progress === 'unviewed') {
                // Completed + current user is responsible + not yet marked viewed.
                $token = '%#' . $uidScope . '#%';
                $where[] = 'i.DT_COMPLETED > 0';
                if ($hasProcStaff) {
                    $where[] = '(i.RESP_USERS LIKE ? OR i.ID_PROC_OPERATOR = ? OR i.ID_PROC_ADMIN = ?)';
                    $params[] = $token;
                    $params[] = $uidScope;
                    $params[] = $uidScope;
                } else {
                    $where[] = 'i.RESP_USERS LIKE ?';
                    $params[] = $token;
                }
                $where[] = "(i.RESP_USERS_VIEWED = '' OR i.RESP_USERS_VIEWED NOT LIKE ?)";
                $params[] = $token;
            } elseif ($progress === 'unfilled') {
                $where[] = '(' . self::unfilledWhereSql('i') . ')';
            } elseif ($progress === 'expired') {
                $where[] = 'i.DT_COMPLETED = 0 AND i.STATUS != 2 AND i.DT_EXPIRE > 0 AND i.DT_EXPIRE < ?';
                $params[] = $now;
            }
        }

        return ['sql' => implode(' AND ', $where), 'params' => $params];
    }

    /**
     * True when list filters narrow the set (safe for empty-selection purge).
     *
     * @param array<string,mixed> $filters
     */
    public static function hasListScope(array $filters): bool
    {
        $day = trim((string)($filters['day'] ?? ''));
        return (int)($filters['id_poll'] ?? 0) > 0
            || trim((string)($filters['progress'] ?? '')) !== ''
            || trim((string)($filters['q'] ?? '')) !== ''
            || (int)($filters['id_operator'] ?? 0) > 0
            || (int)($filters['id_resp'] ?? 0) > 0
            || ($day !== '' && $day !== 'all' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $day));
    }

    /**
     * @param array{
     *   q?:string,id_poll?:int,progress?:string,id_operator?:int,id_resp?:int,day?:string,
     *   order?:string,limit?:int,offset?:int
     * } $opts
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    public static function list(array $opts = []): array
    {
        if (!Database::tableExists('base_poll_invites')) {
            return ['items' => [], 'total' => 0];
        }
        $pdo = Database::pdo();
        $hasProcStaff = Database::columnExists('base_poll_invites', 'ID_PROC_OPERATOR');
        $lw = self::listWhere($opts);
        $sqlWhere = $lw['sql'];
        $params = $lw['params'];
        $stc = $pdo->prepare("SELECT COUNT(*) FROM base_poll_invites i WHERE $sqlWhere");
        $stc->execute($params);
        $total = (int)$stc->fetchColumn();

        $order = trim((string)($opts['order'] ?? ''));
        if ($order === '') {
            $order = 'i.ID DESC';
        }
        $limit = max(0, (int)($opts['limit'] ?? 50));
        $offset = max(0, (int)($opts['offset'] ?? 0));

        $joinPoll = Database::tableExists('base_polls')
            ? 'LEFT JOIN base_polls p ON p.ID = i.ID_POLL'
            : '';
        $pollName = $joinPoll !== '' ? 'p.NAME AS poll_name' : "'' AS poll_name";
        $joinProc = Database::tableExists('base_procedures')
            ? 'LEFT JOIN base_procedures pr ON pr.ID = i.ID_PROC'
            : '';
        $joinGood = ($joinProc !== '' && Database::tableExists('base_products'))
            ? 'LEFT JOIN base_products g ON g.id = pr.ID_GOOD'
            : '';
        $procCols = $joinProc !== ''
            ? 'pr.DTSTART AS proc_dtstart, pr.DTEND AS proc_dtend,'
                . ($joinGood !== '' ? ' g.name AS proc_product_name,' : " '' AS proc_product_name,")
            : 'NULL AS proc_dtstart, NULL AS proc_dtend, \'\' AS proc_product_name,';
        $scoreCols = $hasProcStaff
            ? 'i.ID_PROC_OPERATOR AS id_proc_operator, i.ID_PROC_ADMIN AS id_proc_admin,
               i.SCORE_STAFF AS score_staff, i.SCORE_SERVICE AS score_service,
               i.RESP_USERS AS resp_users,'
            : '0 AS id_proc_operator, 0 AS id_proc_admin,
               NULL AS score_staff, NULL AS score_service,
               i.RESP_USERS AS resp_users,';

        $sql = "SELECT i.ID AS id, i.ID_POLL AS id_poll, i.ID_USER AS id_user, i.ID_PROC AS id_proc,
                       i.CODE AS code, i.DT_CREATE AS dt_create, i.DT_EXPIRE AS dt_expire,
                       i.DT_COMPLETED AS dt_completed, i.STATUS AS status,
                       i.ID_OPERATOR_LINKED AS id_operator_linked,
                       i.DATA_TEXT AS data_text, i.DATA_OPTS AS data_opts, i.LOG AS log,
                       i.RESP_USERS_VIEWED AS resp_users_viewed,
                       {$scoreCols}
                       {$procCols}
                       $pollName
                FROM base_poll_invites i
                $joinPoll
                $joinProc
                $joinGood
                WHERE $sqlWhere ORDER BY $order";
        if ($limit > 0) {
            $sql .= ' LIMIT ' . $limit . ' OFFSET ' . $offset;
        }
        $st = $pdo->prepare($sql);
        $st->execute($params);
        return ['items' => $st->fetchAll(PDO::FETCH_ASSOC) ?: [], 'total' => $total];
    }

    /**
     * Record ids referenced in speech fill log (`record=123`).
     *
     * @return list<int>
     */
    public static function speechRecordIdsFromLog(string $log): array
    {
        if ($log === '' || !preg_match_all('/\brecord=(\d+)\b/', $log, $m)) {
            return [];
        }
        $ids = [];
        foreach ($m[1] as $raw) {
            $id = (int)$raw;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        return array_values($ids);
    }

    /** First non-empty DATA_TEXT value (speech snippet / free text). */
    public static function transcriptSnippet($dataText, int $maxLen = 0): string
    {
        $decoded = is_array($dataText)
            ? $dataText
            : (class_exists('PollAnswersCodec', false)
                ? PollAnswersCodec::decode((string)$dataText)
                : []);
        if (!is_array($decoded)) {
            return '';
        }
        $snippet = '';
        foreach ($decoded as $tv) {
            $tv = trim((string)$tv);
            if ($tv !== '') {
                $snippet = $tv;
                break;
            }
        }
        if ($snippet === '' || $maxLen < 1) {
            return $snippet;
        }
        if (function_exists('mb_substr')) {
            return mb_strlen($snippet) > $maxLen
                ? mb_substr($snippet, 0, $maxLen) . '…'
                : $snippet;
        }
        return strlen($snippet) > $maxLen ? substr($snippet, 0, $maxLen) . '…' : $snippet;
    }

    public static function isViewedByUser(string $respUsersViewed, int $uid): bool
    {
        if ($uid < 1) {
            return false;
        }
        return strpos($respUsersViewed, '#' . $uid . '#') !== false;
    }

    /**
     * Staff ids who marked the invite viewed (`RESP_USERS_VIEWED` tokens `#uid#`).
     *
     * @return list<int>
     */
    public static function viewerIdsFromViewed(string $respUsersViewed): array
    {
        if ($respUsersViewed === '' || !preg_match_all('/#(\d+)#/', $respUsersViewed, $m)) {
            return [];
        }
        $ids = [];
        foreach ($m[1] as $raw) {
            $id = (int)$raw;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        return array_values($ids);
    }

    public static function isResponsibleUser(array $invite, int $uid): bool
    {
        if ($uid < 1) {
            return false;
        }
        if ((int)($invite['id_proc_operator'] ?? 0) === $uid
            || (int)($invite['id_proc_admin'] ?? 0) === $uid
        ) {
            return true;
        }
        $resp = (string)($invite['resp_users'] ?? '');
        return $resp !== '' && strpos($resp, '#' . $uid . '#') !== false;
    }

    /**
     * Enabled staff with SUPERADMIN_ACCESS (directors) — always on the review queue.
     *
     * @return list<int>
     */
    public static function listDirectorUserIds(): array
    {
        if (!Database::tableExists('base_users')
            || !Database::tableExists('base_admin_statuses')
            || !Database::columnExists('base_admin_statuses', 'SUPERADMIN_ACCESS')
        ) {
            return [];
        }
        $st = Database::pdo()->query(
            'SELECT u.ID AS id
             FROM base_users u
             INNER JOIN base_admin_statuses s ON s.ID = u.ID_STATUS
             WHERE u.ENABLED > 0 AND IFNULL(s.SUPERADMIN_ACCESS, 0) > 0
             ORDER BY u.ID ASC'
        );
        $ids = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $id = (int)($row['id'] ?? 0);
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        return $ids;
    }

    /**
     * Build RESP_USERS tokens: executor, admin, then directors (unique).
     *
     * @param list<int> $extraIds
     */
    public static function buildRespUsers(int $operatorId, int $adminId, array $extraIds = []): string
    {
        $ids = [];
        foreach (array_merge([$operatorId, $adminId], $extraIds, self::listDirectorUserIds()) as $id) {
            $id = (int)$id;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        if ($ids === []) {
            return '';
        }
        $parts = [];
        foreach ($ids as $id) {
            $parts[] = '#' . $id . '#';
        }
        return implode(',', $parts);
    }

    /**
     * Merge extra user ids into an existing RESP_USERS string (keeps order, unique).
     *
     * @param list<int> $extraIds
     */
    public static function mergeRespUsers(string $respUsers, array $extraIds): string
    {
        $ids = [];
        if (preg_match_all('/#(\d+)#/', $respUsers, $m)) {
            foreach ($m[1] as $raw) {
                $id = (int)$raw;
                if ($id > 0) {
                    $ids[$id] = $id;
                }
            }
        }
        foreach ($extraIds as $id) {
            $id = (int)$id;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        if ($ids === []) {
            return '';
        }
        $parts = [];
        foreach ($ids as $id) {
            $parts[] = '#' . $id . '#';
        }
        return implode(',', $parts);
    }

    /**
     * Completed invites where $uid is responsible and has not marked viewed yet.
     *
     * @param array{limit?:int,offset?:int} $opts
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    public static function listUnviewedForUser(int $uid, array $opts = []): array
    {
        if ($uid < 1 || !Database::tableExists('base_poll_invites')) {
            return ['items' => [], 'total' => 0];
        }
        $pdo = Database::pdo();
        $token = '%#' . $uid . '#%';
        $hasProcStaff = Database::columnExists('base_poll_invites', 'ID_PROC_OPERATOR');
        $respSql = $hasProcStaff
            ? '(i.RESP_USERS LIKE ? OR i.ID_PROC_OPERATOR = ? OR i.ID_PROC_ADMIN = ?)'
            : 'i.RESP_USERS LIKE ?';
        $where = 'i.DT_COMPLETED > 0 AND ' . $respSql
            . " AND (i.RESP_USERS_VIEWED = '' OR i.RESP_USERS_VIEWED NOT LIKE ?)";
        $params = $hasProcStaff
            ? [$token, $uid, $uid, $token]
            : [$token, $token];

        $stc = $pdo->prepare("SELECT COUNT(*) FROM base_poll_invites i WHERE $where");
        $stc->execute($params);
        $total = (int)$stc->fetchColumn();

        $limit = max(0, (int)($opts['limit'] ?? 100));
        $offset = max(0, (int)($opts['offset'] ?? 0));
        $joinPoll = Database::tableExists('base_polls')
            ? 'LEFT JOIN base_polls p ON p.ID = i.ID_POLL'
            : '';
        $pollName = $joinPoll !== '' ? 'p.NAME AS poll_name' : "'' AS poll_name";
        $joinProc = Database::tableExists('base_procedures')
            ? 'LEFT JOIN base_procedures pr ON pr.ID = i.ID_PROC'
            : '';
        $joinGood = ($joinProc !== '' && Database::tableExists('base_products'))
            ? 'LEFT JOIN base_products g ON g.id = pr.ID_GOOD'
            : '';
        $procCols = $joinProc !== ''
            ? 'pr.DTSTART AS proc_dtstart, pr.DTEND AS proc_dtend,'
                . ($joinGood !== '' ? ' g.name AS proc_product_name,' : " '' AS proc_product_name,")
            : 'NULL AS proc_dtstart, NULL AS proc_dtend, \'\' AS proc_product_name,';
        $scoreCols = $hasProcStaff
            ? 'i.ID_PROC_OPERATOR AS id_proc_operator, i.ID_PROC_ADMIN AS id_proc_admin,
               i.SCORE_STAFF AS score_staff, i.SCORE_SERVICE AS score_service,'
            : '0 AS id_proc_operator, 0 AS id_proc_admin, NULL AS score_staff, NULL AS score_service,';

        $sql = "SELECT i.ID AS id, i.ID_POLL AS id_poll, i.ID_USER AS id_user, i.ID_PROC AS id_proc,
                       i.DT_CREATE AS dt_create, i.DT_COMPLETED AS dt_completed,
                       i.DATA_OPTS AS data_opts, i.DATA_TEXT AS data_text, i.LOG AS log,
                       i.RESP_USERS AS resp_users, i.RESP_USERS_VIEWED AS resp_users_viewed,
                       {$scoreCols}
                       {$procCols}
                       $pollName
                FROM base_poll_invites i
                $joinPoll
                $joinProc
                $joinGood
                WHERE $where
                ORDER BY i.DT_COMPLETED DESC, i.ID DESC";
        if ($limit > 0) {
            $sql .= ' LIMIT ' . $limit . ' OFFSET ' . $offset;
        }
        $st = $pdo->prepare($sql);
        $st->execute($params);
        return ['items' => $st->fetchAll(PDO::FETCH_ASSOC) ?: [], 'total' => $total];
    }

    public static function countUnviewedForUser(int $uid): int
    {
        if ($uid < 1 || !Database::tableExists('base_poll_invites')) {
            return 0;
        }
        $token = '%#' . $uid . '#%';
        $hasProcStaff = Database::columnExists('base_poll_invites', 'ID_PROC_OPERATOR');
        $respSql = $hasProcStaff
            ? '(RESP_USERS LIKE ? OR ID_PROC_OPERATOR = ? OR ID_PROC_ADMIN = ?)'
            : 'RESP_USERS LIKE ?';
        $sql = 'SELECT COUNT(*) FROM base_poll_invites WHERE DT_COMPLETED > 0 AND '
            . $respSql
            . " AND (RESP_USERS_VIEWED = '' OR RESP_USERS_VIEWED NOT LIKE ?)";
        $params = $hasProcStaff
            ? [$token, $uid, $uid, $token]
            : [$token, $token];
        $st = Database::pdo()->prepare($sql);
        $st->execute($params);
        return (int)$st->fetchColumn();
    }

    /**
     * Mark invites as viewed by responsible user (appends #uid# to RESP_USERS_VIEWED).
     *
     * @param list<int> $ids
     */
    public static function markViewedByUser(array $ids, int $uid): int
    {
        if ($uid < 1 || !Database::tableExists('base_poll_invites')) {
            return 0;
        }
        $token = '#' . $uid . '#';
        $done = 0;
        $pdo = Database::pdo();
        $st = $pdo->prepare(
            'SELECT ID AS id, RESP_USERS AS resp_users, RESP_USERS_VIEWED AS resp_users_viewed,
                    ' . (Database::columnExists('base_poll_invites', 'ID_PROC_OPERATOR')
                ? 'ID_PROC_OPERATOR AS id_proc_operator, ID_PROC_ADMIN AS id_proc_admin'
                : '0 AS id_proc_operator, 0 AS id_proc_admin') . '
             FROM base_poll_invites WHERE ID = ? LIMIT 1'
        );
        $upd = $pdo->prepare(
            'UPDATE base_poll_invites SET RESP_USERS_VIEWED = ? WHERE ID = ?'
        );
        foreach ($ids as $id) {
            $id = (int)$id;
            if ($id < 1) {
                continue;
            }
            $st->execute([$id]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row || !self::isResponsibleUser($row, $uid)) {
                continue;
            }
            $viewed = (string)($row['resp_users_viewed'] ?? '');
            if (self::isViewedByUser($viewed, $uid)) {
                continue;
            }
            $viewed = trim($viewed) === '' ? $token : (rtrim($viewed, ',') . ',' . $token);
            $upd->execute([$viewed, $id]);
            $done++;
        }
        return $done;
    }

    /**
     * Executor/admin + overall score + procedure context for invite card / list.
     *
     * Oral channel asks one overall rating; SCORE_STAFF/SERVICE stay denormalized copies.
     *
     * @param array<string,mixed> $invite
     * @param array<int,string> $staffNames
     * @return array{
     *   id_proc:int,
     *   proc_dtstart:int,
     *   proc_dtend:int,
     *   proc_product_name:string,
     *   asked_at:int,
     *   id_proc_operator:int,
     *   id_proc_admin:int,
     *   executor_name:string,
     *   admin_name:string,
     *   score:?int,
     *   score_staff:?int,
     *   score_service:?int,
     *   speech_record_ids:list<int>,
     *   has_scores:bool,
     *   has_staff:bool,
     *   has_proc:bool
     * }
     */
    public static function staffScoreMeta(array $invite, array $staffNames = []): array
    {
        $opId = max(0, (int)($invite['id_proc_operator'] ?? 0));
        $admId = max(0, (int)($invite['id_proc_admin'] ?? 0));
        if ($opId < 1 || $admId < 1) {
            $resp = (string)($invite['resp_users'] ?? '');
            if (preg_match_all('/#(\d+)#/', $resp, $m) && !empty($m[1])) {
                if ($opId < 1) {
                    $opId = (int)$m[1][0];
                }
                if ($admId < 1 && isset($m[1][1])) {
                    $admId = (int)$m[1][1];
                }
            }
        }

        $scoreStaff = null;
        $scoreService = null;
        if (isset($invite['score_staff']) && $invite['score_staff'] !== null && $invite['score_staff'] !== '') {
            $scoreStaff = max(0, (int)$invite['score_staff']);
            if ($scoreStaff < 1) {
                $scoreStaff = null;
            }
        }
        if (isset($invite['score_service']) && $invite['score_service'] !== null && $invite['score_service'] !== '') {
            $scoreService = max(0, (int)$invite['score_service']);
            if ($scoreService < 1) {
                $scoreService = null;
            }
        }
        if (($scoreStaff === null || $scoreService === null)
            && class_exists('PollSpeechScore', false)
            && class_exists('PollAnswersCodec', false)
        ) {
            $rawOpts = $invite['data_opts'] ?? null;
            $opts = is_array($rawOpts)
                ? $rawOpts
                : PollAnswersCodec::decode((string)$rawOpts);
            if (is_array($opts)) {
                $decoded = PollSpeechScore::fromDataOpts($opts);
                if ($scoreStaff === null && (int)$decoded['staff'] >= 1) {
                    $scoreStaff = (int)$decoded['staff'];
                }
                if ($scoreService === null && (int)$decoded['service'] >= 1) {
                    $scoreService = (int)$decoded['service'];
                }
            }
        }
        $score = $scoreStaff ?? $scoreService;

        $procId = max(0, (int)($invite['id_proc'] ?? 0));
        $procStart = max(0, (int)($invite['proc_dtstart'] ?? 0));
        $procEnd = max(0, (int)($invite['proc_dtend'] ?? 0));
        $productName = trim((string)($invite['proc_product_name'] ?? ''));
        if ($procId > 0 && ($procStart < 1 || $productName === '')
            && class_exists('ProceduresRepository', false)
            && Database::tableExists('base_procedures')
        ) {
            $proc = ProceduresRepository::find($procId);
            if ($proc !== null) {
                if ($procStart < 1) {
                    $procStart = max(0, (int)($proc['dtstart'] ?? 0));
                }
                if ($procEnd < 1) {
                    $procEnd = max(0, (int)($proc['dtend'] ?? 0));
                }
                if ($productName === '') {
                    $productName = trim((string)($proc['product_name'] ?? ''));
                }
                if ($opId < 1) {
                    $opId = max(0, (int)($proc['id_operator'] ?? 0));
                }
                if ($admId < 1) {
                    $admId = max(0, (int)($proc['id_admin'] ?? 0));
                }
            }
        }

        $label = static function (int $id) use ($staffNames): string {
            if ($id < 1) {
                return '';
            }
            return (string)($staffNames[$id] ?? ('#' . $id));
        };

        return [
            'id_proc' => $procId,
            'proc_dtstart' => $procStart,
            'proc_dtend' => $procEnd,
            'proc_product_name' => $productName,
            'asked_at' => max(0, (int)($invite['dt_create'] ?? 0)),
            'id_proc_operator' => $opId,
            'id_proc_admin' => $admId,
            'executor_name' => $label($opId),
            'admin_name' => $label($admId),
            'score' => $score,
            'score_staff' => $scoreStaff,
            'score_service' => $scoreService,
            'speech_record_ids' => self::speechRecordIdsFromLog((string)($invite['log'] ?? '')),
            'has_scores' => $score !== null,
            'has_staff' => $opId > 0 || $admId > 0,
            'has_proc' => $procId > 0,
        ];
    }

    /** @return array<string,mixed>|null */
    public static function find(int $id): ?array
    {
        if ($id < 1 || !Database::tableExists('base_poll_invites')) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT ID AS id, DT_CREATE AS dt_create, DT_AVAIL AS dt_avail, DT_EXPIRE AS dt_expire,
                    DT_STARTED AS dt_started, DT_COMPLETED AS dt_completed, DT_RECOMPLETED AS dt_recompleted,
                    ID_OPERATOR_CREATE AS id_operator_create, ID_OPERATOR_LINKED AS id_operator_linked,
                    ID_OPERATOR_UPDATE AS id_operator_update, DT_OPERATOR_UPDATE AS dt_operator_update,
                    ID_USER AS id_user, ID_EVENT AS id_event, ID_PROC AS id_proc, ID_POLL AS id_poll,
                    TEXT_ADMIN_TO_USER AS text_admin_to_user,
                    BONUS_AUTO AS bonus_auto, BONUS_VALUE AS bonus_value, BONUS_GIVEN AS bonus_given,
                    LOG AS log, DT_NEXTCALL AS dt_nextcall, STATUS AS status,
                    DATA_OPTS AS data_opts, DATA_TEXT AS data_text,
                    RESP_USERS AS resp_users, RESP_USERS_VIEWED AS resp_users_viewed,
                    CODE AS code, CODE_FRIEND AS code_friend,
                    IS_SPECIAL AS is_special, IS_SPECIAL_FRIEND AS is_special_friend, IS_RESULT AS is_result,
                    SIGN_REQ AS sign_req, ID_SUPERVISOR_SIGNED AS id_supervisor_signed,
                    DT_SUPERVISOR_SIGNED AS dt_supervisor_signed,
                    ID_ORDER_NEW AS id_order_new, ID_ORDER_FRIEND_NEW AS id_order_friend_new,
                    ID_GBOOK AS id_gbook'
                . (Database::columnExists('base_poll_invites', 'ID_PROC_OPERATOR')
                    ? ', ID_PROC_OPERATOR AS id_proc_operator, ID_PROC_ADMIN AS id_proc_admin,
                       SCORE_STAFF AS score_staff, SCORE_SERVICE AS score_service'
                    : ', 0 AS id_proc_operator, 0 AS id_proc_admin,
                       NULL AS score_staff, NULL AS score_service')
                . '
             FROM base_poll_invites WHERE ID = ? LIMIT 1'
        );
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public static function assertCanOpen(?array $invite): void
    {
        if (!$invite) {
            throw new InvalidArgumentException(t('poll_invites.err.not_found', ['id' => 0]));
        }
        $linked = (int)($invite['id_operator_linked'] ?? 0);
        if ($linked > 0 && $linked !== Auth::userId() && !Auth::capability('SUPERADMIN_ACCESS')) {
            throw new RuntimeException(t('poll_invites.err.linked_locked'));
        }
    }

    /** Default length matches the public /q/{code} token (short legacy codes are not served publicly). */
    public static function generateCode(int $len = PollPublic::CODE_LEN): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $max = strlen($alphabet) - 1;
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $code = '';
            for ($i = 0; $i < $len; $i++) {
                $code .= $alphabet[random_int(0, $max)];
            }
            $st = Database::pdo()->prepare('SELECT 1 FROM base_poll_invites WHERE CODE = ? LIMIT 1');
            $st->execute([$code]);
            if (!$st->fetchColumn()) {
                return $code;
            }
        }
        return strtoupper(bin2hex(random_bytes(4)));
    }

    /**
     * @param array<string,mixed> $post
     * @return array<string,mixed>
     */
    public static function dataFromPost(array $post, ?array $existing = null): array
    {
        $pollId = (int)($post['id_poll'] ?? ($existing['id_poll'] ?? 0));
        if ($pollId < 1) {
            throw new InvalidArgumentException(t('poll_invites.err.poll_required'));
        }
        $poll = PollsRepository::find($pollId);
        if (!$poll || (int)$poll['el_type'] !== PollsRepository::EL_POLL || (int)$poll['pid'] !== 0) {
            throw new InvalidArgumentException(t('poll_invites.err.poll_missing', ['id' => $pollId]));
        }

        $parseDt = static function (string $key) use ($post): int {
            $raw = trim((string)($post[$key] ?? ''));
            if ($raw === '') {
                return 0;
            }
            if (ctype_digit($raw)) {
                return (int)$raw;
            }
            $ts = strtotime($raw);
            return $ts !== false ? $ts : 0;
        };

        $flag = static function (string $key) use ($post): int {
            return !empty($post[$key]) ? 1 : 0;
        };

        $now = time();
        $dtAvail = $parseDt('dt_avail');
        if ($dtAvail < 1 && $existing === null) {
            $dtAvail = $now;
        }
        $dtExpire = $parseDt('dt_expire');
        if ($dtExpire < 1 && $existing === null) {
            $dtExpire = $now + 72 * 3600;
        }

        $bonusValue = (int)($post['bonus_value'] ?? 0);
        if ($existing === null && $bonusValue < 1) {
            $bonusValue = (int)$poll['bonus_default'];
        }

        return [
            'id_poll' => $pollId,
            'id_user' => max(0, (int)($post['id_user'] ?? 0)),
            'id_event' => max(0, (int)($post['id_event'] ?? 0)),
            'id_proc' => max(0, (int)($post['id_proc'] ?? 0)),
            'id_operator_linked' => max(0, (int)($post['id_operator_linked'] ?? 0)),
            'text_admin_to_user' => (string)($post['text_admin_to_user'] ?? ''),
            'dt_avail' => $dtAvail,
            'dt_expire' => $dtExpire,
            'dt_nextcall' => $parseDt('dt_nextcall'),
            'status' => max(0, (int)($post['status'] ?? 0)),
            'bonus_auto' => $flag('bonus_auto'),
            'bonus_value' => max(0, $bonusValue),
            'bonus_given' => max(0, (int)($post['bonus_given'] ?? ($existing['bonus_given'] ?? 0))),
            'sign_req' => $flag('sign_req'),
            'is_special' => $flag('is_special'),
            'is_special_friend' => $flag('is_special_friend'),
            'log' => (string)($post['log'] ?? ($existing['log'] ?? '')),
            'poll' => $poll,
        ];
    }

    /**
     * @param array<string,mixed> $data
     *   Optional overrides: code (incl. empty for oral), resp_users, is_result, source
     */
    public static function create(array $data): int
    {
        $pdo = Database::pdo();
        $code = array_key_exists('code', $data) ? (string)$data['code'] : self::generateCode();
        $respUsers = (string)($data['resp_users'] ?? '');
        $isResult = !empty($data['is_result']) ? 1 : 0;
        $source = (string)($data['source'] ?? 'staff');
        if ($source === '') {
            $source = 'staff';
        }
        $uid = Auth::userId();
        $now = time();
        $dtCreate = max(0, (int)($data['dt_create'] ?? 0));
        if ($dtCreate < 1) {
            $dtCreate = $now;
        }
        $log = $data['log'];
        if ($log === '') {
            $log = '[' . date('d.m.y H:i') . '][' . $uid . ']: created' . "\n";
        }
        $hasUsersViewed = Database::columnExists('base_poll_invites', 'USERS_VIEWED');
        $hasProcStaff = Database::columnExists('base_poll_invites', 'ID_PROC_OPERATOR');
        $cols = 'DT_CREATE, DT_AVAIL, DT_EXPIRE, DT_STARTED, DT_COMPLETED, DT_RECOMPLETED,
                ID_OPERATOR_CREATE, ID_OPERATOR_LINKED, ID_OPERATOR_UPDATE, DT_OPERATOR_UPDATE,
                ID_USER, ID_EVENT, ID_PROC, ID_POLL, TEXT_ADMIN_TO_USER,
                BONUS_AUTO, BONUS_VALUE, BONUS_GIVEN, LOG, DT_NEXTCALL, STATUS,
                DATA_OPTS, DATA_TEXT, RESP_USERS, RESP_USERS_VIEWED,
                CODE, CODE_FRIEND, IS_SPECIAL, IS_SPECIAL_FRIEND, IS_RESULT,
                SIGN_REQ, ID_SUPERVISOR_SIGNED, DT_SUPERVISOR_SIGNED,
                ID_ORDER_NEW, ID_ORDER_FRIEND_NEW, ID_GBOOK';
        $vals = '?,?,?,0,0,0,
                ?,?,0,0,
                ?,?,?,?,?,
                ?,?,?,?,?,?,
                ?,?,?,?,
                ?,?,?,?,?,
                ?,0,0,
                0,0,0';
        $params = [
            $dtCreate, $data['dt_avail'], $data['dt_expire'],
            $uid, $data['id_operator_linked'],
            $data['id_user'], $data['id_event'], $data['id_proc'], $data['id_poll'],
            $data['text_admin_to_user'],
            $data['bonus_auto'], $data['bonus_value'], $data['bonus_given'], $log,
            $data['dt_nextcall'], $data['status'],
            '{}', '{}', $respUsers, '',
            $code, '',
            $data['is_special'], $data['is_special_friend'], $isResult,
            $data['sign_req'],
        ];
        if ($hasProcStaff) {
            $cols .= ', ID_PROC_OPERATOR, ID_PROC_ADMIN, SCORE_STAFF, SCORE_SERVICE';
            $vals .= ', ?, ?, ?, ?';
            $params[] = max(0, (int)($data['id_proc_operator'] ?? 0));
            $params[] = max(0, (int)($data['id_proc_admin'] ?? 0));
            $scoreStaff = $data['score_staff'] ?? null;
            $scoreService = $data['score_service'] ?? null;
            $params[] = $scoreStaff === null || $scoreStaff === '' ? null : max(0, min(10, (int)$scoreStaff));
            $params[] = $scoreService === null || $scoreService === '' ? null : max(0, min(10, (int)$scoreService));
        }
        if ($hasUsersViewed) {
            $cols .= ', USERS_VIEWED';
            $vals .= ', ?';
            $params[] = '';
        }
        $st = $pdo->prepare("INSERT INTO base_poll_invites ($cols) VALUES ($vals)");
        $st->execute($params);
        $id = (int)$pdo->lastInsertId();
        EventBus::emit('poll_invites.created', [
            'invite_id' => $id,
            'poll_id' => $data['id_poll'],
            'client_id' => $data['id_user'],
            'code' => $code,
            'source' => $source,
            'id_proc' => (int)$data['id_proc'],
        ]);
        return $id;
    }

    /**
     * Any invite linked to procedure (oper dedupe: ID_PROC, not only [ORAL_ASKED]).
     *
     * @return array{id:int,id_poll:int,code:string,log:string}|null
     */
    public static function findMarkByProc(int $procId): ?array
    {
        if ($procId < 1 || !Database::tableExists('base_poll_invites')) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT ID AS id, ID_POLL AS id_poll, CODE AS code, LOG AS log
             FROM base_poll_invites WHERE ID_PROC = ? ORDER BY ID DESC LIMIT 1'
        );
        $st->execute([$procId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * @param list<int> $procIds
     * @return array<int,int> procId => inviteId
     */
    public static function idsMarkedByProc(array $procIds): array
    {
        $ids = [];
        foreach ($procIds as $id) {
            $id = (int)$id;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        if ($ids === [] || !Database::tableExists('base_poll_invites')) {
            return [];
        }
        $list = array_values($ids);
        $ph = implode(',', array_fill(0, count($list), '?'));
        $st = Database::pdo()->prepare(
            "SELECT ID_PROC AS id_proc, MAX(ID) AS id
             FROM base_poll_invites
             WHERE ID_PROC IN ($ph)
             GROUP BY ID_PROC"
        );
        $st->execute($list);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $out[(int)$row['id_proc']] = (int)$row['id'];
        }
        return $out;
    }

    /**
     * Oral marks for clients within a procedure day range (one invite per client per calendar day).
     * Key: "{userId}|{Y-m-d}" from procedure DTSTART.
     *
     * @param list<int> $userIds
     * @return array<string,int> clientDayKey => inviteId
     */
    public static function idsMarkedByClientDay(array $userIds, int $rangeStart, int $rangeEnd): array
    {
        $uids = [];
        foreach ($userIds as $id) {
            $id = (int)$id;
            if ($id > 0) {
                $uids[$id] = $id;
            }
        }
        if ($uids === []
            || $rangeEnd <= $rangeStart
            || !Database::tableExists('base_poll_invites')
            || !Database::tableExists('base_procedures')
        ) {
            return [];
        }
        $list = array_values($uids);
        $ph = implode(',', array_fill(0, count($list), '?'));
        $params = $list;
        $params[] = $rangeStart;
        $params[] = $rangeEnd;
        $st = Database::pdo()->prepare(
            "SELECT i.ID AS id, i.ID_USER AS id_user, p.DTSTART AS dtstart
             FROM base_poll_invites i
             INNER JOIN base_procedures p ON p.ID = i.ID_PROC
             WHERE i.ID_PROC > 0
               AND i.ID_USER IN ($ph)
               AND p.DTSTART >= ? AND p.DTSTART < ?
             ORDER BY i.ID ASC"
        );
        $st->execute($params);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $uid = (int)$row['id_user'];
            $day = date('Y-m-d', (int)$row['dtstart']);
            $key = $uid . '|' . $day;
            // Keep first (oldest) invite for the client-day.
            if (!isset($out[$key])) {
                $out[$key] = (int)$row['id'];
            }
        }
        return $out;
    }

    /**
     * Invite already marking this client on the calendar day of $dayStart (unix).
     *
     * @return array{id:int,id_poll:int,id_proc:int}|null
     */
    public static function findMarkByClientDay(int $userId, int $dayStart): ?array
    {
        if ($userId < 1 || $dayStart < 1
            || !Database::tableExists('base_poll_invites')
            || !Database::tableExists('base_procedures')
        ) {
            return null;
        }
        $day = (int)strtotime(date('Y-m-d', $dayStart) . ' 00:00:00');
        if ($day < 1) {
            return null;
        }
        $dayEnd = $day + 86400;
        $st = Database::pdo()->prepare(
            'SELECT i.ID AS id, i.ID_POLL AS id_poll, i.ID_PROC AS id_proc
             FROM base_poll_invites i
             INNER JOIN base_procedures p ON p.ID = i.ID_PROC
             WHERE i.ID_USER = ? AND i.ID_PROC > 0
               AND p.DTSTART >= ? AND p.DTSTART < ?
             ORDER BY i.ID ASC
             LIMIT 1'
        );
        $st->execute([$userId, $day, $dayEnd]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** Config oral_poll_id → first enabled IS_RESULT root poll → 0. */
    public static function resolveOralPollId(?int $pollId = null): int
    {
        if ($pollId !== null && $pollId > 0) {
            return $pollId;
        }
        // Prefer poll_speech oral poll when that module owns the calendar button.
        if (class_exists('PollSpeechConfig', false)) {
            $speechPoll = PollSpeechConfig::oralPollId();
            if ($speechPoll > 0) {
                return $speechPoll;
            }
        }
        $cfg = class_exists('PollInvitesConfig', false)
            ? PollInvitesConfig::oralPollId()
            : max(0, (int)Config::get('poll_invites', 'oral_poll_id', 0));
        if ($cfg > 0) {
            return $cfg;
        }
        if (!Database::tableExists('base_polls')
            || !Database::columnExists('base_polls', 'IS_RESULT')
        ) {
            return 0;
        }
        $st = Database::pdo()->query(
            'SELECT ID FROM base_polls
             WHERE PID = 0 AND ENABLED = 1 AND IS_RESULT = 1
             ORDER BY NUM ASC, ID ASC LIMIT 1'
        );
        $id = $st ? (int)$st->fetchColumn() : 0;
        return $id > 0 ? $id : 0;
    }

    /**
     * Oper poll_oral_asked: create invite with empty CODE + [ORAL_ASKED] log.
     *
     * @return array{ok:bool,id_invite:int,id_proc:int,id_poll:int,message:string,error:string,already:bool}
     */
    public static function markOralAsked(int $procId, ?int $pollId = null): array
    {
        $empty = [
            'ok' => false,
            'id_invite' => 0,
            'id_proc' => $procId,
            'id_poll' => 0,
            'message' => '',
            'error' => '',
            'already' => false,
        ];
        if ($procId < 1) {
            $empty['error'] = t('poll_invites.oral.err.proc_required');
            return $empty;
        }
        if (!Database::tableExists('base_poll_invites')) {
            $empty['error'] = t('poll_invites.oral.err.table');
            return $empty;
        }
        if (!class_exists('ProceduresRepository', false) || !Database::tableExists('base_procedures')) {
            $empty['error'] = t('poll_invites.oral.err.proc_module');
            return $empty;
        }

        $existing = self::findMarkByProc($procId);
        if ($existing !== null) {
            return [
                'ok' => true,
                'id_invite' => (int)$existing['id'],
                'id_proc' => $procId,
                'id_poll' => (int)$existing['id_poll'],
                'message' => t('poll_invites.oral.already', ['id' => (int)$existing['id']]),
                'error' => '',
                'already' => true,
            ];
        }

        $proc = ProceduresRepository::find($procId);
        if ($proc === null) {
            $empty['error'] = t('poll_invites.oral.err.proc_not_found', ['id' => $procId]);
            return $empty;
        }
        if ((float)($proc['summ'] ?? 0) <= 0) {
            $empty['error'] = t('poll_invites.oral.err.not_paid');
            return $empty;
        }
        $userId = (int)($proc['id_user'] ?? 0);
        if ($userId < 1) {
            $empty['error'] = t('poll_invites.oral.err.no_client');
            return $empty;
        }
        // One oral mark per client per calendar day of the procedure.
        $dayExisting = self::findMarkByClientDay($userId, (int)($proc['dtstart'] ?? 0));
        if ($dayExisting !== null) {
            return [
                'ok' => true,
                'id_invite' => (int)$dayExisting['id'],
                'id_proc' => $procId,
                'id_poll' => (int)$dayExisting['id_poll'],
                'message' => t('poll_invites.oral.already_client_day', ['id' => (int)$dayExisting['id']]),
                'error' => '',
                'already' => true,
            ];
        }
        if (Database::tableExists('base_clients')
            && Database::columnExists('base_clients', 'ANONYMOUS')
        ) {
            $stAnon = Database::pdo()->prepare(
                'SELECT ANONYMOUS FROM base_clients WHERE id = ? LIMIT 1'
            );
            $stAnon->execute([$userId]);
            if ((int)$stAnon->fetchColumn() > 0) {
                $empty['error'] = t('poll_invites.oral.err.anonymous');
                return $empty;
            }
        }

        $resolvedPollId = self::resolveOralPollId($pollId);
        if ($resolvedPollId < 1) {
            $empty['error'] = t('poll_invites.oral.err.no_poll');
            return $empty;
        }
        $poll = class_exists('PollsRepository', false)
            ? PollsRepository::find($resolvedPollId)
            : null;
        if ($poll === null || (int)($poll['pid'] ?? 0) !== 0) {
            $empty['error'] = t('poll_invites.err.poll_missing', ['id' => $resolvedPollId]);
            return $empty;
        }

        $dtStart = (int)($proc['dtstart'] ?? 0);
        $dtEnd = (int)($proc['dtend'] ?? 0);
        if ($dtEnd < 1) {
            $dtEnd = time();
        }
        if ($dtStart < 1) {
            $dtStart = $dtEnd;
        }
        $idEventParent = (int)($proc['id_event_parent'] ?? 0);
        $idEvent = $idEventParent > 0 ? $idEventParent : $procId;

        $opId = (int)($proc['id_operator'] ?? 0);
        $admId = (int)($proc['id_admin'] ?? 0);
        $respUsers = self::buildRespUsers($opId, $admId);

        $uid = Auth::userId();
        $pollName = (string)($poll['name'] ?? '');
        $log = '[' . date('d.m.y H:i') . '][' . $uid . ']: [ORAL_ASKED] '
            . t('poll_invites.oral.log', ['proc' => $procId, 'poll' => $pollName]) . "\n";

        $availTs = (int)mktime(0, 0, 1, (int)date('n', $dtStart), (int)date('j', $dtStart), (int)date('Y', $dtStart));
        $expireTs = (int)mktime(23, 59, 59, (int)date('n', $dtEnd), (int)date('j', $dtEnd), (int)date('Y', $dtEnd));

        $inviteId = self::create([
            'dt_avail' => $availTs,
            'dt_expire' => $expireTs,
            'id_operator_linked' => $uid > 0 ? $uid : $opId,
            'id_user' => $userId,
            'id_event' => $idEvent,
            'id_proc' => $procId,
            'id_poll' => $resolvedPollId,
            'text_admin_to_user' => '',
            'bonus_auto' => !empty($poll['bonus_auto']) ? 1 : 0,
            'bonus_value' => max(0, (int)($poll['bonus_default'] ?? 0)),
            'bonus_given' => 0,
            'log' => $log,
            'dt_nextcall' => 0,
            'status' => 0,
            'is_special' => !empty($poll['is_special']) ? 1 : 0,
            'is_special_friend' => !empty($poll['is_special_friend']) ? 1 : 0,
            'sign_req' => 0,
            'code' => '',
            'resp_users' => $respUsers,
            'is_result' => !empty($poll['is_result']) ? 1 : 0,
            'source' => 'oral_asked',
            'id_proc_operator' => $opId,
            'id_proc_admin' => $admId,
        ]);

        return [
            'ok' => true,
            'id_invite' => $inviteId,
            'id_proc' => $procId,
            'id_poll' => $resolvedPollId,
            'message' => t('poll_invites.oral.created', [
                'id' => $inviteId,
                'proc' => $procId,
                'client' => $userId,
            ]),
            'error' => '',
            'already' => false,
        ];
    }

    /** @param array<string,mixed> $data */
    public static function update(int $id, array $data): void
    {
        if ($id < 1) {
            throw new InvalidArgumentException('Invalid invite id');
        }
        $uid = Auth::userId();
        $st = Database::pdo()->prepare(
            'UPDATE base_poll_invites SET
                DT_AVAIL = ?, DT_EXPIRE = ?, ID_OPERATOR_LINKED = ?,
                ID_USER = ?, ID_EVENT = ?, ID_PROC = ?, ID_POLL = ?,
                TEXT_ADMIN_TO_USER = ?, BONUS_AUTO = ?, BONUS_VALUE = ?, BONUS_GIVEN = ?,
                LOG = ?, DT_NEXTCALL = ?, STATUS = ?,
                IS_SPECIAL = ?, IS_SPECIAL_FRIEND = ?, SIGN_REQ = ?,
                ID_OPERATOR_UPDATE = ?, DT_OPERATOR_UPDATE = ?
             WHERE ID = ?'
        );
        $st->execute([
            $data['dt_avail'], $data['dt_expire'], $data['id_operator_linked'],
            $data['id_user'], $data['id_event'], $data['id_proc'], $data['id_poll'],
            $data['text_admin_to_user'], $data['bonus_auto'], $data['bonus_value'], $data['bonus_given'],
            $data['log'], $data['dt_nextcall'], $data['status'],
            $data['is_special'], $data['is_special_friend'], $data['sign_req'],
            $uid, time(), $id,
        ]);
    }

    /**
     * @param array<int|string,mixed> $dataOpts
     * @param array<int|string,string> $dataText
     */
    public static function saveAnswers(
        int $id,
        array $dataOpts,
        array $dataText,
        bool $complete,
        bool $needsSign,
        string $source = 'staff'
    ): void {
        $invite = self::find($id);
        if (!$invite) {
            throw new InvalidArgumentException(t('poll_invites.err.not_found', ['id' => $id]));
        }
        self::assertCanOpen($invite);

        $uid = Auth::userId();
        $now = time();
        $dtStarted = (int)$invite['dt_started'];
        if ($dtStarted < 1) {
            $dtStarted = $now;
        }
        $dtCompleted = (int)$invite['dt_completed'];
        $dtRecompleted = (int)$invite['dt_recompleted'];
        $signReq = (int)$invite['sign_req'];
        if ($needsSign) {
            $signReq = 1;
        }

        if ($complete) {
            if ($dtCompleted > 0) {
                $dtRecompleted = $now;
            } else {
                $dtCompleted = $now;
            }
        }

        $optsEnc = PollAnswersCodec::encode($dataOpts);
        $textEnc = PollAnswersCodec::encode($dataText);
        $log = (string)$invite['log'] . '[' . date('d.m.y H:i') . '][' . $uid . ']: answers saved'
            . ($complete ? ' + complete' : '') . "\n";

        $st = Database::pdo()->prepare(
            'UPDATE base_poll_invites SET
                DATA_OPTS = ?, DATA_TEXT = ?, DT_STARTED = ?, DT_COMPLETED = ?, DT_RECOMPLETED = ?,
                SIGN_REQ = ?, LOG = ?, ID_OPERATOR_UPDATE = ?, DT_OPERATOR_UPDATE = ?
             WHERE ID = ?'
        );
        $st->execute([
            $optsEnc, $textEnc, $dtStarted, $dtCompleted, $dtRecompleted,
            $signReq, $log, $uid, $now, $id,
        ]);

        EventBus::emit('poll_invites.answer.saved', [
            'invite_id' => $id,
            'poll_id' => (int)$invite['id_poll'],
            'client_id' => (int)$invite['id_user'],
            'code' => (string)$invite['code'],
            'data_opts' => $dataOpts,
            'source' => $source,
            'complete' => $complete,
        ]);

        if ($complete && ((int)$invite['dt_completed'] < 1 || $dtRecompleted === $now)) {
            EventBus::emit('poll_invites.completed', [
                'invite_id' => $id,
                'poll_id' => (int)$invite['id_poll'],
                'client_id' => (int)$invite['id_user'],
                'code' => (string)$invite['code'],
                'data_opts' => $dataOpts,
                'bonus_auto' => (int)$invite['bonus_auto'],
                'bonus_value' => (int)$invite['bonus_value'],
                'source' => $source,
            ]);
        }
    }

    /**
     * Channel fill (speech / bots) without interactive Auth / assertCanOpen.
     *
     * @param array<int|string,mixed> $dataOpts
     * @param array<int|string,string> $dataText
     */
    public static function saveAnswersFromChannel(
        int $id,
        array $dataOpts,
        array $dataText,
        bool $complete,
        string $source,
        string $logNote = ''
    ): void {
        $invite = self::find($id);
        if (!$invite) {
            throw new InvalidArgumentException(t('poll_invites.err.not_found', ['id' => $id]));
        }

        $uid = Auth::check() ? Auth::userId() : 0;
        $now = time();
        $dtStarted = (int)$invite['dt_started'];
        if ($dtStarted < 1) {
            $dtStarted = $now;
        }
        $dtCompleted = (int)$invite['dt_completed'];
        $dtRecompleted = (int)$invite['dt_recompleted'];
        if ($complete) {
            if ($dtCompleted > 0) {
                $dtRecompleted = $now;
            } else {
                $dtCompleted = $now;
            }
        }

        $optsEnc = PollAnswersCodec::encode($dataOpts);
        $textEnc = PollAnswersCodec::encode($dataText);
        $note = trim($logNote);
        $log = (string)$invite['log'] . '[' . date('d.m.y H:i') . '][' . $uid . ']: '
            . ($note !== '' ? $note : ('answers saved via ' . $source))
            . ($complete ? ' + complete' : '') . "\n";

        $meta = self::resolveProcStaffAndScores($invite, $dataOpts);
        // Fresh completion → review queue: directors + staff, clear viewed marks.
        $respUsers = (string)$meta['resp_users'];
        $viewedSql = '';
        $viewedParam = null;
        if ($complete) {
            $respUsers = self::mergeRespUsers($respUsers, self::listDirectorUserIds());
            $viewedSql = ', RESP_USERS_VIEWED = ?';
            $viewedParam = '';
        }
        $hasProcStaff = Database::columnExists('base_poll_invites', 'ID_PROC_OPERATOR');
        if ($hasProcStaff) {
            $st = Database::pdo()->prepare(
                'UPDATE base_poll_invites SET
                    DATA_OPTS = ?, DATA_TEXT = ?, DT_STARTED = ?, DT_COMPLETED = ?, DT_RECOMPLETED = ?,
                    LOG = ?, ID_OPERATOR_UPDATE = ?, DT_OPERATOR_UPDATE = ?,
                    ID_PROC_OPERATOR = ?, ID_PROC_ADMIN = ?, SCORE_STAFF = ?, SCORE_SERVICE = ?,
                    RESP_USERS = ?' . $viewedSql . '
                 WHERE ID = ?'
            );
            $params = [
                $optsEnc, $textEnc, $dtStarted, $dtCompleted, $dtRecompleted,
                $log, $uid, $now,
                $meta['id_proc_operator'], $meta['id_proc_admin'],
                $meta['score_staff'], $meta['score_service'],
                $respUsers,
            ];
            if ($viewedParam !== null) {
                $params[] = $viewedParam;
            }
            $params[] = $id;
            $st->execute($params);
        } else {
            $st = Database::pdo()->prepare(
                'UPDATE base_poll_invites SET
                    DATA_OPTS = ?, DATA_TEXT = ?, DT_STARTED = ?, DT_COMPLETED = ?, DT_RECOMPLETED = ?,
                    LOG = ?, ID_OPERATOR_UPDATE = ?, DT_OPERATOR_UPDATE = ?,
                    RESP_USERS = ?' . $viewedSql . '
                 WHERE ID = ?'
            );
            $params = [
                $optsEnc, $textEnc, $dtStarted, $dtCompleted, $dtRecompleted,
                $log, $uid, $now, $respUsers,
            ];
            if ($viewedParam !== null) {
                $params[] = $viewedParam;
            }
            $params[] = $id;
            $st->execute($params);
        }

        EventBus::emit('poll_invites.answer.saved', [
            'invite_id' => $id,
            'poll_id' => (int)$invite['id_poll'],
            'client_id' => (int)$invite['id_user'],
            'code' => (string)$invite['code'],
            'data_opts' => $dataOpts,
            'source' => $source,
            'complete' => $complete,
        ]);

        if ($complete && ((int)$invite['dt_completed'] < 1 || $dtRecompleted === $now)) {
            EventBus::emit('poll_invites.completed', [
                'invite_id' => $id,
                'poll_id' => (int)$invite['id_poll'],
                'client_id' => (int)$invite['id_user'],
                'code' => (string)$invite['code'],
                'data_opts' => $dataOpts,
                'bonus_auto' => (int)$invite['bonus_auto'],
                'bonus_value' => (int)$invite['bonus_value'],
                'source' => $source,
            ]);
        }
    }

    /**
     * Resolve executor/admin from the linked procedure and numeric scores from DATA_OPTS.
     *
     * @param array<string,mixed> $invite
     * @param array<int|string,mixed> $dataOpts
     * @return array{
     *   id_proc_operator:int,
     *   id_proc_admin:int,
     *   score_staff:?int,
     *   score_service:?int,
     *   resp_users:string
     * }
     */
    public static function resolveProcStaffAndScores(array $invite, array $dataOpts): array
    {
        $opId = max(0, (int)($invite['id_proc_operator'] ?? 0));
        $admId = max(0, (int)($invite['id_proc_admin'] ?? 0));
        $procId = max(0, (int)($invite['id_proc'] ?? 0));
        if ($procId > 0 && class_exists('ProceduresRepository', false)
            && Database::tableExists('base_procedures')
        ) {
            $proc = ProceduresRepository::find($procId);
            if ($proc !== null) {
                $opId = max(0, (int)($proc['id_operator'] ?? 0));
                $admId = max(0, (int)($proc['id_admin'] ?? 0));
            }
        }
        if ($opId < 1 || $admId < 1) {
            $resp = (string)($invite['resp_users'] ?? '');
            if (preg_match_all('/#(\d+)#/', $resp, $m) && !empty($m[1])) {
                if ($opId < 1 && isset($m[1][0])) {
                    $opId = (int)$m[1][0];
                }
                if ($admId < 1 && isset($m[1][1])) {
                    $admId = (int)$m[1][1];
                } elseif ($admId < 1 && $opId > 0) {
                    $admId = $opId;
                }
            }
        }

        $scoreStaff = null;
        $scoreService = null;
        if (class_exists('PollSpeechScore', false)) {
            $decoded = PollSpeechScore::fromDataOpts($dataOpts);
            if ((int)$decoded['staff'] >= 1) {
                $scoreStaff = (int)$decoded['staff'];
            }
            if ((int)$decoded['service'] >= 1) {
                $scoreService = (int)$decoded['service'];
            }
        }

        $respUsers = self::buildRespUsers($opId, $admId);
        if ($respUsers === '') {
            $respUsers = self::mergeRespUsers((string)($invite['resp_users'] ?? ''), self::listDirectorUserIds());
        }

        return [
            'id_proc_operator' => $opId,
            'id_proc_admin' => $admId,
            'score_staff' => $scoreStaff,
            'score_service' => $scoreService,
            'resp_users' => $respUsers,
        ];
    }

    /**
     * Ensure completed invites are on the unviewed queue for staff + directors
     * (clear RESP_USERS_VIEWED, merge director ids into RESP_USERS).
     *
     * @param list<int> $ids
     */
    public static function reopenForReview(array $ids): int
    {
        if (!Database::tableExists('base_poll_invites')) {
            return 0;
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static function (int $id): bool {
            return $id > 0;
        })));
        if ($ids === []) {
            return 0;
        }
        $directors = self::listDirectorUserIds();
        $pdo = Database::pdo();
        $st = $pdo->prepare(
            'SELECT ID AS id, RESP_USERS AS resp_users, DT_COMPLETED AS dt_completed
             FROM base_poll_invites WHERE ID = ? LIMIT 1'
        );
        $upd = $pdo->prepare(
            'UPDATE base_poll_invites SET RESP_USERS = ?, RESP_USERS_VIEWED = \'\' WHERE ID = ?'
        );
        $done = 0;
        foreach ($ids as $id) {
            $st->execute([$id]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row || (int)($row['dt_completed'] ?? 0) < 1) {
                continue;
            }
            $resp = self::mergeRespUsers((string)($row['resp_users'] ?? ''), $directors);
            $upd->execute([$resp, $id]);
            $done++;
        }
        return $done;
    }

    /**
     * Merge free-text evidence (e.g. speech rating snippet) without changing DATA_OPTS.
     *
     * @param array<int|string,string> $dataText
     */
    public static function mergeDataText(int $id, array $dataText, string $logNote = ''): void
    {
        $invite = self::find($id);
        if (!$invite) {
            throw new InvalidArgumentException(t('poll_invites.err.not_found', ['id' => $id]));
        }
        $existing = PollAnswersCodec::decode((string)($invite['data_text'] ?? ''));
        if (!is_array($existing)) {
            $existing = [];
        }
        foreach ($dataText as $k => $v) {
            $text = trim((string)$v);
            if ($text === '') {
                continue;
            }
            $existing[(string)$k] = mb_substr($text, 0, 500);
        }
        $uid = Auth::check() ? Auth::userId() : 0;
        $note = trim($logNote);
        $log = (string)$invite['log'];
        if ($note !== '') {
            $log .= '[' . date('d.m.y H:i') . '][' . $uid . ']: ' . $note . "\n";
        }
        $st = Database::pdo()->prepare(
            'UPDATE base_poll_invites SET DATA_TEXT = ?, LOG = ?, ID_OPERATOR_UPDATE = ?, DT_OPERATOR_UPDATE = ? WHERE ID = ?'
        );
        $st->execute([
            PollAnswersCodec::encode($existing),
            $log,
            $uid,
            time(),
            $id,
        ]);
    }

    public static function signSupervisor(int $id): void
    {
        if (!Auth::capability('SUPERADMIN_ACCESS')) {
            return;
        }
        $st = Database::pdo()->prepare(
            'UPDATE base_poll_invites SET ID_SUPERVISOR_SIGNED = ?, DT_SUPERVISOR_SIGNED = ? WHERE ID = ?'
        );
        $st->execute([Auth::userId(), time(), $id]);
    }

    /**
     * Never started / never completed / empty answers (created stub only).
     */
    public static function unfilledWhereSql(string $alias = ''): string
    {
        $p = $alias !== '' ? $alias . '.' : '';
        $emptyOpts = static function (string $col) use ($p): string {
            return '(' . $p . $col . " = '' OR " . $p . $col . " = '{}' OR "
                . $p . $col . " = '[]' OR " . $p . $col . " = 'a:0:{}')";
        };
        $sql = $p . 'DT_COMPLETED = 0 AND ' . $p . 'DT_STARTED = 0'
            . ' AND ' . $emptyOpts('DATA_OPTS')
            . ' AND ' . $emptyOpts('DATA_TEXT');
        if (Database::columnExists('base_poll_invites', 'SCORE_STAFF')) {
            $sql .= ' AND IFNULL(' . $p . 'SCORE_STAFF, 0) = 0'
                . ' AND IFNULL(' . $p . 'SCORE_SERVICE, 0) = 0';
        }
        return $sql;
    }

    /**
     * @param array<string,mixed> $row find()/list row (lowercase keys) or raw DB row
     */
    public static function isUnfilledInvite(array $row): bool
    {
        $completed = (int)($row['dt_completed'] ?? $row['DT_COMPLETED'] ?? 0);
        $started = (int)($row['dt_started'] ?? $row['DT_STARTED'] ?? 0);
        if ($completed > 0 || $started > 0) {
            return false;
        }
        $scoreStaff = (int)($row['score_staff'] ?? $row['SCORE_STAFF'] ?? 0);
        $scoreService = (int)($row['score_service'] ?? $row['SCORE_SERVICE'] ?? 0);
        if ($scoreStaff > 0 || $scoreService > 0) {
            return false;
        }
        $opts = PollAnswersCodec::decode((string)($row['data_opts'] ?? $row['DATA_OPTS'] ?? ''));
        $text = PollAnswersCodec::decode((string)($row['data_text'] ?? $row['DATA_TEXT'] ?? ''));
        return $opts === [] && $text === [];
    }

    /**
     * @param array<string,mixed> $filters List filters (q, id_poll, progress, …)
     */
    public static function countUnfilledMatching(array $filters = []): int
    {
        if (!Database::tableExists('base_poll_invites')) {
            return 0;
        }
        $filters['user_id'] = (int)($filters['user_id'] ?? Auth::userId());
        $lw = self::listWhere($filters);
        $sql = 'SELECT COUNT(*) FROM base_poll_invites i WHERE (' . $lw['sql'] . ')'
            . ' AND (' . self::unfilledWhereSql('i') . ')';
        $st = Database::pdo()->prepare($sql);
        $st->execute($lw['params']);
        return (int)$st->fetchColumn();
    }

    /** @deprecated use countUnfilledMatching([]) */
    public static function countUnfilled(): int
    {
        return self::countUnfilledMatching([]);
    }

    /**
     * @param list<int> $ids
     */
    public static function deleteByIds(array $ids): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static function (int $id): bool {
            return $id > 0;
        })));
        if ($ids === [] || !Database::tableExists('base_poll_invites')) {
            return 0;
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $st = Database::pdo()->prepare("DELETE FROM base_poll_invites WHERE ID IN ($placeholders)");
        $st->execute($ids);
        return $st->rowCount();
    }

    /**
     * Delete only invites that are still empty stubs. Filled / started rows are skipped.
     * Optional $filters further restricts to the current list scope.
     *
     * @param list<int> $ids
     * @param array<string,mixed> $filters
     * @return array{done:int,skipped:list<array{id:int,reason:string}>}
     */
    public static function deleteUnfilledByIds(array $ids, array $filters = []): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static function (int $id): bool {
            return $id > 0;
        })));
        if ($ids === [] || !Database::tableExists('base_poll_invites')) {
            return ['done' => 0, 'skipped' => []];
        }

        $pdo = Database::pdo();
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $scoreCols = Database::columnExists('base_poll_invites', 'SCORE_STAFF')
            ? ', i.SCORE_STAFF AS score_staff, i.SCORE_SERVICE AS score_service'
            : ', 0 AS score_staff, 0 AS score_service';
        $scopeSql = '';
        $scopeParams = [];
        if (self::hasListScope($filters)) {
            $filters['user_id'] = (int)($filters['user_id'] ?? Auth::userId());
            $lw = self::listWhere($filters);
            $scopeSql = ' AND (' . $lw['sql'] . ')';
            $scopeParams = $lw['params'];
        }
        $st = $pdo->prepare(
            "SELECT i.ID AS id, i.DT_STARTED AS dt_started, i.DT_COMPLETED AS dt_completed,
                    i.DATA_OPTS AS data_opts, i.DATA_TEXT AS data_text
                    {$scoreCols}
             FROM base_poll_invites i
             WHERE i.ID IN ($placeholders){$scopeSql}"
        );
        $st->execute(array_merge($ids, $scopeParams));
        $byId = [];
        while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            $byId[(int)$row['id']] = $row;
        }

        $allowed = [];
        $skipped = [];
        $reason = t('poll_invites.bulk.not_unfilled');
        $outOfScope = t('poll_invites.bulk.out_of_filter');
        foreach ($ids as $id) {
            if (!isset($byId[$id])) {
                $skipped[] = [
                    'id' => $id,
                    'reason' => self::hasListScope($filters)
                        ? $outOfScope
                        : t('poll_invites.err.not_found', ['id' => $id]),
                ];
                continue;
            }
            if (!self::isUnfilledInvite($byId[$id])) {
                $skipped[] = ['id' => $id, 'reason' => $reason];
                continue;
            }
            $allowed[] = $id;
        }
        if ($allowed === []) {
            return ['done' => 0, 'skipped' => $skipped];
        }

        // Second guard in SQL so a concurrent fill cannot be wiped.
        $ph = implode(',', array_fill(0, count($allowed), '?'));
        $del = $pdo->prepare(
            'DELETE i FROM base_poll_invites i WHERE i.ID IN (' . $ph . ')'
            . ' AND (' . self::unfilledWhereSql('i') . ')' . $scopeSql
        );
        $del->execute(array_merge($allowed, $scopeParams));
        $done = $del->rowCount();
        if ($done < count($allowed)) {
            // Race: some rows filled between SELECT and DELETE.
            foreach ($allowed as $id) {
                $chk = $pdo->prepare('SELECT 1 FROM base_poll_invites WHERE ID = ? LIMIT 1');
                $chk->execute([$id]);
                if ($chk->fetchColumn()) {
                    $skipped[] = ['id' => $id, 'reason' => $reason];
                }
            }
        }
        return ['done' => $done, 'skipped' => $skipped];
    }

    /**
     * Delete unfilled stubs that match the current list filters (chunked).
     *
     * @param array<string,mixed> $filters
     */
    /**
     * One DELETE crumb for LongJob ticks. Returns deleted row count (0 = done).
     *
     * @param array<string,mixed> $filters
     */
    public static function deleteUnfilledMatchingChunk(array $filters, int $chunkSize = 500): int
    {
        if (!Database::tableExists('base_poll_invites')) {
            return 0;
        }
        $filters['user_id'] = (int)($filters['user_id'] ?? Auth::userId());
        $lw = self::listWhere($filters);
        $chunkSize = max(50, min(2000, $chunkSize));
        $pdo = Database::pdo();
        $where = '(' . $lw['sql'] . ') AND (' . self::unfilledWhereSql('i') . ')';
        // MySQL: DELETE with alias + LIMIT needs subquery or multi-table form.
        $st = $pdo->prepare(
            "DELETE FROM base_poll_invites WHERE ID IN (
                SELECT id FROM (
                    SELECT i.ID AS id FROM base_poll_invites i
                    WHERE {$where}
                    LIMIT {$chunkSize}
                ) t
            )"
        );
        $st->execute($lw['params']);
        return $st->rowCount();
    }

    public static function deleteUnfilledMatching(array $filters, int $chunkSize = 2000): int
    {
        if (!Database::tableExists('base_poll_invites')) {
            return 0;
        }
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        $chunkSize = max(100, min(5000, $chunkSize));
        $done = 0;
        do {
            $n = self::deleteUnfilledMatchingChunk($filters, $chunkSize);
            $done += $n;
        } while ($n >= $chunkSize);
        return $done;
    }

    /**
     * @deprecated use deleteUnfilledMatching([])
     */
    public static function deleteAllUnfilled(int $chunkSize = 2000): int
    {
        return self::deleteUnfilledMatching([], $chunkSize);
    }

    /**
     * Open invites predicate shared by notices + list (progress=open).
     * Non-super: only ID_OPERATOR_LINKED = me (unassigned = SUPERADMIN).
     *
     * @return array{sql:string,params:list<mixed>}
     */
    public static function openWhereSql(string $alias = '', int $uid = 0): array
    {
        $p = $alias !== '' ? $alias . '.' : '';
        $sql = $p . 'DT_COMPLETED = 0 AND ' . $p . 'STATUS != 2';
        $params = [];
        if (!Auth::capability('SUPERADMIN_ACCESS')) {
            $sql .= ' AND ' . $p . 'ID_OPERATOR_LINKED = ?';
            $params[] = $uid > 0 ? $uid : Auth::userId();
        }
        return ['sql' => $sql, 'params' => $params];
    }

    /**
     * Linked-to-me scope for non-super notices that are not "open" (e.g. nextcall).
     *
     * @return array{sql:string,params:list<mixed>}
     */
    public static function linkedWhereSql(string $alias = '', int $uid = 0): array
    {
        $p = $alias !== '' ? $alias . '.' : '';
        if (Auth::capability('SUPERADMIN_ACCESS')) {
            return ['sql' => '1=1', 'params' => []];
        }
        return [
            'sql' => $p . 'ID_OPERATOR_LINKED = ?',
            'params' => [$uid > 0 ? $uid : Auth::userId()],
        ];
    }

    /**
     * @return list<array{short:string,href:string,title:string,tone:string}>
     */
    public static function noticesForUser(int $uid): array
    {
        if ($uid < 1 || !Auth::can('poll_invites.view') || !Database::tableExists('base_poll_invites')) {
            return [];
        }
        $out = [];
        $pdo = Database::pdo();
        $endOfDay = mktime(23, 59, 59) ?: time();

        // Badges always = linked-to-me (oper parity). SUPERADMIN list can still browse all.
        $mineOpen = 'DT_COMPLETED = 0 AND STATUS != 2 AND ID_OPERATOR_LINKED = ?';
        $st = $pdo->prepare('SELECT COUNT(*) FROM base_poll_invites WHERE ' . $mineOpen);
        $st->execute([$uid]);
        $openN = (int)$st->fetchColumn();
        if ($openN > 0) {
            $out[] = [
                'short' => t('poll_invites.notice.open_short', ['n' => $openN]),
                'href' => '/poll-invites?progress=open',
                'title' => t('poll_invites.notice.open_title', ['n' => $openN]),
                'tone' => 'warn',
            ];
        }

        $unviewedN = self::countUnviewedForUser($uid);
        if ($unviewedN > 0) {
            $out[] = [
                'short' => t('poll_invites.notice.unviewed_short', ['n' => $unviewedN]),
                'href' => '/poll-invites?progress=unviewed',
                'title' => t('poll_invites.notice.unviewed_title', ['n' => $unviewedN]),
                'tone' => 'warn',
            ];
        }

        $st = $pdo->prepare(
            'SELECT COUNT(*) FROM base_poll_invites
             WHERE STATUS = 2 AND DT_NEXTCALL > 0 AND DT_NEXTCALL <= ?
               AND ID_OPERATOR_LINKED = ?'
        );
        $st->execute([$endOfDay, $uid]);
        $next = (int)$st->fetchColumn();
        if ($next > 0) {
            $out[] = [
                'short' => t('poll_invites.notice.nextcall_short', ['n' => $next]),
                'href' => '/poll-invites?progress=open',
                'title' => t('poll_invites.notice.nextcall_title', ['n' => $next]),
                'tone' => 'info',
            ];
        }

        if (Auth::capability('SUPERADMIN_ACCESS')) {
            $st = $pdo->query(
                'SELECT COUNT(*) FROM base_poll_invites
                 WHERE DT_COMPLETED > 0 AND SIGN_REQ = 1 AND ID_SUPERVISOR_SIGNED = 0'
            );
            $sign = (int)$st->fetchColumn();
            if ($sign > 0) {
                $out[] = [
                    'short' => t('poll_invites.notice.sign_short', ['n' => $sign]),
                    'href' => '/poll-invites?progress=done',
                    'title' => t('poll_invites.notice.sign_title', ['n' => $sign]),
                    'tone' => 'warn',
                ];
            }
        }

        // Per-tray poll codes — linked-to-me only (same as open chip)
        if (class_exists('PollsRepository', false)) {
            foreach (PollsRepository::trayPolls() as $poll) {
                $st = $pdo->prepare(
                    'SELECT COUNT(*) FROM base_poll_invites
                     WHERE ID_POLL = ? AND ' . $mineOpen
                );
                $st->execute([(int)$poll['id'], $uid]);
                $n = (int)$st->fetchColumn();
                if ($n > 0) {
                    $out[] = [
                        'short' => $poll['tray_code'] . $n,
                        'href' => '/poll-invites?progress=open&id_poll=' . $poll['id'],
                        'title' => $poll['name'] . ': ' . $n,
                        'tone' => 'info',
                    ];
                }
            }
        }

        return $out;
    }

    /** Format unix ts for datetime-local input. */
    public static function dtLocal(int $ts): string
    {
        if ($ts < 1) {
            return '';
        }
        return date('Y-m-d\TH:i', $ts);
    }

    public static function dtDisplay(int $ts): string
    {
        if ($ts < 1) {
            return '—';
        }
        return date('d.m.Y H:i', $ts);
    }
}
