<?php
declare(strict_types=1);

/**
 * Unified counterparty dialogs: merge IMAP inbound + SMTP outbound by peer email.
 */
final class MailDialogs
{
    public static function canUse(): bool
    {
        return MailAccess::canInbox() || MailUi::canViewSends();
    }

    public static function normalizePeer(string $email): string
    {
        $email = trim(mb_strtolower($email));
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return '';
        }
        return $email;
    }

    /** URL-safe key for /mail/dialogs/{key}. */
    public static function peerKey(string $email): string
    {
        $email = self::normalizePeer($email);
        if ($email === '') {
            return '';
        }
        return rtrim(strtr(base64_encode($email), '+/', '-_'), '=');
    }

    public static function peerFromKey(string $key): string
    {
        $key = trim($key);
        if ($key === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $key)) {
            return '';
        }
        $pad = strlen($key) % 4;
        if ($pad > 0) {
            $key .= str_repeat('=', 4 - $pad);
        }
        $raw = base64_decode(strtr($key, '-_', '+/'), true);
        return self::normalizePeer(is_string($raw) ? $raw : '');
    }

    public static function dialogUrl(string $email): string
    {
        $key = self::peerKey($email);
        return $key !== '' ? ('/mail/dialogs/' . $key) : '/mail/dialogs';
    }

    /**
     * @param array{q?:string,employee_id?:int,limit?:int} $opts
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    public static function listPeers(array $opts = []): array
    {
        $q = trim((string)($opts['q'] ?? ''));
        $limit = max(1, min(200, (int)($opts['limit'] ?? 50)));
        $scope = self::scope($opts);
        $map = [];

        if (MailAccess::canInbox() && MailMessagesRepository::tableReady()) {
            foreach (self::inboundPeerRows($scope) as $row) {
                $peer = self::normalizePeer((string)($row['peer'] ?? ''));
                if ($peer === '') {
                    continue;
                }
                if (!isset($map[$peer])) {
                    $map[$peer] = self::emptyPeer($peer);
                }
                $map[$peer]['name'] = trim((string)($row['name'] ?? '')) ?: $map[$peer]['name'];
                $map[$peer]['inbound'] += (int)($row['cnt'] ?? 0);
                $map[$peer]['unread'] += (int)($row['unread'] ?? 0);
                $last = (int)($row['last_at'] ?? 0);
                if ($last > (int)$map[$peer]['last_at']) {
                    $map[$peer]['last_at'] = $last;
                    $map[$peer]['last_subject'] = (string)($row['last_subject'] ?? '');
                    $map[$peer]['last_dir'] = 'in';
                }
            }
        }

        if (MailUi::canViewSends() && MailSendsRepository::tableReady()) {
            foreach (self::outboundPeerRows($scope) as $row) {
                $peer = self::normalizePeer((string)($row['peer'] ?? ''));
                if ($peer === '') {
                    continue;
                }
                if (!isset($map[$peer])) {
                    $map[$peer] = self::emptyPeer($peer);
                }
                $map[$peer]['name'] = trim((string)($row['name'] ?? '')) ?: $map[$peer]['name'];
                $map[$peer]['outbound'] += (int)($row['cnt'] ?? 0);
                $last = (int)($row['last_at'] ?? 0);
                if ($last > (int)$map[$peer]['last_at']) {
                    $map[$peer]['last_at'] = $last;
                    $map[$peer]['last_subject'] = (string)($row['last_subject'] ?? '');
                    $map[$peer]['last_dir'] = 'out';
                }
                if ((int)($row['client_id'] ?? 0) > 0 && (int)$map[$peer]['client_id'] < 1) {
                    $map[$peer]['client_id'] = (int)$row['client_id'];
                }
            }
        }

        $items = array_values($map);
        if ($q !== '') {
            $ql = mb_strtolower($q);
            $items = array_values(array_filter($items, static function (array $row) use ($ql): bool {
                return str_contains(mb_strtolower((string)$row['peer']), $ql)
                    || str_contains(mb_strtolower((string)$row['name']), $ql)
                    || str_contains(mb_strtolower((string)$row['last_subject']), $ql);
            }));
        }
        usort($items, static function (array $a, array $b): int {
            return ((int)$b['last_at'] <=> (int)$a['last_at']) ?: strcmp((string)$a['peer'], (string)$b['peer']);
        });
        $total = count($items);
        $items = array_slice($items, 0, $limit);
        foreach ($items as &$row) {
            $row['key'] = self::peerKey((string)$row['peer']);
            $row['open_url'] = self::dialogUrl((string)$row['peer']);
        }
        unset($row);
        return ['items' => $items, 'total' => $total];
    }

    /**
     * Chronological timeline for one peer.
     *
     * @param array{employee_id?:int,limit?:int} $opts
     * @return array{peer:string,name:string,client_id:int,items:list<array<string,mixed>>}|null
     */
    public static function timeline(string $peer, array $opts = []): ?array
    {
        $peer = self::normalizePeer($peer);
        if ($peer === '') {
            return null;
        }
        $limit = max(1, min(200, (int)($opts['limit'] ?? 80)));
        $scope = self::scope($opts);
        $items = [];
        $name = '';
        $clientId = 0;

        if (MailAccess::canInbox() && MailMessagesRepository::tableReady()) {
            foreach (self::inboundTimeline($peer, $scope, $limit) as $row) {
                $nm = trim((string)($row['FROM_NAME'] ?? ''));
                if ($nm !== '' && $name === '') {
                    $name = $nm;
                }
                $body = trim((string)($row['BODY_TEXT'] ?? ''));
                if ($body === '' && trim((string)($row['BODY_HTML'] ?? '')) !== '') {
                    $body = trim(html_entity_decode(strip_tags((string)$row['BODY_HTML']), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                }
                if ((int)($row['CLIENT_ID'] ?? 0) > 0 && $clientId < 1) {
                    $clientId = (int)$row['CLIENT_ID'];
                }
                $items[] = [
                    'dir' => 'in',
                    'id' => (int)$row['ID'],
                    'at' => (int)($row['RECEIVED_AT'] ?? 0),
                    'subject' => (string)($row['SUBJECT'] ?? ''),
                    'preview' => self::preview($body),
                    'seen' => (int)($row['SEEN'] ?? 0) === 1,
                    'href' => '/mail/inbox/' . (int)$row['ID'],
                    'from' => (string)($row['FROM_ADDR'] ?? ''),
                    'to' => (string)($row['TO_ADDRS'] ?? ''),
                ];
            }
        }
        if ($clientId < 1 && class_exists('ClientIdentity', false)) {
            $clientId = ClientIdentity::resolveEmail($peer, false);
        }

        if (MailUi::canViewSends() && MailSendsRepository::tableReady()) {
            foreach (self::outboundTimeline($peer, $scope, $limit) as $row) {
                $nm = trim((string)($row['TO_NAME'] ?? ''));
                if ($nm !== '' && $name === '') {
                    $name = $nm;
                }
                if ((int)($row['CLIENT_ID'] ?? 0) > 0 && $clientId < 1) {
                    $clientId = (int)$row['CLIENT_ID'];
                }
                $body = trim((string)($row['BODY_TEXT'] ?? ''));
                if ($body === '' && trim((string)($row['BODY_HTML'] ?? '')) !== '') {
                    $body = trim(html_entity_decode(strip_tags((string)$row['BODY_HTML']), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                }
                $st = (int)($row['STATUS'] ?? 0);
                $at = (int)($row['DTSEND'] ?? 0);
                if ($at < 1) {
                    $at = (int)($row['DTCREATE'] ?? 0);
                }
                $items[] = [
                    'dir' => 'out',
                    'id' => (int)$row['ID'],
                    'at' => $at,
                    'subject' => (string)($row['SUBJECT'] ?? ''),
                    'preview' => self::preview($body),
                    'status' => $st,
                    'error' => (string)($row['ERROR'] ?? ''),
                    'href' => '/mail/sends/' . (int)$row['ID'],
                    'from' => (string)($row['FROM_ADDR'] ?? ''),
                    'to' => (string)($row['TO_ADDR'] ?? ''),
                ];
            }
        }

        usort($items, static function (array $a, array $b): int {
            return ((int)$a['at'] <=> (int)$b['at'])
                ?: strcmp((string)$a['dir'], (string)$b['dir'])
                ?: ((int)$a['id'] <=> (int)$b['id']);
        });
        if (count($items) > $limit) {
            $items = array_slice($items, -$limit);
        }

        return [
            'peer' => $peer,
            'name' => $name,
            'client_id' => $clientId,
            'key' => self::peerKey($peer),
            'items' => $items,
        ];
    }

    /**
     * @param array{employee_id?:int} $opts
     * @return array{manager:bool,employee_id:int,user_id:int,from_emails:list<string>}
     */
    private static function scope(array $opts = []): array
    {
        $manager = MailAccess::isManager();
        $eid = 0;
        if ($manager) {
            $eid = max(0, (int)($opts['employee_id'] ?? 0));
        } else {
            $eid = MailAccess::currentEmployeeId();
        }
        return [
            'manager' => $manager,
            'employee_id' => $eid,
            'user_id' => (int)Auth::userId(),
            'from_emails' => self::accountEmails($manager && $eid < 1 ? null : $eid),
        ];
    }

    /** @return list<string> */
    private static function accountEmails(?int $employeeId): array
    {
        $out = [];
        if (!class_exists('MailAccountsRepository', false)) {
            return $out;
        }
        foreach (MailAccountsRepository::list() as $row) {
            if (!is_array($row)) {
                continue;
            }
            if ($employeeId !== null && $employeeId > 0) {
                $rowEid = (int)($row['EMPLOYEE_ID'] ?? 0);
                if ($rowEid !== $employeeId && $rowEid !== 0) {
                    continue;
                }
            }
            foreach (['FROM_EMAIL', 'IMAP_USER'] as $col) {
                $e = self::normalizePeer((string)($row[$col] ?? ''));
                if ($e !== '') {
                    $out[$e] = true;
                }
            }
        }
        return array_keys($out);
    }

    /** @return array<string,mixed> */
    private static function emptyPeer(string $peer): array
    {
        return [
            'peer' => $peer,
            'name' => '',
            'inbound' => 0,
            'outbound' => 0,
            'unread' => 0,
            'last_at' => 0,
            'last_subject' => '',
            'last_dir' => '',
            'client_id' => 0,
        ];
    }

    private static function preview(string $body): string
    {
        $body = trim(preg_replace('/\s+/u', ' ', $body) ?? '');
        if ($body === '') {
            return '';
        }
        return mb_strlen($body) > 220 ? (mb_substr($body, 0, 220) . '…') : $body;
    }

    /**
     * @param array{manager:bool,employee_id:int} $scope
     * @return list<array<string,mixed>>
     */
    private static function inboundPeerRows(array $scope): array
    {
        $where = ["FROM_ADDR <> ''"];
        $params = [];
        if (!$scope['manager'] || (int)$scope['employee_id'] > 0) {
            $where[] = 'EMPLOYEE_ID = ?';
            $params[] = (int)$scope['employee_id'];
        }
        // Recent rows → aggregate in PHP (keeps last subject without N+1).
        $st = Database::pdo()->prepare(
            'SELECT LOWER(FROM_ADDR) AS peer, FROM_NAME AS name, SUBJECT, RECEIVED_AT AS at_ts, SEEN
             FROM base_mail_messages
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY RECEIVED_AT DESC, ID DESC
             LIMIT 800'
        );
        $st->execute($params);
        $agg = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $peer = self::normalizePeer((string)($row['peer'] ?? ''));
            if ($peer === '') {
                continue;
            }
            if (!isset($agg[$peer])) {
                $agg[$peer] = [
                    'peer' => $peer,
                    'name' => trim((string)($row['name'] ?? '')),
                    'cnt' => 0,
                    'unread' => 0,
                    'last_at' => (int)($row['at_ts'] ?? 0),
                    'last_subject' => (string)($row['SUBJECT'] ?? ''),
                ];
            }
            $agg[$peer]['cnt']++;
            if ((int)($row['SEEN'] ?? 0) !== 1) {
                $agg[$peer]['unread']++;
            }
            if (trim((string)$agg[$peer]['name']) === '') {
                $agg[$peer]['name'] = trim((string)($row['name'] ?? ''));
            }
        }
        return array_values($agg);
    }

    /**
     * @param array{manager:bool,employee_id:int,user_id:int,from_emails:list<string>} $scope
     * @return list<array<string,mixed>>
     */
    private static function outboundPeerRows(array $scope): array
    {
        $where = ["TO_ADDR <> ''", 'STATUS IN (1,2,3)'];
        $params = [];
        if (!$scope['manager']) {
            $parts = ['ID_OPERATOR = ?'];
            $params[] = (int)$scope['user_id'];
            if ($scope['from_emails'] !== []) {
                $ph = implode(',', array_fill(0, count($scope['from_emails']), '?'));
                $parts[] = 'LOWER(FROM_ADDR) IN (' . $ph . ')';
                foreach ($scope['from_emails'] as $e) {
                    $params[] = $e;
                }
            }
            $where[] = '(' . implode(' OR ', $parts) . ')';
        } elseif ((int)$scope['employee_id'] > 0 && $scope['from_emails'] !== []) {
            $ph = implode(',', array_fill(0, count($scope['from_emails']), '?'));
            $where[] = 'LOWER(FROM_ADDR) IN (' . $ph . ')';
            foreach ($scope['from_emails'] as $e) {
                $params[] = $e;
            }
        }
        $st = Database::pdo()->prepare(
            'SELECT LOWER(TO_ADDR) AS peer, TO_NAME AS name, SUBJECT, CLIENT_ID AS client_id,
                    CASE WHEN DTSEND > 0 THEN DTSEND ELSE DTCREATE END AS at_ts
             FROM base_mail_sends
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY at_ts DESC, ID DESC
             LIMIT 800'
        );
        $st->execute($params);
        $agg = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $peer = self::normalizePeer((string)($row['peer'] ?? ''));
            if ($peer === '') {
                continue;
            }
            if (!isset($agg[$peer])) {
                $agg[$peer] = [
                    'peer' => $peer,
                    'name' => trim((string)($row['name'] ?? '')),
                    'cnt' => 0,
                    'last_at' => (int)($row['at_ts'] ?? 0),
                    'last_subject' => (string)($row['SUBJECT'] ?? ''),
                    'client_id' => (int)($row['client_id'] ?? 0),
                ];
            }
            $agg[$peer]['cnt']++;
            if ((int)$agg[$peer]['client_id'] < 1 && (int)($row['client_id'] ?? 0) > 0) {
                $agg[$peer]['client_id'] = (int)$row['client_id'];
            }
            if (trim((string)$agg[$peer]['name']) === '') {
                $agg[$peer]['name'] = trim((string)($row['name'] ?? ''));
            }
        }
        return array_values($agg);
    }

    /**
     * @param array{manager:bool,employee_id:int} $scope
     * @return list<array<string,mixed>>
     */
    private static function inboundTimeline(string $peer, array $scope, int $limit): array
    {
        $where = ['LOWER(FROM_ADDR) = ?'];
        $params = [$peer];
        if (!$scope['manager'] || (int)$scope['employee_id'] > 0) {
            $where[] = 'EMPLOYEE_ID = ?';
            $params[] = (int)$scope['employee_id'];
        }
        $st = Database::pdo()->prepare(
            'SELECT ID, FROM_ADDR, FROM_NAME, TO_ADDRS, SUBJECT, BODY_TEXT, BODY_HTML, RECEIVED_AT, SEEN'
            . (Database::columnExists('base_mail_messages', 'CLIENT_ID') ? ', CLIENT_ID' : '')
            . ' FROM base_mail_messages
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY RECEIVED_AT DESC, ID DESC
             LIMIT ' . (int)$limit
        );
        $st->execute($params);
        return array_reverse($st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /**
     * @param array{manager:bool,employee_id:int,user_id:int,from_emails:list<string>} $scope
     * @return list<array<string,mixed>>
     */
    private static function outboundTimeline(string $peer, array $scope, int $limit): array
    {
        $where = ['LOWER(TO_ADDR) = ?', 'STATUS IN (1,2,3)'];
        $params = [$peer];
        if (!$scope['manager']) {
            $parts = ['ID_OPERATOR = ?'];
            $params[] = (int)$scope['user_id'];
            if ($scope['from_emails'] !== []) {
                $ph = implode(',', array_fill(0, count($scope['from_emails']), '?'));
                $parts[] = 'LOWER(FROM_ADDR) IN (' . $ph . ')';
                foreach ($scope['from_emails'] as $e) {
                    $params[] = $e;
                }
            }
            $where[] = '(' . implode(' OR ', $parts) . ')';
        } elseif ((int)$scope['employee_id'] > 0 && $scope['from_emails'] !== []) {
            $ph = implode(',', array_fill(0, count($scope['from_emails']), '?'));
            $where[] = 'LOWER(FROM_ADDR) IN (' . $ph . ')';
            foreach ($scope['from_emails'] as $e) {
                $params[] = $e;
            }
        }
        $st = Database::pdo()->prepare(
            'SELECT ID, TO_ADDR, TO_NAME, FROM_ADDR, SUBJECT, BODY_TEXT, BODY_HTML, STATUS, ERROR,
                    DTSEND, DTCREATE, CLIENT_ID
             FROM base_mail_sends
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY CASE WHEN DTSEND > 0 THEN DTSEND ELSE DTCREATE END DESC, ID DESC
             LIMIT ' . (int)$limit
        );
        $st->execute($params);
        return array_reverse($st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }
}
