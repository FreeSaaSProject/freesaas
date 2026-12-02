<?php
declare(strict_types=1);

/**
 * Pushes to managers: EventBus listeners for employee events + the daily digest. Delivery goes through
 * the bots queue (BotSend) in direct mode on the bot that serves purpose `ai_employees`, so the
 * dedicated bot is used when pinned and the generic staff bot otherwise.
 */
final class AiEmpBotPush
{
    /** @param mixed $payload @return mixed */
    public static function onApprovalRequested($payload)
    {
        if (!is_array($payload) || !AiEmpBotConfig::flag('push_approval') || (string)($payload['status'] ?? 'pending') !== 'pending') {
            return $payload;
        }
        self::guard(static function () use ($payload): void {
            $eid = (int)($payload['employee_id'] ?? 0);
            $aid = (int)($payload['approval_id'] ?? 0);
            $text = AiEmpBotText::join([
                AiEmpBotText::b('📝 ' . AiEmpBotText::clean(t('ai_employees_bot.push.approval'))),
                AiEmpBotText::clean(t('ai_employees_bot.approval.meta', [
                    'name' => self::name($eid),
                    'category' => AiEmpBotText::categoryLabel((string)($payload['category'] ?? 'other')),
                    'when' => AiEmpBotText::when(time()),
                ])),
                AiEmpBotText::b(AiEmpBotText::clean((string)($payload['title'] ?? ''), 160)),
                AiEmpBotText::clean((string)($payload['summary'] ?? ''), 500),
            ]);
            $rows = [
                [AiEmpBotText::btn('✅ ' . t('ai_employees_bot.btn.approve'), AiEmpBotCallback::build('ad', $aid, 'a')),
                 AiEmpBotText::btn('❌ ' . t('ai_employees_bot.btn.reject'), AiEmpBotCallback::build('ad', $aid, 'r'))],
                [AiEmpBotText::btn('📂 ' . t('ai_employees_bot.btn.open'), AiEmpBotCallback::build('ap', $aid))],
            ];
            $adminUrl = class_exists('EntityLinks', false)
                ? EntityLinks::adminUrl('ai_employees', 'approval', $aid)
                : '';
            if ($adminUrl === '' && class_exists('EntityLinks', false)) {
                $adminUrl = EntityLinks::adminUrl('ai_employees', 'card', $eid);
            }
            // Optional draft deep-link from outreach payload.
            $draftUrl = '';
            if (class_exists('EntityLinks', false) && class_exists('AiEmpApprovals', false) && $aid > 0) {
                $appr = AiEmpApprovals::find($aid);
                if ($appr !== null) {
                    $decoded = json_decode((string)($appr['PAYLOAD_JSON'] ?? ''), true);
                    if (is_array($decoded) && ($decoded['kind'] ?? '') === 'mail_draft') {
                        $draftUrl = EntityLinks::adminUrl('mail', 'draft', (int)($decoded['draft_id'] ?? 0));
                    }
                }
            }
            $linkRow = [];
            if ($adminUrl !== '') {
                $linkRow[] = AiEmpBotText::btnUrl('🔗 ' . t('ai_employees_bot.btn.open_web'), $adminUrl);
            }
            if ($draftUrl !== '') {
                $linkRow[] = AiEmpBotText::btnUrl('✉️ ' . t('ai_employees_bot.btn.open_draft'), $draftUrl);
            }
            if ($linkRow !== []) {
                $rows[] = $linkRow;
            }
            self::toManagers($eid, 'ap' . $aid, $text, $rows);
        });
        return $payload;
    }

    /** Employee question (reason question|journal) or an uncertain external operation. @param mixed $payload @return mixed */
    public static function onHelpRequested($payload)
    {
        if (!is_array($payload) || !AiEmpBotConfig::flag('push_help')) {
            return $payload;
        }
        self::guard(static function () use ($payload): void {
            $eid = (int)($payload['employee_id'] ?? 0);
            $tid = (int)($payload['task_id'] ?? 0);
            $reason = (string)($payload['reason'] ?? '');
            $title = (string)($payload['title'] ?? '');
            $uncertain = $reason === 'uncertain_external_op';
            $lines = [
                AiEmpBotText::b(($uncertain ? '⚠️ ' : '❓ ') . AiEmpBotText::clean(t(
                    $uncertain ? 'ai_employees_bot.push.uncertain' : 'ai_employees_bot.push.question',
                    ['name' => self::name($eid)]
                ))),
                AiEmpBotText::clean($title, 160),
            ];
            if (!$uncertain && trim((string)($payload['question'] ?? '')) !== '') {
                $lines[] = AiEmpBotText::clean((string)$payload['question'], 600);
            }
            if ($uncertain) {
                $lines[] = AiEmpBotText::clean(t('ai_employees_bot.task.uncertain_hint'));
            }
            $rows = [];
            if ($tid > 0 && $uncertain) {
                $rows[] = [AiEmpBotText::btn('🔁 ' . t('ai_employees_bot.btn.retry'), AiEmpBotCallback::build('tr', $tid, 'r')),
                           AiEmpBotText::btn('✅ ' . t('ai_employees_bot.btn.close_done'), AiEmpBotCallback::build('tr', $tid, 'c'))];
            } elseif ($tid > 0) {
                $rows[] = [AiEmpBotText::btn('💬 ' . t('ai_employees_bot.btn.answer'), AiEmpBotCallback::build('qa', $tid))];
            }
            $rows[] = [$tid > 0
                ? AiEmpBotText::btn('📋 ' . t('ai_employees_bot.btn.task'), AiEmpBotCallback::build('td', $tid))
                : AiEmpBotText::btn('👤 ' . t('ai_employees_bot.btn.card'), AiEmpBotCallback::build('e', $eid))];
            self::toManagers($eid, 'h' . $tid . substr($reason, 0, 1) . ($tid > 0 ? '' : (string)crc32($title)), AiEmpBotText::join($lines), $rows);
        });
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onReportAdded($payload)
    {
        if (!is_array($payload) || !AiEmpBotConfig::flag('push_report')) {
            return $payload;
        }
        self::guard(static function () use ($payload): void {
            $eid = (int)($payload['employee_id'] ?? 0);
            $jid = (int)($payload['journal_id'] ?? 0);
            $text = AiEmpBotText::join([
                AiEmpBotText::b('📄 ' . AiEmpBotText::clean(t('ai_employees_bot.push.report', ['name' => self::name($eid)]))),
                AiEmpBotText::clean((string)($payload['title'] ?? ''), 160),
                AiEmpBotText::clean((string)($payload['summary'] ?? ''), 500),
            ]);
            self::toManagers($eid, 'r' . $jid, $text, [[AiEmpBotText::btn('📄 ' . t('ai_employees_bot.btn.open'), AiEmpBotCallback::build('jd', $jid))]]);
        });
        return $payload;
    }

    /** The employee answered a manager's chat message: delivered to that manager only. @param mixed $payload @return mixed */
    public static function onChatReply($payload)
    {
        if (!is_array($payload)) {
            return $payload;
        }
        self::guard(static function () use ($payload): void {
            $eid = (int)($payload['employee_id'] ?? 0);
            $tid = (int)($payload['task_id'] ?? 0);
            $uid = (int)($payload['manager_user_id'] ?? 0);
            $body = AiEmpBotText::clean((string)($payload['text'] ?? ''), 3300);
            $text = AiEmpBotText::join([
                AiEmpBotText::b('💬 ' . AiEmpBotText::clean(self::name($eid))),
                $body !== '' ? $body : AiEmpBotText::clean(t('ai_employees_bot.push.chat_empty')),
            ]);
            $rows = [[
                AiEmpBotText::btn('💬 ' . t('ai_employees_bot.btn.chat_reply'), AiEmpBotCallback::build('c', $eid)),
                AiEmpBotText::btn('📋 ' . t('ai_employees_bot.btn.message'), AiEmpBotCallback::build('td', $tid)),
            ]];
            $cardUrl = class_exists('EntityLinks', false)
                ? EntityLinks::adminUrl('ai_employees', 'card', $eid)
                : '';
            if ($cardUrl !== '') {
                $rows[] = [AiEmpBotText::btnUrl('🔗 ' . t('ai_employees_bot.btn.open_web'), $cardUrl)];
            }
            // Prefer absolute https links already present in result_md for a Max url button.
            if (preg_match('#https?://[^\s)\]<>"\']+#u', (string)($payload['text'] ?? ''), $m)) {
                $rows[] = [AiEmpBotText::btnUrl('🔗 ' . t('ai_employees_bot.btn.open_link'), $m[0])];
            }
            if ($uid < 1 || !self::send($uid, $text, $rows, 'aie:cr' . $tid)) {
                // Asker has no linked chat any more: fall back to the employee's managers so the answer is not lost.
                self::toManagers($eid, 'cr' . $tid, $text, $rows);
            }
        });
        return $payload;
    }

    /** Status changes by someone else (the actor already sees the result where they clicked). @param mixed $payload @return mixed */
    public static function onStatusChanged($payload)
    {
        if (!is_array($payload) || !AiEmpBotConfig::flag('push_status')) {
            return $payload;
        }
        self::guard(static function () use ($payload): void {
            $eid = (int)($payload['employee_id'] ?? 0);
            $status = (string)($payload['status'] ?? '');
            $actor = (int)($payload['actor_user_id'] ?? 0);
            $text = AiEmpBotText::join([
                AiEmpBotText::b(AiEmpBotText::statusIcon($status) . ' ' . AiEmpBotText::clean(t('ai_employees_bot.push.status', ['name' => self::name($eid)]))),
                AiEmpBotText::clean(t('ai_employees_bot.push.status_change', [
                    'from' => AiEmpBotText::statusLabel((string)($payload['previous'] ?? '')),
                    'to' => AiEmpBotText::statusLabel($status),
                ])),
                AiEmpBotText::clean((string)($payload['note'] ?? ''), 200),
            ]);
            self::toManagers($eid, 's' . $status . (string)time(), $text, [[AiEmpBotText::btn('👤 ' . t('ai_employees_bot.btn.card'), AiEmpBotCallback::build('e', $eid))]], $actor);
        });
        return $payload;
    }

    /**
     * Daily digest handler (Cron). @return array{ok:bool,processed:int,skipped?:string}
     */
    public static function digest(): array
    {
        if (!AiEmpBotConfig::flag('digest_enabled')) {
            return ['ok' => true, 'processed' => 0, 'skipped' => 'disabled'];
        }
        $snap = AiEmpDigest::snapshot(time() - 86400);
        if ($snap['employees'] === []) {
            return ['ok' => true, 'processed' => 0, 'skipped' => 'no_employees'];
        }
        $sent = 0;
        foreach (AiEmpBotAccess::recipients() as $uid) {
            $text = self::digestText($snap, $uid);
            if ($text === '') {
                continue;
            }
            $rows = [[
                AiEmpBotText::btn('📥 ' . t('ai_employees_bot.btn.inbox'), AiEmpBotCallback::build('in', 0)),
                AiEmpBotText::btn('👥 ' . t('ai_employees_bot.btn.employees'), AiEmpBotCallback::build('l', 0)),
            ]];
            if (self::send($uid, $text, $rows, 'aie:dg:' . date('Ymd') . ':' . $uid)) {
                $sent++;
            }
        }
        return ['ok' => true, 'processed' => $sent];
    }

    /**
     * Digest text for one manager: employees they manage plus those without a manager. Empty when none.
     *
     * @param array{since:int,employees:list<array<string,mixed>>,totals:array<string,int>} $snap
     */
    public static function digestText(array $snap, int $userId): string
    {
        $mine = [];
        foreach ($snap['employees'] as $e) {
            if ((int)$e['manager_user_id'] === $userId || (int)$e['manager_user_id'] === 0) {
                $mine[] = $e;
            }
        }
        if ($mine === []) {
            return '';
        }
        $done = 0;
        $reports = 0;
        $approvals = 0;
        $waiting = 0;
        $uncertain = 0;
        foreach ($mine as $e) {
            $done += (int)$e['done'];
            $reports += (int)$e['reports'];
            $approvals += (int)$e['pending_approvals'];
            $waiting += (int)$e['waiting'];
            $uncertain += (int)$e['uncertain'];
        }
        $lines = [
            AiEmpBotText::b('📊 ' . AiEmpBotText::clean(t('ai_employees_bot.digest.title'))),
            AiEmpBotText::clean(t('ai_employees_bot.digest.totals', [
                'total' => (string)count($mine), 'done' => (string)$done, 'reports' => (string)$reports,
            ])),
            ($approvals + $waiting + $uncertain) > 0
                ? '📥 ' . AiEmpBotText::clean(t('ai_employees_bot.home.inbox', [
                    'approvals' => (string)$approvals, 'questions' => (string)$waiting, 'uncertain' => (string)$uncertain,
                ]))
                : '📥 ' . AiEmpBotText::clean(t('ai_employees_bot.home.inbox_empty')),
            '',
        ];
        foreach ($mine as $e) {
            $attn = (int)$e['pending_approvals'] + (int)$e['waiting'] + (int)$e['uncertain'];
            $lines[] = AiEmpBotText::statusIcon((string)$e['status']) . ' ' . AiEmpBotText::clean((string)$e['name'], 60) . ' — '
                . AiEmpBotText::clean(t('ai_employees_bot.digest.row', [
                    'open' => (string)$e['open_tasks'], 'done' => (string)$e['done'], 'ago' => AiEmpBotText::ago((int)$e['last_active_at']),
                ])) . ($attn > 0 ? ' ⚠️' . $attn : '');
        }
        return AiEmpBotText::join($lines);
    }

    // ---- delivery ----------------------------------------------------------------------------

    /**
     * @param list<list<array{text:string,callback_data:string}>> $rows
     */
    private static function toManagers(int $employeeId, string $key, string $text, array $rows, int $exceptUserId = 0): void
    {
        $emp = AiEmpEmployees::find($employeeId);
        if ($emp === null) {
            return;
        }
        $manager = (int)($emp['MANAGER_USER_ID'] ?? 0);
        $ids = AiEmpBotAccess::recipients($manager > 0 ? [$manager] : []);
        if ($ids === [] && $manager > 0) {
            $ids = AiEmpBotAccess::recipients();
        }
        foreach ($ids as $uid) {
            if ($uid === $exceptUserId) {
                continue;
            }
            self::send($uid, $text, $rows, 'aie:' . $key . ':' . $uid);
        }
    }

    /**
     * Queue one message for a staff user on the first linked platform with a serving bot (Max first).
     *
     * @param list<list<array{text:string,callback_data:string}>> $rows
     */
    public static function send(int $userId, string $text, array $rows, string $dedupeKey): bool
    {
        if (!class_exists('BotSend', false) || !class_exists('BotRegistry', false) || !class_exists('BotIdentity', false)) {
            return false;
        }
        $targets = BotIdentity::staffTargets($userId);
        if (!empty($targets['bot_no_send'])) {
            return false;
        }
        foreach (['max', 'telegram'] as $platform) {
            $chat = (string)($targets[$platform] ?? '');
            $bot = BotRegistry::resolve(AiEmpBotConfig::PURPOSE, $platform, 'staff');
            if ($chat === '' || $bot === null) {
                continue;
            }
            $id = BotSend::enqueue([
                'audience' => 'staff',
                'user_id' => $userId,
                'chat_id' => $chat,
                'platform' => $platform,
                'bot' => $bot['code'],
                'name' => 'ai_employees_bot',
                'text' => AiEmpBotText::forPlatform($text, $platform),
                'buttons' => AiEmpBotText::markup(AiEmpBotScreens::withMenu($rows)),
                'dedupe_key' => substr($dedupeKey, 0, 120),
                'id_operator' => 0,
            ]);
            if ($id > 0 && class_exists('BotDrain', false)) {
                BotDrain::run(5);
            }
            return $id > 0;
        }
        return false;
    }

    private static function name(int $employeeId): string
    {
        AiEmpBotScreens::forgetNames();
        return AiEmpBotScreens::employeeName($employeeId);
    }

    /** A push must never break the action that triggered it. */
    private static function guard(callable $fn): void
    {
        try {
            $fn();
        } catch (Throwable $e) {
            error_log('[ai_employees_bot] push: ' . $e->getMessage());
        }
    }
}
