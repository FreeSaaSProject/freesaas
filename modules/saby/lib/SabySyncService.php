<?php
declare(strict_types=1);

/**
 * Polls Saby (SBIS) API and projects active actionable items into a single
 * FreeSaaS ticket (base_news) + comments (base_comments).
 */
final class SabySyncService
{
    /** SEDO subtypes for SFR proactive sick leaves (ELN) that require attention. */
    private const ELN_SUBTYPES = [
        'SEDI_ELN_NOTICE',
        'SEDI_SAPP_REQUEST',
        'SEDI_MISSING_REQUEST',
        'SEDI_NOTICE_REQUEST',
    ];

    /**
     * Run one poll cycle.
     *
     * @return array{ok:bool, created:int, updated:int, closed:int, active:int, ticket_id:int, error?:string}
     */
    public static function poll(): array
    {
        if (!SabyConfig::isConfigured()) {
            return [
                'ok' => false,
                'created' => 0,
                'updated' => 0,
                'closed' => 0,
                'active' => 0,
                'ticket_id' => 0,
                'error' => t('saby.sync.err_not_configured'),
            ];
        }

        $cfg = SabyConfig::all();
        $now = time();

        try {
            $client = SabyClient::fromConfig();
            $fetched = self::collectRemoteItems($client, $cfg);
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'created' => 0,
                'updated' => 0,
                'closed' => 0,
                'active' => SabyItemsRepository::counts()['active'],
                'ticket_id' => (int)$cfg['ticket_id'],
                'error' => $e->getMessage(),
            ];
        }

        $items = $fetched['items'];
        $cursor = $fetched['cursor'];
        if ($cursor['event_id'] !== '' || $cursor['event_dt'] !== '') {
            SabyConfig::saveCursor($cursor['event_id'], $cursor['event_dt'], $cursor['doc_id']);
        }

        $ticketId = (int)$cfg['ticket_id'];
        if ($ticketId > 0 && !self::ticketExists($ticketId)) {
            $ticketId = 0;
        }
        if ($ticketId === 0 && count($items) > 0) {
            $ticketId = self::createTicket();
            SabyConfig::saveTicketId($ticketId);
        }
        if ($ticketId === 0) {
            return [
                'ok' => true,
                'created' => 0,
                'updated' => 0,
                'closed' => 0,
                'active' => 0,
                'ticket_id' => 0,
            ];
        }

        $authorId = self::resolveAuthorId();
        $created = 0;
        $updated = 0;
        $closed = 0;
        $seenKeys = [];

        foreach ($items as $item) {
            $key = $item['kind'] . ':' . $item['external_id'];
            $seenKeys[$key] = true;

            $existing = SabyItemsRepository::findByKey($item['kind'], $item['external_id']);
            $text = self::formatComment($item);
            $hash = sha1($text);

            if ($existing === null) {
                $commentId = CommentsRepository::add($ticketId, $authorId, $text);
                SabyItemsRepository::upsertActive($item['kind'], $item['external_id'], $hash, $commentId, $item['url'], $now);
                $created++;
                continue;
            }

            $commentId = (int)$existing['COMMENT_ID'];
            $wasActive = (int)$existing['ACTIVE'] === 1;
            if (!$wasActive || (string)$existing['HASH'] !== $hash) {
                if ($commentId > 0 && CommentsRepository::find($commentId) !== null) {
                    CommentsRepository::updateFields($commentId, $text, ['DISABLED' => 0]);
                } else {
                    $commentId = CommentsRepository::add($ticketId, $authorId, $text);
                }
                SabyItemsRepository::upsertActive($item['kind'], $item['external_id'], $hash, $commentId, $item['url'], $now);
                $updated++;
            } else {
                SabyItemsRepository::touchSeen((int)$existing['ID'], $now);
            }
        }

        // Close items that are no longer active in Saby (tasks/docs/msgs disappear when handled).
        foreach (SabyItemsRepository::listActive() as $row) {
            $kind = (string)$row['KIND'];
            $extId = (string)$row['EXTERNAL_ID'];
            $key = $kind . ':' . $extId;
            if (isset($seenKeys[$key])) {
                continue;
            }
            // Incremental ELN notices from СБИС.СписокИзменений are event-based; keep them active
            // unless explicitly absent from tasks (only auto-close snapshot-based kinds: task, doc, msg).
            if ($kind === 'eln') {
                continue;
            }
            $commentId = (int)$row['COMMENT_ID'];
            if ($commentId > 0) {
                $cmt = CommentsRepository::find($commentId);
                if ($cmt !== null) {
                    $mark = t('saby.cmt.completed_mark');
                    $oldText = trim((string)($cmt['TEXT'] ?? ''));
                    $newText = strpos($oldText, $mark) === false
                        ? ($mark . "\n" . $oldText)
                        : $oldText;
                    CommentsRepository::updateFields($commentId, $newText, ['DISABLED' => 1]);
                }
            }
            SabyItemsRepository::markClosed((int)$row['ID'], $now);
            $closed++;
        }

        $activeCount = SabyItemsRepository::counts()['active'];

        // Update ticket workflow status ("in work" vs "done").
        $targetStatus = $activeCount > 0
            ? self::resolveInWorkStatusId((int)$cfg['status_in_work_id'])
            : self::resolveDoneStatusId((int)$cfg['status_done_id']);
        if ($targetStatus > 0) {
            self::setTicketStatus($ticketId, $targetStatus);
        }

        // Reset view marks on any new item, update, or closure so superadmins see the ticket.
        if ($created > 0 || $updated > 0 || $closed > 0) {
            NewsRepository::clearViewMarks($ticketId, true, false);
        }

        return [
            'ok' => true,
            'created' => $created,
            'updated' => $updated,
            'closed' => $closed,
            'active' => $activeCount,
            'ticket_id' => $ticketId,
        ];
    }

    /**
     * Collect normalized active items from Saby API.
     *
     * @param array<string, mixed> $cfg
     * @return array{items:list<array<string,mixed>>, cursor:array{event_id:string,event_dt:string,doc_id:string}}
     */
    private static function collectRemoteItems(SabyClient $client, array $cfg): array
    {
        $items = [];
        $docIdsForMessages = [];

        // 1. Assigned tasks & documents awaiting action ("Задачи / На мне").
        $tasks = $client->listAssignedTasks((string)$cfg['employee_id'], (string)$cfg['employee_fio']);
        foreach ($tasks as $doc) {
            if (((string)($doc['Удален'] ?? '')) === 'Да') {
                continue;
            }
            $id = trim((string)($doc['Идентификатор'] ?? ''));
            if ($id === '') {
                continue;
            }
            $docIdsForMessages[$id] = $doc;
            $type = trim((string)($doc['Тип'] ?? ''));
            $kind = self::classifyTaskKind($type, $doc);
            $items[] = [
                'kind' => $kind,
                'external_id' => $id,
                'title' => trim((string)($doc['Название'] ?? $type)),
                'number' => trim((string)($doc['Номер'] ?? '')),
                'date' => trim((string)($doc['Дата'] ?? '')),
                'sum' => trim((string)($doc['Сумма'] ?? '')),
                'type' => $type,
                'state' => trim((string)($doc['Состояние']['Название'] ?? '')),
                'reglament' => trim((string)($doc['Регламент']['Название'] ?? '')),
                'deadline' => trim((string)($doc['Срок'] ?? '')),
                'responsible' => self::formatPerson($doc['Ответственный'] ?? null),
                'note' => trim((string)($doc['Примечание'] ?? '')),
                'event' => self::lastEventSummary($doc),
                'url' => SabyClient::documentUrl($doc),
            ];
        }

        // 2. Incremental changes for proactive SFR sick leaves (ДокументСЭДО / ELN).
        $changes = $client->listChanges(
            (string)$cfg['last_event_id'],
            (string)$cfg['last_event_dt'],
            (string)$cfg['last_doc_id']
        );
        foreach ($changes['docs'] as $doc) {
            if (((string)($doc['Удален'] ?? '')) === 'Да') {
                continue;
            }
            $id = trim((string)($doc['Идентификатор'] ?? ''));
            if ($id === '') {
                continue;
            }
            $type = trim((string)($doc['Тип'] ?? ''));
            $subtype = trim((string)($doc['Подтип'] ?? ''));
            if ($type === 'ДокументСЭДО' && in_array($subtype, self::ELN_SUBTYPES, true)) {
                $items[] = [
                    'kind' => 'eln',
                    'external_id' => $id . ':' . $subtype,
                    'title' => trim((string)($doc['Название'] ?? $subtype)),
                    'number' => trim((string)($doc['Номер'] ?? '')),
                    'date' => trim((string)($doc['Дата'] ?? '')),
                    'sum' => trim((string)($doc['Сумма'] ?? '')),
                    'type' => $type . '/' . $subtype,
                    'state' => trim((string)($doc['Состояние']['Название'] ?? '')),
                    'reglament' => trim((string)($doc['Регламент']['Название'] ?? '')),
                    'deadline' => trim((string)($doc['Срок'] ?? '')),
                    'responsible' => self::formatPerson($doc['Ответственный'] ?? null),
                    'note' => trim((string)($doc['Примечание'] ?? '')),
                    'event' => self::lastEventSummary($doc),
                    'url' => SabyClient::documentUrl($doc),
                ];
            }
        }

        // 3. Unread messages on active documents (cap at 20 documents per poll to stay well within limits).
        $checked = 0;
        foreach ($docIdsForMessages as $docId => $doc) {
            if ($checked >= 20) {
                break;
            }
            $checked++;
            try {
                $msgs = $client->listDocumentMessages($docId, 10);
            } catch (Throwable $e) {
                continue;
            }
            foreach ($msgs as $msg) {
                $model = isset($msg['model']) && is_array($msg['model']) ? $msg['model'] : $msg;
                $readMy = trim((string)($model['readMy'] ?? ''));
                if ($readMy !== '') {
                    continue;
                }
                $msgId = trim((string)($msg['message'] ?? $model['uuid'] ?? ''));
                if ($msgId === '') {
                    continue;
                }
                $items[] = [
                    'kind' => 'msg',
                    'external_id' => $msgId,
                    'title' => trim((string)($doc['Название'] ?? $doc['Тип'] ?? $docId)),
                    'number' => trim((string)($doc['Номер'] ?? '')),
                    'date' => trim((string)($msg['datetime'] ?? $model['timestamp'] ?? '')),
                    'sum' => '',
                    'type' => '',
                    'state' => '',
                    'reglament' => '',
                    'deadline' => '',
                    'responsible' => '',
                    'note' => self::extractMessageText($model),
                    'event' => '',
                    'url' => SabyClient::documentUrl($doc),
                ];
            }
        }

        return [
            'items' => $items,
            'cursor' => [
                'event_id' => $changes['last_event_id'],
                'event_dt' => $changes['last_event_dt'],
                'doc_id' => $changes['last_doc_id'],
            ],
        ];
    }

    /** @param array<string, mixed> $doc */
    private static function classifyTaskKind(string $type, array $doc): string
    {
        if (strcasecmp($type, 'Allowance') === 0 || $type === 'ДокументСЭДО') {
            return 'eln';
        }
        $lower = mb_strtolower($type);
        if (strpos($lower, 'задач') !== false || strpos($lower, 'служзап') !== false) {
            return 'task';
        }
        if (!empty($doc['Сумма']) || !empty($doc['Номер'])) {
            return 'doc';
        }
        return 'task';
    }

    /** @param array<string, mixed> $item */
    private static function formatComment(array $item): string
    {
        $prefix = t('saby.kind.' . $item['kind']);
        $title = trim((string)($item['title'] ?? ''));
        $lines = [$title !== '' ? ($prefix . ': ' . $title) : $prefix];

        $map = [
            'number' => 'saby.cmt.number',
            'date' => 'saby.cmt.date',
            'sum' => 'saby.cmt.sum',
            'type' => 'saby.cmt.type',
            'state' => 'saby.cmt.state',
            'reglament' => 'saby.cmt.reglament',
            'deadline' => 'saby.cmt.deadline',
            'responsible' => 'saby.cmt.responsible',
            'event' => 'saby.cmt.event',
            'note' => 'saby.cmt.note',
        ];
        foreach ($map as $field => $i18nKey) {
            $val = trim((string)($item[$field] ?? ''));
            if ($val !== '') {
                $lines[] = t($i18nKey) . ': ' . $val;
            }
        }
        $url = trim((string)($item['url'] ?? ''));
        if ($url !== '') {
            $lines[] = t('saby.cmt.link') . ': ' . $url;
        }
        return implode("\n", $lines);
    }

    private static function createTicket(): int
    {
        $superadminIds = self::superadminUserIds();
        $authorId = $superadminIds[0] ?? self::resolveAuthorId();
        return NewsRepository::create([
            'NAME' => t('saby.ticket.default_title'),
            'SHORT' => t('saby.ticket.default_title'),
            'BIG' => t('saby.ticket.default_body'),
            'TYPE' => 2,
            'STATUS' => self::resolveInWorkStatusId(0),
            'ACCESS_USER' => implode(',', $superadminIds),
            'USERS_RESP' => implode(',', $superadminIds),
        ], $authorId);
    }

    private static function ticketExists(int $ticketId): bool
    {
        if ($ticketId < 1 || !Database::tableExists('base_news')) {
            return false;
        }
        $st = Database::pdo()->prepare('SELECT ID FROM base_news WHERE ID = ? AND DISABLED = 0 LIMIT 1');
        $st->execute([$ticketId]);
        return (int)$st->fetchColumn() > 0;
    }

    private static function setTicketStatus(int $ticketId, int $statusId): void
    {
        if ($ticketId < 1 || $statusId < 1 || !Database::tableExists('base_news')) {
            return;
        }
        Database::pdo()->prepare(
            'UPDATE base_news SET STATUS = ?, DT_UPDATE = ? WHERE ID = ? AND STATUS <> ?'
        )->execute([$statusId, time(), $ticketId, $statusId]);
    }

    /** @return list<int> */
    private static function superadminUserIds(): array
    {
        if (!Database::tableExists('base_users') || !Database::tableExists('base_admin_statuses')) {
            return [];
        }
        $rows = Database::pdo()->query(
            'SELECT u.ID
             FROM base_users u
             INNER JOIN base_admin_statuses s ON s.ID = u.ID_STATUS
             WHERE u.enabled = 1 AND s.SUPERADMIN_ACCESS = 1
             ORDER BY u.ID ASC'
        )->fetchAll(PDO::FETCH_COLUMN);
        $ids = [];
        foreach ($rows ?: [] as $id) {
            $n = (int)$id;
            if ($n > 0) {
                $ids[] = $n;
            }
        }
        return $ids;
    }

    private static function resolveAuthorId(): int
    {
        if (class_exists('Auth') && Auth::userId() > 0) {
            return Auth::userId();
        }
        $sa = self::superadminUserIds();
        return $sa[0] ?? 1;
    }

    private static function resolveInWorkStatusId(int $configured): int
    {
        if ($configured > 0) {
            return $configured;
        }
        foreach (NewsStatusesRepository::listAll() as $st) {
            $name = mb_strtolower(trim((string)($st['NAME'] ?? '')));
            if (strpos($name, 'в работе') !== false || strpos($name, 'in work') !== false || strpos($name, 'progress') !== false) {
                return (int)$st['ID'];
            }
        }
        return 1;
    }

    private static function resolveDoneStatusId(int $configured): int
    {
        if ($configured > 0) {
            return $configured;
        }
        foreach (NewsStatusesRepository::listAll() as $st) {
            $name = mb_strtolower(trim((string)($st['NAME'] ?? '')));
            if (strpos($name, 'выполн') !== false || strpos($name, 'закрыт') !== false || strpos($name, 'done') !== false) {
                return (int)$st['ID'];
            }
        }
        return 0;
    }

    /** @param mixed $person */
    private static function formatPerson($person): string
    {
        if (!is_array($person)) {
            return '';
        }
        return trim(implode(' ', array_filter([
            trim((string)($person['Фамилия'] ?? '')),
            trim((string)($person['Имя'] ?? '')),
            trim((string)($person['Отчество'] ?? '')),
        ])));
    }

    /** @param array<string, mixed> $doc */
    private static function lastEventSummary(array $doc): string
    {
        $events = isset($doc['Событие']) && is_array($doc['Событие']) ? $doc['Событие'] : [];
        if (!$events) {
            return '';
        }
        $last = end($events);
        if (!is_array($last)) {
            return '';
        }
        $parts = array_filter([
            trim((string)($last['Название'] ?? '')),
            trim((string)($last['Комментарий'] ?? '')),
        ]);
        return implode(' — ', $parts);
    }

    /** @param array<string, mixed> $model */
    private static function extractMessageText(array $model): string
    {
        $tm = $model['text_model'] ?? null;
        if (is_string($tm)) {
            return trim($tm);
        }
        if (is_array($tm)) {
            $chunks = [];
            self::collectJsonMlStrings($tm, $chunks);
            return trim(implode(' ', $chunks));
        }
        return '';
    }

    /**
     * @param array<mixed> $node
     * @param list<string> $out
     */
    private static function collectJsonMlStrings(array $node, array &$out): void
    {
        foreach ($node as $k => $v) {
            if ($k === 0 && is_string($v) && in_array($v, ['p', 'div', 'span', 'br', 'a', 'b', 'i', 'ul', 'li'], true)) {
                continue;
            }
            if (is_string($v)) {
                $s = trim($v);
                if ($s !== '') {
                    $out[] = $s;
                }
            } elseif (is_array($v)) {
                self::collectJsonMlStrings($v, $out);
            }
        }
    }
}
