<?php
declare(strict_types=1);

/**
 * Message templates: {var} placeholders. Values are HTML-escaped (bot text is sent as HTML);
 * the template itself is staff-authored and may contain <b>/<i>. Empty template → t(default key).
 */
final class NotifyTemplate
{
    /**
     * @param array<string,mixed> $vars
     */
    public static function render(string $tpl, array $vars, string $defaultKey = ''): string
    {
        $safe = self::escapeVars($vars);
        if (trim($tpl) === '') {
            if ($defaultKey === '') {
                return '';
            }
            return t($defaultKey, $safe);
        }
        $repl = [];
        foreach ($safe as $k => $v) {
            $repl['{' . $k . '}'] = $v;
        }
        return strtr($tpl, $repl);
    }

    /**
     * Channel variant from a library template, else the rule text.
     *
     * @param array<string,mixed> $rule
     * @param array<string,mixed> $vars
     */
    public static function forRule(array $rule, array $vars, string $channel, string $defaultKey = ''): string
    {
        $tplId = (int)($rule['template_id'] ?? 0);
        $tpl = (string)($rule['template'] ?? '');
        if ($tplId > 0 && class_exists('NotifyTemplatesRepository', false)) {
            $row = NotifyTemplatesRepository::find($tplId);
            if ($row !== null) {
                $key = $channel === 'sms' ? 'text_sms' : ($channel === 'email' ? 'text_email' : 'text_bot');
                $fromLib = trim((string)($row[$key] ?? ''));
                if ($fromLib === '' && $channel !== 'bot') {
                    $fromLib = trim((string)($row['text_bot'] ?? ''));
                }
                if ($fromLib !== '') {
                    $tpl = $fromLib;
                }
            }
        }
        $text = self::render($tpl, $vars, $defaultKey);
        return $channel === 'sms' ? self::toPlain($text) : $text;
    }

    /**
     * Ready texts per channel from the rule's library template (only channels that have their own wording).
     *
     * @param array<string,mixed> $rule
     * @param array<string,mixed> $vars
     * @return array<string,string>
     */
    public static function channelTexts(array $rule, array $vars, string $prefix = ''): array
    {
        $tplId = (int)($rule['template_id'] ?? 0);
        $row = $tplId > 0 && class_exists('NotifyTemplatesRepository', false) ? NotifyTemplatesRepository::find($tplId) : null;
        if ($row === null) {
            return [];
        }
        $out = [];
        foreach (['sms' => 'text_sms', 'email' => 'text_email'] as $ch => $key) {
            $tpl = trim((string)($row[$key] ?? ''));
            if ($tpl !== '') {
                $out[$ch] = $prefix . self::render($tpl, $vars);
            }
        }
        return $out;
    }

    /** @return list<string> unknown {var} names */
    public static function unknownVars(string $tpl, array $allowed): array
    {
        preg_match_all('/\{([a-z][a-z0-9_]*)\}/', $tpl, $m);
        $bad = [];
        foreach ($m[1] ?? [] as $name) {
            if (!in_array($name, $allowed, true) && !in_array($name, $bad, true)) {
                $bad[] = $name;
            }
        }
        return $bad;
    }

    /** @return array{chars:int,segments:int,ucs2:bool} */
    public static function smsLength(string $text): array
    {
        $plain = self::toPlain($text);
        $chars = mb_strlen($plain);
        $ucs2 = preg_match('/[^\x00-\x7F]/', $plain) === 1;
        $one = $ucs2 ? 70 : 160;
        $more = $ucs2 ? 67 : 153;
        $segments = $chars <= $one ? 1 : (int)ceil($chars / $more);
        return ['chars' => $chars, 'segments' => max(1, $segments), 'ucs2' => $ucs2];
    }

    /** First line of the (HTML) text without tags — email subject. */
    public static function subject(string $html, string $fallback = ''): string
    {
        $plain = self::toPlain($html);
        $line = trim((string)strtok($plain, "\n"));
        if ($line === '') {
            $line = $fallback;
        }
        return mb_substr($line, 0, 200);
    }

    public static function toPlain(string $html): string
    {
        $t = preg_replace('#<br\s*/?>#i', "\n", $html) ?? $html;
        return trim(html_entity_decode(strip_tags($t), ENT_QUOTES, 'UTF-8'));
    }

    /**
     * @param array<string,mixed> $vars
     * @return array<string,string>
     */
    public static function escapeVars(array $vars): array
    {
        $out = [];
        foreach ($vars as $k => $v) {
            if (is_array($v)) {
                $v = implode(', ', array_map('strval', array_filter($v, 'is_scalar')));
            } elseif (is_bool($v)) {
                $v = $v ? '1' : '0';
            } elseif (!is_scalar($v)) {
                $v = '';
            }
            $out[(string)$k] = htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        }
        return $out;
    }
}
