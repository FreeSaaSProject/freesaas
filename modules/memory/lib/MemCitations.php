<?php
declare(strict_types=1);

/**
 * ChatGPT marks sources and widgets inside an answer with private characters:
 * U+E200 kind U+E202 argument … U+E201. Here they become links, names or nothing.
 */
final class MemCitations
{
    private const MAX_LINKS = 4;

    /** @param array<string,mixed> $meta message metadata */
    public static function clean(string $text, array $meta): string
    {
        if (preg_match('/[\x{E200}-\x{E2FF}]|【/u', $text) !== 1) {
            return $text;
        }
        $refs = array_values(array_filter(
            (array)($meta['content_references'] ?? []),
            static fn($r): bool => is_array($r) && ($r['type'] ?? '') !== 'sources_footnote'
        ));
        // References follow the markers one by one; when the counts differ, only numbered sources are safe.
        if (preg_match_all('/\x{E200}.*?\x{E201}/su', $text) !== count($refs)) {
            $refs = [];
        }
        $byKey = [];
        self::collect($meta['content_references'] ?? null, $byKey);
        self::collect($meta['search_result_groups'] ?? null, $byKey);
        $i = 0;
        $text = (string)preg_replace_callback('/\x{E200}(.*?)\x{E201}/su', static function (array $m) use (&$i, $refs, $byKey): string {
            $args = explode("\u{E202}", $m[1]);

            return self::render((string)array_shift($args), $args, $refs[$i++] ?? [], $byKey);
        }, $text);
        $text = (string)preg_replace(['/[\x{E200}-\x{E2FF}]/u', '/【[^】\n]{0,120}†[^】\n]{0,200}】/u'], '', $text);

        return (string)preg_replace('/[ \t]+$/m', '', $text);
    }

    /** Numbered sources of the message: turn0search3 => [url, title]. @param mixed $v @param array<string,array{0:string,1:string}> $out */
    private static function collect($v, array &$out): void
    {
        if (!is_array($v)) {
            return;
        }
        if (is_string($v['url'] ?? null)) {
            $nums = is_array($v['refs'] ?? null) ? $v['refs'] : [];
            if (is_array($v['ref_id'] ?? null)) {
                $nums[] = $v['ref_id'];
            }
            foreach ($nums as $r) {
                if (is_array($r) && isset($r['turn_index'], $r['ref_type'], $r['ref_index'])) {
                    $out['turn' . $r['turn_index'] . $r['ref_type'] . $r['ref_index']] ??= [$v['url'], self::label($v)];
                }
            }
        }
        foreach ($v as $x) {
            self::collect($x, $out);
        }
    }

    /** @param array<string,mixed> $v */
    private static function label(array $v): string
    {
        foreach (['attribution', 'title', 'name'] as $k) {
            if (is_string($v[$k] ?? null) && trim($v[$k]) !== '') {
                return trim($v[$k]);
            }
        }

        return (string)parse_url((string)($v['url'] ?? ''), PHP_URL_HOST);
    }

    /** @param list<string> $args @param array<string,mixed> $ref @param array<string,array{0:string,1:string}> $byKey */
    private static function render(string $kind, array $args, array $ref, array $byKey): string
    {
        switch ($kind) {
            case 'entity':
            case 'entity_metadata':
            case 'product':
            case 'product_entity':
                $a = json_decode($args[0] ?? '', true);

                return is_array($a) && is_string($a[1] ?? null) ? $a[1] : '';
            case 'summary':
                return $args[0] ?? '';
            case 'url':
            case 'link':
                $label = (string)($args[0] ?? '');
                $url = (string)($args[1] ?? '');
                $url = isset($byKey[$url]) ? $byKey[$url][0] : $url;

                return self::link($url, $label) ?: (isset($byKey[$label]) ? self::link(...$byKey[$label]) : $label);
            case 'filecite':
                return is_string($ref['name'] ?? null) && $ref['name'] !== '' ? ' (' . $ref['name'] . ')' : '';
            case 'memcite':
            case 'image_group':
            case 'i':
                return '';
        }
        $links = [];
        foreach (['items', 'products', 'business_fallbacks'] as $k) {
            foreach ((array)($ref[$k] ?? []) as $x) {
                if (is_array($x) && is_string($x['url'] ?? null)) {
                    $links[] = self::link($x['url'], self::label($x));
                }
            }
        }
        if ($links === [] && preg_match_all('/turn\d+[a-z]+\d+/', implode(' ', $args), $m)) {
            foreach ($m[0] as $key) {
                $links[] = isset($byKey[$key]) ? self::link(...$byKey[$key]) : '';
            }
        }
        $links = array_slice(array_values(array_unique(array_filter($links))), 0, self::MAX_LINKS);

        return $links === [] ? '' : ' (' . implode(', ', $links) . ')';
    }

    private static function link(string $url, string $label): string
    {
        if (preg_match('~^https?://[^\s<>"]+$~i', $url) !== 1) {
            return '';
        }
        $url = rtrim((string)preg_replace('/([?&])utm_source=(chatgpt\.com|openai)(&|$)/', '$1', $url), '?&');
        $label = trim((string)preg_replace('/[\[\]\s]+/u', ' ', $label));

        return '[' . mb_substr($label !== '' ? $label : (string)parse_url($url, PHP_URL_HOST), 0, 120, 'UTF-8') . '](' . str_replace(['(', ')'], ['%28', '%29'], $url) . ')';
    }
}
