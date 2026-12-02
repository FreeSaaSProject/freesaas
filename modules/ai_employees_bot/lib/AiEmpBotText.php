<?php
declare(strict_types=1);

/**
 * Plain-text helpers shared by screens and pushes. No markup is emitted: Max sends text as HTML and
 * Telegram as plain text, so dynamic strings only get rid of the characters HTML cares about.
 */
final class AiEmpBotText
{
    /** Hard cap of one screen (Max limit is 4000; keep headroom for chunking edge cases). */
    public const SCREEN_MAX = 3600;

    /** Normalized plain text (collapsed whitespace), cut to $max chars; NOT escaped (button captions). */
    public static function plain(string $s, int $max = 0): string
    {
        $s = (string)preg_replace('/[ \t]+/u', ' ', str_replace(["\r\n", "\r"], "\n", $s));
        $s = trim((string)preg_replace('/\n{3,}/', "\n\n", $s));
        return $max > 0 ? self::cut($s, $max) : $s;
    }

    /** HTML-safe message text (both platforms render HTML): plain() then entity-escaped. */
    public static function clean(string $s, int $max = 0): string
    {
        return htmlspecialchars(self::plain($s, $max), ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Queue messages go out as HTML on Max but as plain text on Telegram: strip the markup there. */
    public static function forPlatform(string $html, string $platform): string
    {
        if ($platform === 'max') {
            return $html;
        }
        return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** Bold heading from an already safe string. */
    public static function b(string $safe): string
    {
        return '<b>' . $safe . '</b>';
    }

    public static function cut(string $s, int $max): string
    {
        if ($max < 2 || mb_strlen($s, 'UTF-8') <= $max) {
            return $s;
        }
        return rtrim(mb_substr($s, 0, $max - 1, 'UTF-8')) . '…';
    }

    /** Short button label (platform buttons truncate long captions anyway). */
    public static function label(string $s, int $max = 48): string
    {
        return self::plain(str_replace("\n", ' ', $s), $max);
    }

    public static function when(int $ts): string
    {
        return $ts > 0 ? date('d.m H:i', $ts) : '—';
    }

    public static function ago(int $ts): string
    {
        if ($ts <= 0) {
            return t('ai_employees_bot.ago.never');
        }
        $d = max(0, time() - $ts);
        if ($d < 90) {
            return t('ai_employees_bot.ago.now');
        }
        if ($d < 5400) {
            return t('ai_employees_bot.ago.min', ['n' => (string)max(1, (int)round($d / 60))]);
        }
        if ($d < 172800) {
            return t('ai_employees_bot.ago.hour', ['n' => (string)max(1, (int)round($d / 3600))]);
        }
        return t('ai_employees_bot.ago.day', ['n' => (string)(int)round($d / 86400)]);
    }

    public static function statusIcon(string $status): string
    {
        return ['active' => '🟢', 'paused' => '⏸', 'disabled' => '⛔', 'archived' => '🗄'][$status] ?? '⚪';
    }

    public static function statusLabel(string $status): string
    {
        $key = 'ai_employees.status.' . $status;
        $label = t($key);
        return $label === $key ? $status : $label;
    }

    public static function presenceLabel(string $presence): string
    {
        return t('ai_employees_bot.presence.' . ($presence === 'online' || $presence === 'idle' ? $presence : 'offline'));
    }

    public static function execLabel(string $status): string
    {
        $key = 'ai_employees_bot.exec.' . $status;
        $label = t($key);
        return $label === $key ? $status : $label;
    }

    public static function categoryLabel(string $category): string
    {
        $key = 'ai_employees_bot.cat.' . $category;
        $label = t($key);
        return $label === $key ? $category : $label;
    }

    /** Display name (plain, not escaped) of an employee row from the manager APIs. @param array<string,mixed> $row */
    public static function name(array $row): string
    {
        foreach (['user_name', 'name', 'employee_name'] as $k) {
            $v = trim((string)($row[$k] ?? ''));
            if ($v !== '') {
                return self::plain($v, 80);
            }
        }
        return '#' . (int)($row['ID'] ?? $row['id'] ?? $row['EMPLOYEE_ID'] ?? 0);
    }

    /**
     * Cut to the screen cap on a line boundary and return the text.
     *
     * @param list<string> $lines
     */
    public static function join(array $lines): string
    {
        $text = '';
        foreach ($lines as $line) {
            $next = $text === '' ? $line : $text . "\n" . $line;
            if (mb_strlen($next, 'UTF-8') > self::SCREEN_MAX) {
                return rtrim($text) . "\n…";
            }
            $text = $next;
        }
        return $text;
    }

    /**
     * @param list<list<array<string,mixed>>> $rows
     * @return array{inline_keyboard:list<list<array<string,mixed>>>}
     */
    public static function markup(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $clean = [];
            foreach ($row as $btn) {
                if (!is_array($btn) || ($btn['text'] ?? '') === '') {
                    continue;
                }
                $url = trim((string)($btn['url'] ?? ''));
                if ($url !== '') {
                    $clean[] = ['text' => (string)$btn['text'], 'url' => $url];
                    continue;
                }
                // callback_data is limited to 64 bytes on Telegram; a longer one would break the whole keyboard.
                $data = (string)($btn['callback_data'] ?? '');
                if ($data !== '' && strlen($data) <= 64) {
                    $clean[] = ['text' => (string)$btn['text'], 'callback_data' => $data];
                }
            }
            if ($clean !== []) {
                $out[] = $clean;
            }
        }
        return ['inline_keyboard' => $out];
    }

    /** @return array{text:string,callback_data:string} */
    public static function btn(string $text, string $data): array
    {
        return ['text' => self::label($text, 40), 'callback_data' => $data];
    }

    /** Absolute URL button (Max link / Telegram url). @return array{text:string,url:string} */
    public static function btnUrl(string $text, string $url): array
    {
        return ['text' => self::label($text, 40), 'url' => trim($url)];
    }
}
