<?php
declare(strict_types=1);

/**
 * BotPlugins handler of the manager bot (DM only): routes `aie:*` callbacks and the free-text steps
 * of the «answer» and «give task» wizards. Every update is re-authorized (ai_employees.manage via
 * Auth::runAs) and every write goes through AiEmpManage, so the web card and the bot share one rule set.
 */
final class AiEmpBotPlugin
{
    public const ID = 'ai_employees_bot';
    /** Free-text step lifetime. */
    public const STATE_TTL = 1800;
    public const ANSWER_MAX = 500;

    public static function register(): void
    {
        if (!class_exists('BotPlugins', false)) {
            return;
        }
        BotPlugins::register(self::ID, [
            'module' => self::ID,
            'label' => 'ai_employees_bot.plugin',
            'priority' => 35,
            'audiences' => ['staff'],
            'purpose' => AiEmpBotConfig::PURPOSE,
            'cabinet_buttons' => [self::class, 'cabinetButtons'],
            'handle_callback' => [self::class, 'handleCallback'],
            'handle_text' => [self::class, 'handleText'],
        ]);
    }

    /** Cabinet entry for staff who may manage employees. @param array<string,mixed> $ctx */
    public static function cabinetButtons(array $ctx): array
    {
        $uid = AiEmpBotAccess::userId($ctx);
        if ($uid < 1 || !AiEmpBotAccess::canManage($uid)) {
            return [];
        }
        return [[AiEmpBotText::btn('🤖 ' . t('ai_employees_bot.btn.cabinet'), AiEmpBotCallback::build('home'))]];
    }

    /** @param array<string,mixed> $ctx */
    public static function handleCallback(array $ctx): ?bool
    {
        $p = AiEmpBotCallback::parse((string)($ctx['callback_data'] ?? ''));
        if ($p === null) {
            return null;
        }
        if ((string)($ctx['callback_id'] ?? '') !== '' && class_exists('BotClient', false)) {
            BotClient::answerCallback((string)$ctx['platform'], (string)$ctx['token'], (string)$ctx['callback_id']);
        }
        $screen = self::guarded($ctx, static function (int $uid) use ($ctx, $p): array {
            return self::route($ctx, $uid, $p);
        });
        AiEmpBotDebugLog::flushDue();
        BotClient::replyUi($ctx, $screen['text'], $screen['markup'], 'HTML');
        return true;
    }

    /** @param array<string,mixed> $ctx */
    public static function handleText(array $ctx): ?bool
    {
        $text = trim((string)($ctx['text'] ?? ''));
        if ($text === '') {
            return null;
        }
        $state = self::state($ctx);
        // Free text outside a wizard is a chat message to the employee, but only on a bot dedicated to this
        // purpose: on the generic staff bot other plugins (assistant…) own plain text.
        if ($state === null && (!self::isDedicated($ctx) || self::isCommand($text))) {
            return null;
        }
        $screen = self::guarded($ctx, static function (int $uid) use ($ctx, $state, $text): array {
            return $state !== null ? self::onText($ctx, $uid, $state, $text) : self::onFreeText($ctx, $uid, $text);
        });
        AiEmpBotDebugLog::flushDue();
        BotClient::replyUi($ctx, $screen['text'], $screen['markup'], 'HTML');
        return true;
    }

    /**
     * Authorization + error mapping around a screen producer.
     *
     * @param array<string,mixed> $ctx
     * @return array{text:string,markup:array<string,mixed>}
     */
    private static function guarded(array $ctx, callable $produce): array
    {
        $uid = AiEmpBotAccess::userId($ctx);
        try {
            [$ok, $screen] = AiEmpBotAccess::run($uid, static function () use ($produce, $uid) {
                return $produce($uid);
            });
        } catch (AiEmpException $e) {
            return AiEmpBotScreens::notice(self::errorText($e->codeName));
        } catch (Throwable $e) {
            error_log('[ai_employees_bot] ' . $e->getMessage());
            return AiEmpBotScreens::notice(self::errorText('internal_error'));
        }
        if (!$ok || !is_array($screen)) {
            self::clearState($ctx);
            return ['text' => AiEmpBotText::clean(t('ai_employees_bot.err.forbidden')), 'markup' => ['inline_keyboard' => []]];
        }
        return $screen;
    }

    private static function errorText(string $code): string
    {
        $key = 'ai_employees_bot.err.' . $code;
        $msg = t($key);
        return '⚠️ ' . AiEmpBotText::clean($msg !== $key ? $msg : t('ai_employees_bot.err.generic', ['code' => $code]));
    }

    // ---- routing -----------------------------------------------------------------------------

    /**
     * @param array<string,mixed> $ctx
     * @param array{action:string,n:int,x:string} $p
     * @return array{text:string,markup:array<string,mixed>}
     */
    private static function route(array $ctx, int $uid, array $p): array
    {
        // Any button press abandons a half-typed answer / task, except the wizard's own confirm buttons.
        if (!in_array($p['action'], ['gs', 'gc', 'cw'], true)) {
            self::clearState($ctx);
        }
        $n = $p['n'];
        try {
            switch ($p['action']) {
                case 'home':
                case 'x':
                    return AiEmpBotScreens::home('', $uid);
                case 'l':
                    return AiEmpBotScreens::employees($n);
                case 'e':
                    return AiEmpBotScreens::employee($n);
                case 't':
                    return AiEmpBotScreens::tasks($n, (int)$p['x']);
                case 'td':
                    return AiEmpBotScreens::task($n);
                case 'j':
                    return AiEmpBotScreens::journal($n, (int)$p['x']);
                case 'jd':
                    return AiEmpBotScreens::journalEntry($n);
                case 'in':
                    return AiEmpBotScreens::inbox($n);
                case 'ap':
                    return AiEmpBotScreens::approval($n);
                case 'ad':
                    return self::decideApproval($ctx, $uid, $n, $p['x']);
                case 'qa':
                    return self::askAnswer($ctx, $n);
                case 'tr':
                    return self::resolveUncertain($ctx, $uid, $n, $p['x']);
                case 'tc':
                    return AiEmpBotScreens::cancelTaskPrompt($n);
                case 'tcy':
                    return self::cancelTask($ctx, $uid, $n);
                case 'st':
                    return self::setStatus($ctx, $uid, $n, $p['x']);
                case 'es':
                    return AiEmpBotScreens::emergencyPrompt($n);
                case 'esy':
                    return self::emergencyStop($ctx, $uid, $n);
                case 'g':
                case 'gs':
                case 'gc':
                    // Give-task wizard removed: assign with «Прими задачу …» on the dedicated bot.
                    return AiEmpBotScreens::home(
                        'ℹ️ ' . AiEmpBotText::clean(t('ai_employees_bot.give.retired')),
                        $uid
                    );
                case 'dlog':
                    return self::debugToggle($uid, $n === 1);
                case 'c':
                    return self::chatStart($ctx, $n);
                case 'cw':
                    return self::chatSendPending($ctx, $uid, $n);
            }
        } catch (AiEmpException $e) {
            return self::failScreen($e, $p);
        }
        return AiEmpBotScreens::home();
    }

    /**
     * Domain error as a notice on top of the most relevant screen.
     *
     * @param array{action:string,n:int,x:string} $p
     * @return array{text:string,markup:array<string,mixed>}
     */
    private static function failScreen(AiEmpException $e, array $p): array
    {
        $msg = self::errorText($e->codeName);
        switch ($p['action']) {
            case 'ad':
                return AiEmpBotScreens::approval($p['n'], $msg);
            case 'tr':
            case 'tcy':
            case 'qa':
                return AiEmpBotScreens::task($p['n'], $msg);
            case 'st':
            case 'esy':
            case 'gc':
            case 'gs':
            case 'c':
            case 'cw':
                return AiEmpBotScreens::employee($p['n'], $msg);
        }
        return AiEmpBotScreens::notice($msg);
    }

    // ---- actions -----------------------------------------------------------------------------

    /** @return array{text:string,markup:array<string,mixed>} */
    private static function decideApproval(array $ctx, int $uid, int $approvalId, string $x): array
    {
        $a = AiEmpApprovals::find($approvalId);
        if ($a === null) {
            throw new AiEmpException('approval_not_found', 404);
        }
        $eid = (int)$a['EMPLOYEE_ID'];
        $approve = $x === 'a';
        AiEmpManage::handle($eid, 'approval_decide', ['approval_id' => $approvalId, 'decision' => $approve ? 'approve' : 'reject']);
        self::audit($ctx, $uid, $eid, $approve ? 'approval approved' : 'approval rejected', (string)$a['TITLE']);
        $note = ($approve ? '✅ ' : '❌ ') . AiEmpBotText::clean(t($approve ? 'ai_employees_bot.done.approved' : 'ai_employees_bot.done.rejected'));
        return AiEmpBotScreens::inbox(0, $note);
    }

    /** @return array{text:string,markup:array<string,mixed>} */
    private static function askAnswer(array $ctx, int $taskId): array
    {
        $t = AiEmpTasks::findById($taskId);
        if ($t === null) {
            throw new AiEmpException('task_not_found', 404);
        }
        if ((string)$t['EXEC_STATUS'] !== 'waiting_event') {
            throw new AiEmpException('task_not_waiting', 409);
        }
        self::setState($ctx, 'answer', ['tid' => $taskId]);
        return AiEmpBotScreens::answerPrompt($taskId);
    }

    /** @return array{text:string,markup:array<string,mixed>} */
    private static function resolveUncertain(array $ctx, int $uid, int $taskId, string $x): array
    {
        $t = AiEmpTasks::findById($taskId);
        if ($t === null) {
            throw new AiEmpException('task_not_found', 404);
        }
        $eid = (int)$t['EMPLOYEE_ID'];
        $retry = $x === 'r';
        AiEmpManage::handle($eid, 'task_resolve', ['task_id' => $taskId, 'resolution' => $retry ? 'retry' : 'close']);
        self::audit($ctx, $uid, $eid, 'uncertain op ' . ($retry ? 'retry' : 'closed'), (string)$t['title'], (int)$t['NEWS_ID']);
        return AiEmpBotScreens::task($taskId, '✅ ' . AiEmpBotText::clean(t($retry ? 'ai_employees_bot.done.retry' : 'ai_employees_bot.done.closed')));
    }

    /** @return array{text:string,markup:array<string,mixed>} */
    private static function cancelTask(array $ctx, int $uid, int $taskId): array
    {
        $t = AiEmpTasks::findById($taskId);
        if ($t === null) {
            throw new AiEmpException('task_not_found', 404);
        }
        $eid = (int)$t['EMPLOYEE_ID'];
        AiEmpManage::handle($eid, 'task_cancel', ['task_id' => $taskId, 'reason' => 'cancelled via ' . self::platformName($ctx) . ' bot']);
        self::audit($ctx, $uid, $eid, 'task cancelled', (string)$t['title'], (int)$t['NEWS_ID']);
        return AiEmpBotScreens::task($taskId, '🚫 ' . AiEmpBotText::clean(t('ai_employees_bot.done.cancelled')));
    }

    /** @return array{text:string,markup:array<string,mixed>} */
    private static function setStatus(array $ctx, int $uid, int $eid, string $x): array
    {
        $status = $x === 'p' ? 'paused' : 'active';
        AiEmpManage::handle($eid, 'status', ['status' => $status, 'note' => 'via ' . self::platformName($ctx) . ' bot']);
        AiEmpBotScreens::forgetNames();
        return AiEmpBotScreens::employee($eid, '✅ ' . AiEmpBotText::clean(t($status === 'paused' ? 'ai_employees_bot.done.paused' : 'ai_employees_bot.done.resumed')));
    }

    /** @return array{text:string,markup:array<string,mixed>} */
    private static function emergencyStop(array $ctx, int $uid, int $eid): array
    {
        AiEmpManage::handle($eid, 'emergency_stop', []);
        self::audit($ctx, $uid, $eid, 'emergency stop', 'tokens revoked');
        return AiEmpBotScreens::employee($eid, '🛑 ' . AiEmpBotText::clean(t('ai_employees_bot.done.stopped')));
    }

    /** Pause / resume the debug chat trail. @return array{text:string,markup:array<string,mixed>} */
    private static function debugToggle(int $uid, bool $resume): array
    {
        AiEmpBotDebugLog::setPaused($uid, !$resume);
        $msg = $resume
            ? '▶️ ' . AiEmpBotText::clean(t('ai_employees_bot.debug.resumed'))
            : '⏹ ' . AiEmpBotText::clean(t('ai_employees_bot.debug.stopped'));
        return AiEmpBotScreens::home($msg, $uid);
    }

    // ---- free text ---------------------------------------------------------------------------

    /**
     * @param array<string,mixed> $ctx
     * @param array{mode:string,data:array<string,mixed>} $state
     * @return array{text:string,markup:array<string,mixed>}
     */
    private static function onText(array $ctx, int $uid, array $state, string $text): array
    {
        if (preg_match('/^\/?' . I18n::wordsRe('ai_employees_bot.words.cancel') . '$/iu', $text) === 1) {
            self::clearState($ctx);
            return AiEmpBotScreens::home('', $uid);
        }
        $mode = $state['mode'];
        try {
            if ($mode === 'answer') {
                return self::onAnswerText($ctx, $uid, (int)($state['data']['tid'] ?? 0), $text);
            }
            if ($mode === 'chat') {
                return self::chatSend($ctx, $uid, (int)($state['data']['eid'] ?? 0), $text);
            }
            if ($mode === 'chat_pick') {
                // Typing again replaces the pending message; the buttons pick the addressee.
                self::setState($ctx, 'chat_pick', ['text' => AiEmpBotText::plain($text, AiEmpTasks::CHAT_TEXT_MAX)]);
                return AiEmpBotScreens::chatPick(AiEmpBotScreens::chatTargets($uid), $text);
            }
        } catch (AiEmpException $e) {
            return AiEmpBotScreens::notice(self::errorText($e->codeName));
        }
        // Stale give_* wizard state: abandon and treat as free text on a dedicated bot.
        self::clearState($ctx);
        return self::onFreeText($ctx, $uid, $text);
    }

    /** @return array{text:string,markup:array<string,mixed>} */
    private static function onAnswerText(array $ctx, int $uid, int $taskId, string $text): array
    {
        $t = AiEmpTasks::findById($taskId);
        if ($t === null) {
            self::clearState($ctx);
            throw new AiEmpException('task_not_found', 404);
        }
        if (mb_strlen($text, 'UTF-8') > self::ANSWER_MAX) {
            // Keep the state: the manager just retypes a shorter answer.
            return AiEmpBotScreens::notice(
                '⚠️ ' . AiEmpBotText::clean(t('ai_employees_bot.err.answer_too_long', ['max' => (string)self::ANSWER_MAX])),
                'td',
                $taskId
            );
        }
        $eid = (int)$t['EMPLOYEE_ID'];
        try {
            AiEmpManage::handle($eid, 'task_answer', ['task_id' => $taskId, 'answer' => $text]);
        } catch (AiEmpException $e) {
            if ($e->codeName !== 'secret_detected') {
                self::clearState($ctx);
            }
            throw $e;
        }
        self::clearState($ctx);
        self::audit($ctx, $uid, $eid, 'question answered', (string)$t['title'], (int)$t['NEWS_ID']);
        return AiEmpBotScreens::task($taskId, '✅ ' . AiEmpBotText::clean(t('ai_employees_bot.done.answered')));
    }

    // ---- chat with an employee ---------------------------------------------------------------

    /** True when this update came through a dedicated bot pinned to our purpose (not a generic one). @param array<string,mixed> $ctx */
    private static function isDedicated(array $ctx): bool
    {
        $code = (string)($ctx['bot'] ?? '');
        if ($code === '' || !class_exists('BotRegistry', false) || BotRegistry::isLegacyCode($code)) {
            return false;
        }
        $channel = BotRegistry::channel($code, (string)($ctx['platform'] ?? ''));
        return $channel !== null && !BotRegistry::isGeneric($channel);
    }

    /** `/something` is a bot command, never a message for the employee. */
    private static function isCommand(string $text): bool
    {
        return $text[0] === '/';
    }

    /**
     * Free text outside any wizard on the dedicated bot.
     * Exclusive (one chat target): always that employee — «Прими задачу …» / «Take task …» creates a
     * task, everything else is chat_send. Several targets → ask who (text waits in chat_pick).
     *
     * @param array<string,mixed> $ctx
     * @return array{text:string,markup:array<string,mixed>}
     */
    private static function onFreeText(array $ctx, int $uid, string $text): array
    {
        $targets = AiEmpBotScreens::chatTargets($uid);
        if ($targets === []) {
            return AiEmpBotScreens::notice(AiEmpBotText::clean(t('ai_employees_bot.list.empty')));
        }
        if (count($targets) === 1) {
            try {
                $eid = (int)$targets[0]['ID'];
                $task = self::parseTaskCommand($text);
                if ($task !== null) {
                    return self::assignTask($ctx, $uid, $eid, $task['title'], $task['body']);
                }
                return self::chatSend($ctx, $uid, $eid, $text);
            } catch (AiEmpException $e) {
                return AiEmpBotScreens::notice(self::errorText($e->codeName));
            }
        }
        $task = self::parseTaskCommand($text);
        if ($task !== null) {
            // Multi-employee: stash as a pending assign (reuse chat_pick UI with a marker).
            self::setState($ctx, 'chat_pick', [
                'text' => AiEmpBotText::plain($text, AiEmpTasks::CHAT_TEXT_MAX),
                'as_task' => 1,
                'title' => $task['title'],
                'body' => $task['body'],
            ]);
            return AiEmpBotScreens::chatPick($targets, $text);
        }
        self::setState($ctx, 'chat_pick', ['text' => AiEmpBotText::plain($text, AiEmpTasks::CHAT_TEXT_MAX)]);
        return AiEmpBotScreens::chatPick($targets, $text);
    }

    /**
     * @return array{title:string,body:string}|null
     */
    private static function parseTaskCommand(string $text): ?array
    {
        if (preg_match('/^' . I18n::wordsRe('ai_employees_bot.words.take_task') . '\s*[:：\-–—]?\s*(.+)$/isu', trim($text), $m) !== 1) {
            return null;
        }
        $rest = trim($m[1]);
        if ($rest === '') {
            return null;
        }
        $parts = preg_split('/\R/u', $rest, 2) ?: [$rest];
        $title = AiEmpBotText::plain((string)$parts[0], 200);
        $body = isset($parts[1]) ? AiEmpBotText::plain((string)$parts[1], 3500) : '';
        if ($title === '') {
            return null;
        }
        return ['title' => $title, 'body' => $body];
    }

    /** @return array{text:string,markup:array<string,mixed>} */
    private static function assignTask(array $ctx, int $uid, int $eid, string $title, string $body): array
    {
        $emp = AiEmpEmployees::find($eid);
        if ($emp === null) {
            throw new AiEmpException('not_found', 404);
        }
        $res = AiEmpTasks::create($emp, [
            'title' => $title,
            'body_md' => $body,
            'priority' => 50,
            'source' => 'manager_bot',
        ], $uid);
        self::clearState($ctx);
        self::audit($ctx, $uid, $eid, 'task assigned', $title, (int)$res['news_id']);
        return AiEmpBotScreens::task((int)$res['task_id'], '✅ ' . AiEmpBotText::clean(t('ai_employees_bot.done.created')));
    }

    /** «Write» button on the card: the next messages go to this employee. @return array{text:string,markup:array<string,mixed>} */
    private static function chatStart(array $ctx, int $eid): array
    {
        $emp = AiEmpEmployees::find($eid);
        if ($emp === null) {
            throw new AiEmpException('not_found', 404);
        }
        self::setState($ctx, 'chat', ['eid' => $eid]);
        return AiEmpBotScreens::chatPrompt($eid);
    }

    /** One message to the employee; stays in chat mode so follow-ups need no buttons. @return array{text:string,markup:array<string,mixed>} */
    private static function chatSend(array $ctx, int $uid, int $eid, string $text): array
    {
        $res = AiEmpManage::handle($eid, 'chat_send', ['text' => AiEmpBotText::plain($text, AiEmpTasks::CHAT_TEXT_MAX)]);
        self::setState($ctx, 'chat', ['eid' => $eid]);
        return AiEmpBotScreens::chatSent($eid, (int)($res['task_id'] ?? 0));
    }

    /** Employee picked for the pending text (or pending «Прими задачу»). @return array{text:string,markup:array<string,mixed>} */
    private static function chatSendPending(array $ctx, int $uid, int $eid): array
    {
        $st = self::state($ctx);
        $text = (string)($st['data']['text'] ?? '');
        if ($st === null || $st['mode'] !== 'chat_pick' || $text === '') {
            throw new AiEmpException('session_expired', 410);
        }
        if (!empty($st['data']['as_task'])) {
            return self::assignTask(
                $ctx,
                $uid,
                $eid,
                (string)($st['data']['title'] ?? ''),
                (string)($st['data']['body'] ?? '')
            );
        }
        return self::chatSend($ctx, $uid, $eid, $text);
    }

    // ---- state / audit helpers ---------------------------------------------------------------

    /** @param array<string,mixed> $ctx */
    private static function source(array $ctx): int
    {
        return BotLinksRepository::audienceToSource((string)($ctx['audience'] ?? 'staff'));
    }

    /**
     * Pending free-text step of this chat, only when it belongs to this module, to the same bot and is fresh.
     *
     * @param array<string,mixed> $ctx
     * @return array{mode:string,data:array<string,mixed>}|null
     */
    private static function state(array $ctx): ?array
    {
        if (!class_exists('BotChatState', false)) {
            return null;
        }
        $st = BotChatState::get(self::source($ctx), (string)($ctx['platform'] ?? ''), (string)($ctx['chat_id'] ?? ''));
        if ($st === null || $st['module_id'] !== self::ID || !BotChatState::isFresh($st, self::STATE_TTL)) {
            return null;
        }
        if ((string)($st['data']['bot'] ?? '') !== (string)($ctx['bot'] ?? '')) {
            return null;
        }
        return ['mode' => $st['mode'], 'data' => $st['data']];
    }

    /** @param array<string,mixed> $ctx @param array<string,mixed> $data */
    private static function setState(array $ctx, string $mode, array $data): void
    {
        if (!class_exists('BotChatState', false)) {
            return;
        }
        $data['bot'] = (string)($ctx['bot'] ?? '');
        BotChatState::set(self::source($ctx), (string)($ctx['platform'] ?? ''), (string)($ctx['chat_id'] ?? ''), self::ID, $mode, $data);
    }

    /** Clears only our own step: another module's text FSM must survive. @param array<string,mixed> $ctx */
    private static function clearState(array $ctx): void
    {
        if (!class_exists('BotChatState', false)) {
            return;
        }
        $source = self::source($ctx);
        $platform = (string)($ctx['platform'] ?? '');
        $chat = (string)($ctx['chat_id'] ?? '');
        $st = BotChatState::get($source, $platform, $chat);
        if ($st !== null && $st['module_id'] === self::ID) {
            BotChatState::clear($source, $platform, $chat);
        }
    }

    /** @param array<string,mixed> $ctx */
    private static function platformName(array $ctx): string
    {
        return (string)($ctx['platform'] ?? '') === 'max' ? 'Max' : 'Telegram';
    }

    /** Journal trace of a write made from a chat (the domain call already journals the change itself). @param array<string,mixed> $ctx */
    private static function audit(array $ctx, int $uid, int $eid, string $what, string $detail, int $newsId = 0): void
    {
        AiEmpJournal::add($eid, 'state_note', 'Via ' . self::platformName($ctx) . ' bot: ' . $what, $detail, '', $newsId, $uid);
    }
}
