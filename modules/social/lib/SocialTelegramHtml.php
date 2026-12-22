<?php
declare(strict_types=1);

/**
 * Preview-only renderer for Telegram `parse_mode=HTML` text: shows the Telegram-supported subset as
 * safe browser HTML and reports what Telegram would reject. Never used on the send path.
 */
final class SocialTelegramHtml
{
    /** Tags Telegram HTML parse mode accepts (core Bot API). */
    private const ALLOWED = ['b', 'strong', 'i', 'em', 'u', 'ins', 's', 'strike', 'del', 'a', 'code', 'pre', 'tg-spoiler', 'blockquote', 'tg-emoji'];

    /**
     * @return array{html:string,warnings:list<string>}
     */
    public static function render(string $text, string $parseMode): array
    {
        $warnings = [];
        $parseMode = strtoupper(trim($parseMode));
        if ($parseMode !== 'HTML') {
            if ($parseMode !== '') {
                $warnings[] = t('social.preview.tg.parse_mode_raw', ['mode' => $parseMode]);
            }

            return ['html' => nl2br(e($text), false), 'warnings' => $warnings];
        }

        $parts = preg_split('/(<[^>]*>)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];
        $out = '';
        $stack = [];
        $unsupported = [];
        foreach ($parts as $part) {
            if ($part[0] !== '<' || substr($part, -1) !== '>') {
                $out .= nl2br(self::escapeText($part), false);
                continue;
            }
            if (!preg_match('#^<\s*(/)?\s*([a-zA-Z][a-zA-Z0-9-]*)([^>]*)>$#u', $part, $m)) {
                $unsupported['<…>'] = true;
                $out .= e($part);
                continue;
            }
            $closing = $m[1] === '/';
            $tag = strtolower($m[2]);
            if (!in_array($tag, self::ALLOWED, true)) {
                $unsupported[$tag] = true;
                $out .= e($part);
                continue;
            }
            if ($closing) {
                if ($stack !== [] && end($stack) === $tag) {
                    array_pop($stack);
                    $out .= self::close($tag);
                } else {
                    $warnings[] = t('social.preview.tg.unbalanced', ['tag' => $tag]);
                }
                continue;
            }
            $attrs = '';
            if ($tag === 'a') {
                $href = '';
                if (preg_match('/href\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $m[3], $hm)) {
                    $href = html_entity_decode($hm[1] !== '' ? $hm[1] : ($hm[2] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                }
                if (!preg_match('#^(https?://|tg://|mailto:)#i', $href)) {
                    $warnings[] = t('social.preview.tg.bad_href');
                    $href = '';
                }
                $attrs = $href !== '' ? ' href="' . e($href) . '" target="_blank" rel="noopener noreferrer nofollow"' : '';
            }
            $stack[] = $tag;
            $out .= self::open($tag, $attrs);
        }
        foreach (array_reverse($stack) as $open) {
            $warnings[] = t('social.preview.tg.unclosed', ['tag' => $open]);
            $out .= self::close($open);
        }
        foreach (array_keys($unsupported) as $tag) {
            $warnings[] = t('social.preview.tg.unsupported_tag', ['tag' => $tag]);
        }

        return ['html' => $out, 'warnings' => array_values(array_unique($warnings))];
    }

    /** Telegram entity text: keep &amp; &lt; &gt; &quot; as authored, escape any other bare ampersand. */
    private static function escapeText(string $s): string
    {
        $s = preg_replace('/&(?!(?:amp|lt|gt|quot|#\d+|#x[0-9a-fA-F]+);)/', '&amp;', $s) ?? $s;

        return str_replace(['<', '>'], ['&lt;', '&gt;'], $s);
    }

    private static function open(string $tag, string $attrs): string
    {
        return match ($tag) {
            'tg-spoiler' => '<span class="tgp-spoiler">',
            'tg-emoji' => '<span>',
            default => '<' . $tag . $attrs . '>',
        };
    }

    private static function close(string $tag): string
    {
        return in_array($tag, ['tg-spoiler', 'tg-emoji'], true) ? '</span>' : '</' . $tag . '>';
    }
}
