<?php
declare(strict_types=1);

/**
 * Screens of the manager bot: every method returns {text, markup} for BotClient::replyUi. Read-only —
 * actions and chat state live in AiEmpBotPlugin. Texts are HTML-safe (see AiEmpBotText::clean).
 */
final class AiEmpBotScreens
{
    public const PAGE = 8;

    /** @var array<int,string>|null */
    private static $names = null;

    /**
     * Append the staff «Menu» button (callback_data=cabinet) when it is not already present.
     *
     * @param list<list<array{text:string,callback_data:string}>> $rows
     * @return list<list<array{text:string,callback_data:string}>>
     */
    public static function withMenu(array $rows): array
    {
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            foreach ($row as $btn) {
                if (is_array($btn) && (string)($btn['callback_data'] ?? '') === 'cabinet') {
                    return $rows;
                }
            }
        }
        $rows[] = [[
            'text' => t('bots.cabinet.refresh'),
            'callback_data' => 'cabinet',
        ]];
        return $rows;
    }

    /** @return array{text:string,markup:array<string,mixed>} */
    private static function screen(string $text, array $rows): array
    {
        return ['text' => $text, 'markup' => AiEmpBotText::markup(self::withMenu($rows))];
    }

    private static function B(string $text, string $action, ?int $n = null, string $x = ''): array
    {
        return AiEmpBotText::btn($text, AiEmpBotCallback::build($action, $n, $x));
    }

    /** Employee display names by id (one query per request). */
    public static function employeeName(int $id): string
    {
        if (self::$names === null) {
            self::$names = [];
            foreach (AiEmpEmployees::list(['limit' => 200])['items'] as $row) {
                self::$names[(int)$row['ID']] = AiEmpBotText::name($row);
            }
        }
        return self::$names[$id] ?? '#' . $id;
    }

    /** Test hook / cache reset after changes. */
    public static function forgetNames(): void
    {
        self::$names = null;
    }

    /** Noticed result with a way back. @return array{text:string,markup:array<string,mixed>} */
    public static function notice(string $safeText, string $backAction = 'home', ?int $backN = null, string $backLabel = ''): array
    {
        return self::screen($safeText, [[
            self::B($backLabel !== '' ? $backLabel : t('ai_employees_bot.btn.back'), $backAction, $backN),
            self::B(t('ai_employees_bot.btn.home'), 'home'),
        ]]);
    }

    /** @return array{pending:int,questions:list<array<string,mixed>>,uncertain:list<array<string,mixed>>,approvals:list<array<string,mixed>>} */
    public static function inboxItems(int $employeeId = 0): array
    {
        $approvals = [];
        foreach (AiEmpApprovals::pendingAll(100) as $a) {
            if ($employeeId < 1 || (int)$a['EMPLOYEE_ID'] === $employeeId) {
                $approvals[] = $a;
            }
        }
        $questions = [];
        $uncertain = [];
        $tasks = AiEmpTasks::listForManager(['status' => 'waiting', 'employee_id' => $employeeId, 'limit' => 100])['items'];
        foreach ($tasks as $t) {
            if ((int)$t['UNCERTAIN_EXTERNAL_OP'] === 1) {
                $uncertain[] = $t;
            } elseif ((string)$t['EXEC_STATUS'] === 'waiting_event') {
                $questions[] = $t;
            }
        }
        // Uncertain ops can also sit in other statuses.
        foreach (AiEmpTasks::listForManager(['status' => 'open', 'employee_id' => $employeeId, 'limit' => 100])['items'] as $t) {
            if ((int)$t['UNCERTAIN_EXTERNAL_OP'] === 1 && !self::hasId($uncertain, (int)$t['ID'])) {
                $uncertain[] = $t;
            }
        }
        return [
            'pending' => count($approvals) + count($questions) + count($uncertain),
            'questions' => $questions,
            'uncertain' => $uncertain,
            'approvals' => $approvals,
        ];
    }

    /** @param list<array<string,mixed>> $rows */
    private static function hasId(array $rows, int $id): bool
    {
        foreach ($rows as $r) {
            if ((int)$r['ID'] === $id) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param int $managerUserId when >0 and exclusive (one chat target), show the NL-task hint
     * @return array{text:string,markup:array<string,mixed>}
     */
    public static function home(string $safeNotice = '', int $managerUserId = 0): array
    {
        $snap = AiEmpDigest::snapshot(time() - 86400);
        $t = $snap['totals'];
        $online = 0;
        foreach ($snap['employees'] as $e) {
            if ($e['status'] === 'active' && $e['last_active_at'] > 0 && time() - $e['last_active_at'] <= AiEmpDigest::ONLINE_WINDOW) {
                $online++;
            }
        }
        $inbox = $t['pending_approvals'] + $t['waiting'] + $t['uncertain'];
        $exclusive = $managerUserId > 0 && count(self::chatTargets($managerUserId)) === 1;
        $lines = [];
        if ($safeNotice !== '') {
            $lines[] = $safeNotice;
            $lines[] = '';
        }
        $lines[] = AiEmpBotText::b('🤖 ' . AiEmpBotText::clean(t('ai_employees_bot.home.title')));
        if ($t['employees'] < 1) {
            $lines[] = AiEmpBotText::clean(t('ai_employees_bot.home.none'));
        } else {
            $lines[] = AiEmpBotText::clean(t('ai_employees_bot.home.stats', [
                'total' => (string)$t['employees'], 'online' => (string)$online, 'done' => (string)$t['done'],
            ]));
            $lines[] = $inbox > 0
                ? '📥 ' . AiEmpBotText::clean(t('ai_employees_bot.home.inbox', [
                    'approvals' => (string)$t['pending_approvals'], 'questions' => (string)$t['waiting'], 'uncertain' => (string)$t['uncertain'],
                ]))
                : '📥 ' . AiEmpBotText::clean(t('ai_employees_bot.home.inbox_empty'));
            if ($exclusive) {
                $lines[] = '';
                $lines[] = AiEmpBotText::clean(t('ai_employees_bot.home.exclusive_hint'));
            }
        }
        $kb = [
            [self::B('👥 ' . t('ai_employees_bot.btn.employees'), 'l', 0),
             self::B('📥 ' . t('ai_employees_bot.btn.inbox') . ($inbox > 0 ? ' (' . $inbox . ')' : ''), 'in', 0)],
            [self::B('📋 ' . t('ai_employees_bot.btn.tasks'), 't', 0, '0'),
             self::B('🔄 ' . t('ai_employees_bot.btn.refresh'), 'home')],
        ];
        if ($managerUserId > 0 && class_exists('AiEmpBotDebugLog', false) && AiEmpBotDebugLog::isPaused($managerUserId)) {
            $kb[] = [self::B('▶️ ' . t('ai_employees_bot.btn.debug_resume'), 'dlog', 1)];
        }
        return self::screen(AiEmpBotText::join($lines), $kb);
    }

    /** @return array{text:string,markup:array<string,mixed>} */
    public static function employees(int $page = 0): array
    {
        $all = AiEmpEmployees::list(['limit' => 200])['items'];
        $rows = [];
        foreach ($all as $e) {
            if ((string)$e['STATUS'] !== 'archived') {
                $rows[] = $e;
            }
        }
        $pages = max(1, (int)ceil(count($rows) / self::PAGE));
        $page = max(0, min($page, $pages - 1));
        $slice = array_slice($rows, $page * self::PAGE, self::PAGE);
        if ($rows === []) {
            return self::notice(AiEmpBotText::clean(t('ai_employees_bot.list.empty')));
        }
        $snap = [];
        foreach (AiEmpDigest::snapshot(time() - 86400)['employees'] as $e) {
            $snap[(int)$e['id']] = $e;
        }
        $kb = [];
        $lines = [AiEmpBotText::b('👥 ' . AiEmpBotText::clean(t('ai_employees_bot.btn.employees')))];
        foreach ($slice as $e) {
            $id = (int)$e['ID'];
            $s = $snap[$id] ?? [];
            $attention = (int)($s['pending_approvals'] ?? 0) + (int)($s['waiting'] ?? 0) + (int)($s['uncertain'] ?? 0);
            $online = (int)$e['LAST_ACTIVE_AT'] > 0 && time() - (int)$e['LAST_ACTIVE_AT'] <= AiEmpDigest::ONLINE_WINDOW;
            $label = AiEmpBotText::statusIcon((string)$e['STATUS']) . ' ' . AiEmpBotText::name($e) . ($attention > 0 ? ' ⚠️' . $attention : '');
            $kb[] = [self::B($label, 'e', $id)];
            $lines[] = AiEmpBotText::statusIcon((string)$e['STATUS']) . ' ' . AiEmpBotText::clean(AiEmpBotText::name($e))
                . ' — ' . AiEmpBotText::clean((string)$e['ROLE_TITLE'], 60)
                . ($online ? ' · ' . AiEmpBotText::clean(t('ai_employees_bot.presence.online')) : '');
        }
        $nav = [];
        if ($page > 0) {
            $nav[] = self::B('‹ ' . t('ai_employees_bot.btn.prev'), 'l', $page - 1);
        }
        if ($page < $pages - 1) {
            $nav[] = self::B(t('ai_employees_bot.btn.next') . ' ›', 'l', $page + 1);
        }
        if ($nav !== []) {
            $kb[] = $nav;
        }
        $kb[] = [self::B(t('ai_employees_bot.btn.home'), 'home')];
        return self::screen(AiEmpBotText::join($lines), $kb);
    }

    /** "What is it doing now" card. @return array{text:string,markup:array<string,mixed>} */
    public static function employee(int $id, string $safeNotice = ''): array
    {
        $emp = AiEmpEmployees::find($id);
        if ($emp === null) {
            return self::notice(AiEmpBotText::clean(t('ai_employees_bot.err.not_found')), 'l', 0);
        }
        $now = AiEmpDigest::now($id);
        $status = (string)$emp['STATUS'];
        $lines = [];
        if ($safeNotice !== '') {
            $lines[] = $safeNotice;
            $lines[] = '';
        }
        $lines[] = AiEmpBotText::b(AiEmpBotText::statusIcon($status) . ' ' . AiEmpBotText::clean(self::employeeName($id)))
            . ($emp['ROLE_TITLE'] !== '' ? ' — ' . AiEmpBotText::clean((string)$emp['ROLE_TITLE'], 80) : '');
        $lines[] = AiEmpBotText::clean(t('ai_employees_bot.card.state', [
            'status' => AiEmpBotText::statusLabel($status),
            'presence' => AiEmpBotText::presenceLabel($now['presence']),
            'ago' => AiEmpBotText::ago($now['last_active_at']),
        ]));
        $lines[] = '';
        if ($now['running'] !== []) {
            $lines[] = AiEmpBotText::b(AiEmpBotText::clean(t('ai_employees_bot.card.doing')));
            foreach ($now['running'] as $r) {
                $lines[] = '▶ ' . AiEmpBotText::clean((string)$r['title'], 120);
                if ((string)$r['progress'] !== '') {
                    $lines[] = '   ' . AiEmpBotText::clean((string)$r['progress'], 240);
                }
            }
        } else {
            $lines[] = AiEmpBotText::clean(t('ai_employees_bot.card.idle'));
        }
        foreach ($now['waiting'] as $w) {
            $lines[] = '❓ ' . AiEmpBotText::clean(t('ai_employees_bot.card.waiting', [
                'title' => AiEmpBotText::plain((string)$w['title'], 80),
                'question' => AiEmpBotText::plain((string)$w['question'], 200),
            ]));
        }
        foreach ($now['uncertain'] as $u) {
            $lines[] = '⚠️ ' . AiEmpBotText::clean(t('ai_employees_bot.card.uncertain', ['title' => AiEmpBotText::plain((string)$u['title'], 100)]));
        }
        $lines[] = AiEmpBotText::clean(t('ai_employees_bot.card.queue', [
            'queued' => (string)$now['queued'], 'approvals' => (string)$now['pending_approvals'],
        ]));
        if ($now['recent'] !== []) {
            $lines[] = '';
            $lines[] = AiEmpBotText::b(AiEmpBotText::clean(t('ai_employees_bot.card.recent')));
            foreach ($now['recent'] as $j) {
                $lines[] = '• ' . AiEmpBotText::when((int)$j['created_at']) . ' ' . AiEmpBotText::clean((string)$j['title'], 100);
            }
        }
        $blocked = in_array($status, AiEmpSupport::BLOCKED_STATUSES, true);
        $kb = [
            [self::B('📋 ' . t('ai_employees_bot.btn.tasks'), 't', $id, '0'), self::B('📜 ' . t('ai_employees_bot.btn.journal'), 'j', $id, '0')],
            [self::B('📥 ' . t('ai_employees_bot.btn.inbox'), 'in', $id)],
        ];
        if (!$blocked) {
            $kb[] = [self::B('💬 ' . t('ai_employees_bot.btn.chat'), 'c', $id)];
        }
        if ($status === 'active') {
            $kb[] = [self::B('⏸ ' . t('ai_employees_bot.btn.pause'), 'st', $id, 'p'), self::B('🛑 ' . t('ai_employees_bot.btn.stop'), 'es', $id)];
        } elseif ($status === 'paused' || $blocked) {
            $kb[] = [self::B('▶️ ' . t('ai_employees_bot.btn.resume'), 'st', $id, 'a'), self::B('🛑 ' . t('ai_employees_bot.btn.stop'), 'es', $id)];
        }
        $kb[] = [self::B('‹ ' . t('ai_employees_bot.btn.back'), 'l', 0), self::B('🔄 ' . t('ai_employees_bot.btn.refresh'), 'e', $id)];
        return self::screen(AiEmpBotText::join($lines), $kb);
    }

    /** @return array{text:string,markup:array<string,mixed>} */
    public static function tasks(int $employeeId, int $page = 0): array
    {
        $res = AiEmpTasks::listForManager([
            'employee_id' => $employeeId, 'status' => 'open', 'limit' => self::PAGE, 'offset' => max(0, $page) * self::PAGE,
        ]);
        $total = (int)$res['total'];
        $pages = max(1, (int)ceil($total / self::PAGE));
        $back = $employeeId > 0 ? ['e', $employeeId] : ['home', null];
        $title = $employeeId > 0 ? self::employeeName($employeeId) : t('ai_employees_bot.tasks.all');
        $lines = [AiEmpBotText::b('📋 ' . AiEmpBotText::clean(t('ai_employees_bot.tasks.title', ['name' => $title, 'n' => (string)$total])))];
        $kb = [];
        if ($res['items'] === []) {
            $lines[] = AiEmpBotText::clean(t('ai_employees_bot.tasks.empty'));
        }
        foreach ($res['items'] as $row) {
            $icon = (int)$row['UNCERTAIN_EXTERNAL_OP'] === 1 ? '⚠️' : self::execIcon((string)$row['EXEC_STATUS']);
            $who = $employeeId > 0 ? '' : ' · ' . AiEmpBotText::plain((string)$row['employee_name'], 24);
            $lines[] = $icon . ' ' . AiEmpBotText::clean((string)$row['title'], 100) . AiEmpBotText::clean($who)
                . ' — ' . AiEmpBotText::clean(AiEmpBotText::execLabel((string)$row['EXEC_STATUS']));
            $kb[] = [self::B($icon . ' ' . (string)$row['title'], 'td', (int)$row['ID'])];
        }
        $nav = [];
        if ($page > 0) {
            $nav[] = self::B('‹ ' . t('ai_employees_bot.btn.prev'), 't', $employeeId, (string)($page - 1));
        }
        if ($page < $pages - 1) {
            $nav[] = self::B(t('ai_employees_bot.btn.next') . ' ›', 't', $employeeId, (string)($page + 1));
        }
        if ($nav !== []) {
            $kb[] = $nav;
        }
        $kb[] = [self::B('‹ ' . t('ai_employees_bot.btn.back'), $back[0], $back[1])];
        return self::screen(AiEmpBotText::join($lines), $kb);
    }

    private static function execIcon(string $status): string
    {
        return [
            'running' => '▶', 'pending' => '⏳', 'deferred' => '💤', 'waiting_event' => '❓', 'waiting_approval' => '📝',
            'done' => '✅', 'cancelled' => '🚫',
        ][$status] ?? '•';
    }

    /** @return array{text:string,markup:array<string,mixed>} */
    public static function task(int $taskId, string $safeNotice = ''): array
    {
        $t = AiEmpTasks::findById($taskId);
        if ($t === null) {
            return self::notice(AiEmpBotText::clean(t('ai_employees_bot.err.task_not_found')), 't', 0);
        }
        $eid = (int)$t['EMPLOYEE_ID'];
        $status = (string)$t['EXEC_STATUS'];
        $uncertain = (int)$t['UNCERTAIN_EXTERNAL_OP'] === 1;
        $lines = [];
        if ($safeNotice !== '') {
            $lines[] = $safeNotice;
            $lines[] = '';
        }
        $lines[] = AiEmpBotText::b('📋 ' . AiEmpBotText::clean((string)$t['title'], 160));
        $lines[] = AiEmpBotText::clean(t('ai_employees_bot.task.meta', [
            'name' => self::employeeName($eid),
            'status' => AiEmpBotText::execLabel($status),
            'priority' => (string)(int)$t['PRIORITY'],
        ]));
        if ((int)$t['due_at'] > 0) {
            $lines[] = AiEmpBotText::clean(t('ai_employees_bot.task.due', ['when' => AiEmpBotText::when((int)$t['due_at'])]));
        }
        if (trim((string)$t['body_md']) !== '') {
            $lines[] = '';
            $lines[] = AiEmpBotText::clean((string)$t['body_md'], 700);
        }
        if ($status === 'waiting_event' && trim((string)$t['WAIT_EVENT_NOTE']) !== '') {
            $lines[] = '';
            $lines[] = '❓ ' . AiEmpBotText::b(AiEmpBotText::clean(t('ai_employees_bot.task.question')));
            $lines[] = AiEmpBotText::clean((string)$t['WAIT_EVENT_NOTE'], 800);
        }
        if ($uncertain) {
            $lines[] = '';
            $lines[] = '⚠️ ' . AiEmpBotText::clean(t('ai_employees_bot.task.uncertain_hint'));
        }
        $progress = trim((string)$t['PROGRESS_MD']);
        if ($progress !== '') {
            $lines[] = '';
            $lines[] = AiEmpBotText::b(AiEmpBotText::clean(t('ai_employees_bot.task.progress')));
            $lines[] = AiEmpBotText::clean(mb_strlen($progress, 'UTF-8') > 900 ? '…' . mb_substr($progress, -900, null, 'UTF-8') : $progress);
        }
        $kb = [];
        if ($uncertain) {
            $kb[] = [self::B('🔁 ' . t('ai_employees_bot.btn.retry'), 'tr', $taskId, 'r'), self::B('✅ ' . t('ai_employees_bot.btn.close_done'), 'tr', $taskId, 'c')];
        } elseif ($status === 'waiting_event') {
            $kb[] = [self::B('💬 ' . t('ai_employees_bot.btn.answer'), 'qa', $taskId)];
        }
        if (!in_array($status, ['done', 'cancelled'], true)) {
            $kb[] = [self::B('🚫 ' . t('ai_employees_bot.btn.cancel_task'), 'tc', $taskId)];
        }
        $kb[] = [self::B('‹ ' . t('ai_employees_bot.btn.back'), 't', $eid, '0'), self::B('👤 ' . self::employeeName($eid), 'e', $eid)];
        return self::screen(AiEmpBotText::join($lines), $kb);
    }

    /** @return array{text:string,markup:array<string,mixed>} */
    public static function journal(int $employeeId, int $page = 0): array
    {
        $all = AiEmpJournal::list($employeeId, 200);
        $pages = max(1, (int)ceil(count($all) / self::PAGE));
        $page = max(0, min($page, $pages - 1));
        $slice = array_slice($all, $page * self::PAGE, self::PAGE);
        $lines = [AiEmpBotText::b('📜 ' . AiEmpBotText::clean(t('ai_employees_bot.journal.title', ['name' => self::employeeName($employeeId)])))];
        $kb = [];
        if ($slice === []) {
            $lines[] = AiEmpBotText::clean(t('ai_employees_bot.journal.empty'));
        }
        foreach ($slice as $j) {
            $icon = (string)$j['ENTRY_TYPE'] === 'report' ? '📄' : ((string)$j['ENTRY_TYPE'] === 'help_request' ? '❓' : '•');
            $title = trim((string)$j['TITLE']) !== '' ? (string)$j['TITLE'] : (string)$j['ENTRY_TYPE'];
            $lines[] = $icon . ' ' . AiEmpBotText::when((int)$j['CREATED_AT']) . ' ' . AiEmpBotText::clean($title, 100);
            if ((string)$j['ENTRY_TYPE'] === 'report' || trim((string)$j['SUMMARY_MD']) !== '') {
                $kb[] = [self::B($icon . ' ' . AiEmpBotText::when((int)$j['CREATED_AT']) . ' ' . $title, 'jd', (int)$j['ID'])];
            }
        }
        $nav = [];
        if ($page > 0) {
            $nav[] = self::B('‹ ' . t('ai_employees_bot.btn.prev'), 'j', $employeeId, (string)($page - 1));
        }
        if ($page < $pages - 1) {
            $nav[] = self::B(t('ai_employees_bot.btn.next') . ' ›', 'j', $employeeId, (string)($page + 1));
        }
        if ($nav !== []) {
            $kb[] = $nav;
        }
        $kb[] = [self::B('‹ ' . t('ai_employees_bot.btn.back'), 'e', $employeeId), self::B('🔄 ' . t('ai_employees_bot.btn.refresh'), 'j', $employeeId, '0')];
        return self::screen(AiEmpBotText::join($lines), $kb);
    }

    /** @return array{text:string,markup:array<string,mixed>} */
    public static function journalEntry(int $journalId): array
    {
        $j = AiEmpJournal::find($journalId);
        if ($j === null) {
            return self::notice(AiEmpBotText::clean(t('ai_employees_bot.err.not_found')), 'l', 0);
        }
        $eid = (int)$j['EMPLOYEE_ID'];
        $lines = [
            AiEmpBotText::b('📄 ' . AiEmpBotText::clean((string)$j['TITLE'], 160)),
            AiEmpBotText::clean(self::employeeName($eid)) . ' · ' . AiEmpBotText::when((int)$j['CREATED_AT']),
            '',
            AiEmpBotText::clean((string)$j['SUMMARY_MD'], 3000),
        ];
        $kb = [];
        if ((int)$j['NEWS_ID'] > 0) {
            $row = self::taskByNews((int)$j['NEWS_ID'], $eid);
            if ($row !== null) {
                $kb[] = [self::B('📋 ' . t('ai_employees_bot.btn.task'), 'td', (int)$row['ID'])];
            }
        }
        $kb[] = [self::B('‹ ' . t('ai_employees_bot.btn.back'), 'j', $eid, '0'), self::B(t('ai_employees_bot.btn.home'), 'home')];
        return self::screen(AiEmpBotText::join($lines), $kb);
    }

    /** @return array<string,mixed>|null */
    private static function taskByNews(int $newsId, int $employeeId): ?array
    {
        $st = Database::pdo()->prepare('SELECT ID FROM base_ai_emp_task_leases WHERE NEWS_ID = ? AND EMPLOYEE_ID = ? LIMIT 1');
        $st->execute([$newsId, $employeeId]);
        $id = (int)$st->fetchColumn();
        return $id > 0 ? ['ID' => $id] : null;
    }

    /** @return array{text:string,markup:array<string,mixed>} */
    public static function inbox(int $employeeId = 0, string $safeNotice = ''): array
    {
        $in = self::inboxItems($employeeId);
        $lines = [];
        if ($safeNotice !== '') {
            $lines[] = $safeNotice;
            $lines[] = '';
        }
        $back = $employeeId > 0 ? ['e', $employeeId] : ['home', null];
        $lines[] = AiEmpBotText::b('📥 ' . AiEmpBotText::clean(t('ai_employees_bot.btn.inbox'))
            . ($employeeId > 0 ? ' · ' . AiEmpBotText::clean(self::employeeName($employeeId)) : ''));
        if ($in['pending'] < 1) {
            $lines[] = AiEmpBotText::clean(t('ai_employees_bot.inbox.empty'));
            return self::screen(AiEmpBotText::join($lines), [[
                self::B('‹ ' . t('ai_employees_bot.btn.back'), $back[0], $back[1]),
                self::B('🔄 ' . t('ai_employees_bot.btn.refresh'), 'in', $employeeId),
            ]]);
        }
        $kb = [];
        $shown = 0;
        $limit = 10;
        foreach ($in['approvals'] as $a) {
            if ($shown++ >= $limit) {
                break;
            }
            $cap = '📝 ' . AiEmpBotText::plain((string)$a['employee_name'], 20) . ': ' . (string)$a['TITLE'];
            $lines[] = '📝 ' . AiEmpBotText::clean(t('ai_employees_bot.inbox.approval', [
                'name' => AiEmpBotText::plain((string)$a['employee_name'], 30),
                'title' => AiEmpBotText::plain((string)$a['TITLE'], 90),
                'category' => AiEmpBotText::categoryLabel((string)$a['CATEGORY']),
            ]));
            $kb[] = [self::B($cap, 'ap', (int)$a['ID'])];
        }
        foreach ($in['questions'] as $q) {
            if ($shown++ >= $limit) {
                break;
            }
            $lines[] = '❓ ' . AiEmpBotText::clean(t('ai_employees_bot.inbox.question', [
                'name' => AiEmpBotText::plain((string)$q['employee_name'], 30),
                'question' => AiEmpBotText::plain((string)$q['WAIT_EVENT_NOTE'], 140),
            ]));
            $kb[] = [self::B('❓ ' . AiEmpBotText::plain((string)$q['employee_name'], 20) . ': ' . (string)$q['WAIT_EVENT_NOTE'], 'td', (int)$q['ID'])];
        }
        foreach ($in['uncertain'] as $u) {
            if ($shown++ >= $limit) {
                break;
            }
            $lines[] = '⚠️ ' . AiEmpBotText::clean(t('ai_employees_bot.inbox.uncertain', [
                'name' => AiEmpBotText::plain((string)$u['employee_name'], 30),
                'title' => AiEmpBotText::plain((string)$u['title'], 100),
            ]));
            $kb[] = [self::B('⚠️ ' . AiEmpBotText::plain((string)$u['employee_name'], 20) . ': ' . (string)$u['title'], 'td', (int)$u['ID'])];
        }
        if ($in['pending'] > $limit) {
            $lines[] = AiEmpBotText::clean(t('ai_employees_bot.inbox.more', ['n' => (string)($in['pending'] - $limit)]));
        }
        $kb[] = [self::B('‹ ' . t('ai_employees_bot.btn.back'), $back[0], $back[1]), self::B('🔄 ' . t('ai_employees_bot.btn.refresh'), 'in', $employeeId)];
        return self::screen(AiEmpBotText::join($lines), $kb);
    }

    /** @return array{text:string,markup:array<string,mixed>} */
    public static function approval(int $approvalId, string $safeNotice = ''): array
    {
        $a = AiEmpApprovals::findWithEmployee($approvalId);
        if ($a === null) {
            return self::notice(AiEmpBotText::clean(t('ai_employees_bot.err.not_found')), 'in', 0);
        }
        $lines = [];
        if ($safeNotice !== '') {
            $lines[] = $safeNotice;
            $lines[] = '';
        }
        $lines[] = AiEmpBotText::b('📝 ' . AiEmpBotText::clean((string)$a['TITLE'], 160));
        $lines[] = AiEmpBotText::clean(t('ai_employees_bot.approval.meta', [
            'name' => AiEmpBotText::plain((string)$a['employee_name'], 40),
            'category' => AiEmpBotText::categoryLabel((string)$a['CATEGORY']),
            'when' => AiEmpBotText::when((int)$a['CREATED_AT']),
        ]));
        $lines[] = '';
        $lines[] = AiEmpBotText::clean((string)$a['SUMMARY_MD'], 2800);
        $kb = [];
        if ((string)$a['STATUS'] === 'pending') {
            $kb[] = [self::B('✅ ' . t('ai_employees_bot.btn.approve'), 'ad', $approvalId, 'a'), self::B('❌ ' . t('ai_employees_bot.btn.reject'), 'ad', $approvalId, 'r')];
        } else {
            $lines[] = '';
            $lines[] = AiEmpBotText::clean(t('ai_employees_bot.approval.decided', ['status' => (string)$a['STATUS']]));
        }
        $kb[] = [self::B('‹ ' . t('ai_employees_bot.btn.back'), 'in', 0), self::B('👤 ' . AiEmpBotText::plain((string)$a['employee_name'], 24), 'e', (int)$a['EMPLOYEE_ID'])];
        return self::screen(AiEmpBotText::join($lines), $kb);
    }

    /** Free-text answer prompt for a waiting task. @return array{text:string,markup:array<string,mixed>} */
    public static function answerPrompt(int $taskId): array
    {
        $t = AiEmpTasks::findById($taskId);
        if ($t === null) {
            return self::notice(AiEmpBotText::clean(t('ai_employees_bot.err.task_not_found')), 'in', 0);
        }
        $lines = [
            AiEmpBotText::b('💬 ' . AiEmpBotText::clean(t('ai_employees_bot.answer.title', ['name' => self::employeeName((int)$t['EMPLOYEE_ID'])]))),
            AiEmpBotText::clean((string)$t['title'], 120),
            '',
            '❓ ' . AiEmpBotText::clean((string)$t['WAIT_EVENT_NOTE'], 800),
            '',
            AiEmpBotText::clean(t('ai_employees_bot.answer.hint')),
        ];
        return self::screen(AiEmpBotText::join($lines), [[self::B(t('ai_employees_bot.btn.cancel'), 'td', $taskId)]]);
    }

    /** @return array{text:string,markup:array<string,mixed>} */
    public static function cancelTaskPrompt(int $taskId): array
    {
        $t = AiEmpTasks::findById($taskId);
        if ($t === null) {
            return self::notice(AiEmpBotText::clean(t('ai_employees_bot.err.task_not_found')), 't', 0);
        }
        return self::screen(
            AiEmpBotText::join([
                AiEmpBotText::b('🚫 ' . AiEmpBotText::clean(t('ai_employees_bot.cancel.title'))),
                AiEmpBotText::clean((string)$t['title'], 160),
                '',
                AiEmpBotText::clean(t('ai_employees_bot.cancel.warn')),
            ]),
            [[self::B('🚫 ' . t('ai_employees_bot.btn.yes_cancel'), 'tcy', $taskId), self::B(t('ai_employees_bot.btn.cancel'), 'td', $taskId)]]
        );
    }

    /** @return array{text:string,markup:array<string,mixed>} */
    public static function emergencyPrompt(int $employeeId): array
    {
        return self::screen(
            AiEmpBotText::join([
                AiEmpBotText::b('🛑 ' . AiEmpBotText::clean(t('ai_employees_bot.stop.title', ['name' => self::employeeName($employeeId)]))),
                AiEmpBotText::clean(t('ai_employees_bot.stop.warn')),
            ]),
            [[self::B('🛑 ' . t('ai_employees_bot.btn.yes_stop'), 'esy', $employeeId), self::B(t('ai_employees_bot.btn.cancel'), 'e', $employeeId)]]
        );
    }

    /** Employees a manager's free text may be addressed to: own first, then unassigned, then everyone active. @return list<array<string,mixed>> */
    public static function chatTargets(int $managerUserId): array
    {
        $mine = [];
        $free = [];
        $all = [];
        foreach (AiEmpEmployees::list(['limit' => 200])['items'] as $e) {
            if (!in_array((string)$e['STATUS'], ['active', 'paused'], true)) {
                continue;
            }
            $all[] = $e;
            $m = (int)$e['MANAGER_USER_ID'];
            if ($m === $managerUserId) {
                $mine[] = $e;
            } elseif ($m === 0) {
                $free[] = $e;
            }
        }
        return $mine !== [] ? $mine : ($free !== [] ? $free : $all);
    }

    /** Entered chat mode: next messages go to the employee. @return array{text:string,markup:array<string,mixed>} */
    public static function chatPrompt(int $employeeId): array
    {
        return self::screen(
            AiEmpBotText::join([
                AiEmpBotText::b('💬 ' . AiEmpBotText::clean(t('ai_employees_bot.chat.title', ['name' => self::employeeName($employeeId)]))),
                AiEmpBotText::clean(t('ai_employees_bot.chat.hint')),
            ]),
            [
                [self::B('📋 ' . t('ai_employees_bot.btn.tasks'), 't', $employeeId, '0'), self::B('👤 ' . t('ai_employees_bot.btn.card'), 'e', $employeeId)],
                [self::B(t('ai_employees_bot.btn.chat_exit'), 'x')],
            ]
        );
    }

    /** The message was handed to the employee. @return array{text:string,markup:array<string,mixed>} */
    public static function chatSent(int $employeeId, int $taskId): array
    {
        return self::screen(
            AiEmpBotText::join([
                '✅ ' . AiEmpBotText::clean(t('ai_employees_bot.chat.sent', ['name' => self::employeeName($employeeId)])),
                AiEmpBotText::clean(t('ai_employees_bot.chat.sent_hint')),
            ]),
            [
                [self::B('📋 ' . t('ai_employees_bot.btn.message'), 'td', $taskId), self::B('👤 ' . t('ai_employees_bot.btn.card'), 'e', $employeeId)],
                [self::B(t('ai_employees_bot.btn.chat_exit'), 'x')],
            ]
        );
    }

    /** Who should get the pending text? @param list<array<string,mixed>> $employees @return array{text:string,markup:array<string,mixed>} */
    public static function chatPick(array $employees, string $text): array
    {
        $kb = [];
        foreach ($employees as $e) {
            $kb[] = [self::B(AiEmpBotText::statusIcon((string)$e['STATUS']) . ' ' . AiEmpBotText::name($e), 'cw', (int)$e['ID'])];
        }
        $kb[] = [self::B(t('ai_employees_bot.btn.cancel'), 'x')];
        return self::screen(
            AiEmpBotText::join([
                AiEmpBotText::b('💬 ' . AiEmpBotText::clean(t('ai_employees_bot.chat.pick'))),
                '«' . AiEmpBotText::clean($text, 300) . '»',
            ]),
            $kb
        );
    }

    /** Employee picker for the «give task» wizard. @return array{text:string,markup:array<string,mixed>} */
    public static function givePick(): array
    {
        $kb = [];
        foreach (AiEmpEmployees::list(['limit' => 200])['items'] as $e) {
            if (in_array((string)$e['STATUS'], ['active', 'paused'], true)) {
                $kb[] = [self::B(AiEmpBotText::statusIcon((string)$e['STATUS']) . ' ' . AiEmpBotText::name($e), 'g', (int)$e['ID'])];
            }
        }
        if ($kb === []) {
            return self::notice(AiEmpBotText::clean(t('ai_employees_bot.list.empty')));
        }
        $kb[] = [self::B(t('ai_employees_bot.btn.cancel'), 'x')];
        return self::screen(AiEmpBotText::b('➕ ' . AiEmpBotText::clean(t('ai_employees_bot.give.pick'))), $kb);
    }

    /** @return array{text:string,markup:array<string,mixed>} */
    public static function giveTitlePrompt(int $employeeId): array
    {
        return self::screen(
            AiEmpBotText::join([
                AiEmpBotText::b('➕ ' . AiEmpBotText::clean(t('ai_employees_bot.give.title', ['name' => self::employeeName($employeeId)]))),
                AiEmpBotText::clean(t('ai_employees_bot.give.ask_title')),
            ]),
            [[self::B(t('ai_employees_bot.btn.cancel'), 'e', $employeeId)]]
        );
    }

    /** @return array{text:string,markup:array<string,mixed>} */
    public static function giveBodyPrompt(int $employeeId, string $title): array
    {
        return self::screen(
            AiEmpBotText::join([
                AiEmpBotText::b('➕ ' . AiEmpBotText::clean($title, 160)),
                AiEmpBotText::clean(t('ai_employees_bot.give.ask_body')),
            ]),
            [[self::B(t('ai_employees_bot.btn.skip_body'), 'gs', $employeeId)], [self::B(t('ai_employees_bot.btn.cancel'), 'e', $employeeId)]]
        );
    }

    /** @return array{text:string,markup:array<string,mixed>} */
    public static function giveConfirm(int $employeeId, string $title, string $body): array
    {
        $lines = [
            AiEmpBotText::b('➕ ' . AiEmpBotText::clean(t('ai_employees_bot.give.confirm', ['name' => self::employeeName($employeeId)]))),
            AiEmpBotText::b(AiEmpBotText::clean($title, 160)),
        ];
        if (trim($body) !== '') {
            $lines[] = AiEmpBotText::clean($body, 1500);
        }
        return self::screen(AiEmpBotText::join($lines), [
            [self::B('✅ ' . t('ai_employees_bot.btn.create'), 'gc', $employeeId, 'n'), self::B('🔥 ' . t('ai_employees_bot.btn.create_urgent'), 'gc', $employeeId, 'u')],
            [self::B(t('ai_employees_bot.btn.cancel'), 'e', $employeeId)],
        ]);
    }
}
