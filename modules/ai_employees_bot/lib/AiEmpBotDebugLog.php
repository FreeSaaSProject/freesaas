<?php
declare(strict_types=1);

/**
 * Opt-in debug trail in the manager's messenger: EventBus lines are buffered with a leading+trailing
 * 20s debounce (first line after a quiet period goes out at once; a burst is glued into one message).
 * Delivery uses durable BotSend messages (Stop + Menu on each batch). Pause is per staff user.
 */
final class AiEmpBotDebugLog
{
    public const WINDOW_SEC = 20;
    public const CHUNK_MAX = 3500;

    /** @param mixed $payload @return mixed */
    public static function onEvent(string $event, $payload)
    {
        if (!is_array($payload) || !AiEmpBotConfig::flag('debug_chat')) {
            return $payload;
        }
        try {
            $line = self::format($event, $payload);
            if ($line === '') {
                return $payload;
            }
            foreach (self::recipients($payload) as $uid) {
                self::append($uid, $line);
            }
        } catch (Throwable $e) {
            error_log('[ai_employees_bot] debug_log: ' . $e->getMessage());
        }
        return $payload;
    }

    /** @return array{ok:bool,flushed:int} */
    public static function flushCron(): array
    {
        if (!AiEmpBotConfig::flag('debug_chat')) {
            return ['ok' => true, 'flushed' => 0];
        }
        return ['ok' => true, 'flushed' => self::flushDue()];
    }

    public static function isPaused(int $userId): bool
    {
        if ($userId < 1) {
            return false;
        }
        $st = self::load();
        return !empty($st['paused'][(string)$userId]);
    }

    public static function setPaused(int $userId, bool $paused): void
    {
        if ($userId < 1) {
            return;
        }
        $st = self::load();
        if ($paused) {
            $st['paused'][(string)$userId] = true;
            // Drop a half-built buffer so Stop really stops.
            unset($st['buffers'][(string)$userId]);
        } else {
            unset($st['paused'][(string)$userId]);
        }
        self::save($st);
    }

    public static function append(int $userId, string $line): void
    {
        if ($userId < 1 || $line === '' || !AiEmpBotConfig::flag('debug_chat') || self::isPaused($userId)) {
            return;
        }
        $now = time();
        $st = self::load();
        $key = (string)$userId;
        $buf = is_array($st['buffers'][$key] ?? null) ? $st['buffers'][$key] : null;
        $last = (int)($st['last_send'][$key] ?? 0);
        if ($buf === null && ($last === 0 || ($now - $last) >= self::WINDOW_SEC)) {
            self::deliver($userId, [$line]);
            $st['last_send'][$key] = $now;
            self::save($st);
            return;
        }
        if ($buf === null) {
            $buf = ['lines' => [], 'started' => $now];
        }
        $buf['lines'][] = $line;
        $st['buffers'][$key] = $buf;
        self::save($st);
        if (($now - (int)$buf['started']) >= self::WINDOW_SEC) {
            self::flushUser($userId);
        }
    }

    /** Flush every buffer whose window has elapsed. @return int users flushed */
    public static function flushDue(): int
    {
        $st = self::load();
        $n = 0;
        $now = time();
        foreach (array_keys($st['buffers'] ?? []) as $key) {
            $buf = $st['buffers'][$key] ?? null;
            if (!is_array($buf) || ($now - (int)($buf['started'] ?? 0)) < self::WINDOW_SEC) {
                continue;
            }
            if (self::flushUser((int)$key)) {
                $n++;
            }
        }
        return $n;
    }

    public static function flushUser(int $userId): bool
    {
        if ($userId < 1) {
            return false;
        }
        $st = self::load();
        $key = (string)$userId;
        $buf = $st['buffers'][$key] ?? null;
        if (!is_array($buf) || empty($buf['lines'])) {
            unset($st['buffers'][$key]);
            self::save($st);
            return false;
        }
        $lines = array_values(array_map('strval', $buf['lines']));
        unset($st['buffers'][$key]);
        $st['last_send'][$key] = time();
        self::save($st);
        self::deliver($userId, $lines);
        return true;
    }

    /** @param list<string> $lines */
    private static function deliver(int $userId, array $lines): void
    {
        if ($lines === [] || !class_exists('AiEmpBotPush', false)) {
            return;
        }
        $header = '🛠 ' . AiEmpBotText::clean(t('ai_employees_bot.debug.title'));
        $body = implode("\n", $lines);
        $chunks = self::chunks($header . "\n" . $body);
        $rows = [[
            AiEmpBotText::btn('⏹ ' . t('ai_employees_bot.btn.debug_stop'), AiEmpBotCallback::build('dlog', 0)),
        ]];
        $i = 0;
        foreach ($chunks as $chunk) {
            AiEmpBotPush::send($userId, $chunk, $rows, 'aie:dbg:' . $userId . ':' . time() . ':' . $i);
            $i++;
        }
    }

    /** @return list<string> */
    private static function chunks(string $text): array
    {
        if (mb_strlen($text, 'UTF-8') <= self::CHUNK_MAX) {
            return [$text];
        }
        $out = [];
        $rest = $text;
        while ($rest !== '') {
            if (mb_strlen($rest, 'UTF-8') <= self::CHUNK_MAX) {
                $out[] = $rest;
                break;
            }
            $slice = mb_substr($rest, 0, self::CHUNK_MAX, 'UTF-8');
            $cut = mb_strrpos($slice, "\n", 0, 'UTF-8');
            if ($cut === false || $cut < (int)(self::CHUNK_MAX * 0.5)) {
                $cut = self::CHUNK_MAX;
            }
            $out[] = rtrim(mb_substr($rest, 0, $cut, 'UTF-8'));
            $rest = ltrim(mb_substr($rest, $cut, null, 'UTF-8'));
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $payload
     * @return list<int>
     */
    private static function recipients(array $payload): array
    {
        $eid = (int)($payload['employee_id'] ?? 0);
        if ($eid > 0) {
            $emp = AiEmpEmployees::find($eid);
            $manager = $emp !== null ? (int)($emp['MANAGER_USER_ID'] ?? 0) : 0;
            $ask = (int)($payload['manager_user_id'] ?? 0);
            $ids = AiEmpBotAccess::recipients($manager > 0 ? [$manager] : ($ask > 0 ? [$ask] : []));
            if ($ask > 0 && !in_array($ask, $ids, true)) {
                $ids[] = $ask;
            }
            return $ids;
        }
        return AiEmpBotAccess::recipients();
    }

    /** @param array<string,mixed> $payload */
    private static function format(string $event, array $payload): string
    {
        $ts = date('H:i:s');
        $eid = (int)($payload['employee_id'] ?? 0);
        $name = $eid > 0 ? AiEmpBotScreens::employeeName($eid) : '';
        $who = $name !== '' ? $name . ': ' : '';
        switch ($event) {
            case 'ai_employees.task.pushed':
                return $ts . ' ↑ ' . $who . 'task #' . (int)($payload['task_id'] ?? 0) . ' → ' . AiEmpBotText::plain((string)($payload['host'] ?? 'agent'), 40);
            case 'ai_employees.chat.reply':
                return $ts . ' 💬 ' . $who . 'reply task #' . (int)($payload['task_id'] ?? 0) . ' — ' . AiEmpBotText::plain((string)($payload['text'] ?? ''), 120);
            case 'ai_employees.qa.replied':
                $sid = (int)($payload['session_id'] ?? 0);
                return $ts . ' ✅ ' . $who . 'QA ready task #' . (int)($payload['task_id'] ?? 0)
                    . ($sid > 0 ? ' session #' . $sid : '')
                    . ' — ' . AiEmpBotText::plain((string)($payload['text'] ?? ''), 120);
            case 'ai_employees.help_requested':
                return $ts . ' ❓ ' . $who . AiEmpBotText::plain((string)($payload['reason'] ?? 'help'), 40) . ' #' . (int)($payload['task_id'] ?? 0);
            case 'ai_employees.approval.requested':
                return $ts . ' 📝 ' . $who . 'approval #' . (int)($payload['approval_id'] ?? 0) . ' ' . AiEmpBotText::plain((string)($payload['title'] ?? ''), 80);
            case 'ai_employees.approval.decided':
                return $ts . ' ✅ ' . $who . 'approval #' . (int)($payload['approval_id'] ?? 0) . ' → ' . AiEmpBotText::plain((string)($payload['status'] ?? ''), 20);
            case 'ai_employees.report.added':
                return $ts . ' 📄 ' . $who . AiEmpBotText::plain((string)($payload['title'] ?? 'report'), 100);
            case 'ai_employees.status.changed':
                return $ts . ' ' . AiEmpBotText::statusIcon((string)($payload['status'] ?? '')) . ' ' . $who
                    . AiEmpBotText::plain((string)($payload['previous'] ?? ''), 20) . ' → ' . AiEmpBotText::plain((string)($payload['status'] ?? ''), 20);
            case 'ai_employees.task.answered':
                return $ts . ' ↩ ' . $who . 'answer task #' . (int)($payload['task_id'] ?? 0);
            case 'ai_employees.wake':
                if ((string)($payload['error'] ?? '') !== '') {
                    return $ts . ' ⚠ wake: ' . AiEmpBotText::plain((string)$payload['error'], 80);
                }
                return $ts . ' ⏰ ' . $who . 'wake task #' . (int)($payload['task_id'] ?? 0);
            default:
                return $ts . ' · ' . $event;
        }
    }

    /** @return array{paused:array<string,bool>,buffers:array<string,array{lines:list<string>,started:int}>,last_send:array<string,int>} */
    private static function load(): array
    {
        $path = self::path();
        $empty = ['paused' => [], 'buffers' => [], 'last_send' => []];
        if (!is_file($path)) {
            return $empty;
        }
        try {
            $raw = json_decode((string)file_get_contents($path), true);
        } catch (Throwable $e) {
            return $empty;
        }
        if (!is_array($raw)) {
            return $empty;
        }
        return [
            'paused' => is_array($raw['paused'] ?? null) ? $raw['paused'] : [],
            'buffers' => is_array($raw['buffers'] ?? null) ? $raw['buffers'] : [],
            'last_send' => is_array($raw['last_send'] ?? null) ? $raw['last_send'] : [],
        ];
    }

    /** @param array{paused:array<string,bool>,buffers:array<string,mixed>,last_send:array<string,int>} $st */
    private static function save(array $st): void
    {
        $path = self::path();
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0770, true);
        }
        $tmp = $path . '.tmp';
        file_put_contents($tmp, json_encode($st, JSON_UNESCAPED_UNICODE), LOCK_EX);
        @chmod($tmp, 0660);
        rename($tmp, $path);
    }

    private static function path(): string
    {
        return base_path('var/ai_employees_bot/debug_log.json');
    }
}
