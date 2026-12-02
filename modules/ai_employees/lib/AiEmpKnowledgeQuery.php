<?php
declare(strict_types=1);

/**
 * Shared query helpers for federated knowledge search (no embeddings).
 * Tokenize + soft Russian stem + title/body scoring + snippet window around match.
 */
final class AiEmpKnowledgeQuery
{
    private const STOP = [
        'и', 'в', 'во', 'не', 'на', 'с', 'со', 'к', 'по', 'о', 'об', 'от', 'для', 'как', 'а', 'но', 'или',
        'the', 'a', 'an', 'and', 'or', 'of', 'to', 'in', 'on', 'for', 'with', 'is', 'are', 'by',
    ];

    /** @return list<string> unique tokens (original + stem variants folded) */
    public static function tokens(string $q): array
    {
        $q = mb_strtolower(trim($q), 'UTF-8');
        if ($q === '') {
            return [];
        }
        $parts = preg_split('/[^\p{L}\p{N}]+/u', $q) ?: [];
        $out = [];
        foreach ($parts as $p) {
            $p = trim($p);
            if ($p === '' || mb_strlen($p, 'UTF-8') < 2) {
                continue;
            }
            if (in_array($p, self::STOP, true)) {
                continue;
            }
            $out[$p] = true;
            $stem = self::stemRu($p);
            if ($stem !== '' && $stem !== $p) {
                $out[$stem] = true;
            }
        }
        return array_keys($out);
    }

    /** Soft Russian suffix strip (no dictionary). */
    public static function stemRu(string $w): string
    {
        $w = mb_strtolower($w, 'UTF-8');
        if (mb_strlen($w, 'UTF-8') < 4) {
            return $w;
        }
        $suffixes = [
            'иями', 'ями', 'ами', 'ией', 'иею', 'ого', 'ему', 'ому', 'ыми', 'ими', 'иях', 'ях',
            'ием', 'иям', 'ям', 'ией', 'ов', 'ев', 'ий', 'ый', 'ой', 'ая', 'яя', 'ое', 'ее', 'ые', 'ие',
            'ам', 'ям', 'ом', 'ем', 'ах', 'ях', 'ую', 'юю', 'ть', 'ся', 'сь', 'ла', 'ло', 'ли', 'ет', 'ут', 'ют',
        ];
        foreach ($suffixes as $suf) {
            $len = mb_strlen($suf, 'UTF-8');
            if (mb_strlen($w, 'UTF-8') - $len >= 3 && mb_substr($w, -$len, null, 'UTF-8') === $suf) {
                return mb_substr($w, 0, mb_strlen($w, 'UTF-8') - $len, 'UTF-8');
            }
        }
        return $w;
    }

    /**
     * Score title/body for token coverage. Higher = better.
     *
     * @param list<string> $tokens
     */
    public static function score(string $title, string $body, array $tokens): float
    {
        if ($tokens === []) {
            return 0.0;
        }
        $t = mb_strtolower($title, 'UTF-8');
        $b = mb_strtolower($body, 'UTF-8');
        $hitTitle = 0;
        $hitBody = 0;
        foreach ($tokens as $tok) {
            if ($tok === '') {
                continue;
            }
            if (mb_strpos($t, $tok, 0, 'UTF-8') !== false) {
                $hitTitle++;
            } elseif (mb_strpos($b, $tok, 0, 'UTF-8') !== false) {
                $hitBody++;
            }
        }
        $n = count($tokens);
        $cover = ($hitTitle + $hitBody) / $n;
        return ($hitTitle * 5.0) + ($hitBody * 1.5) + ($cover * 3.0);
    }

    /**
     * Excerpt window around first token match (~max chars), else from start.
     *
     * @param list<string> $tokens
     */
    public static function snippet(string $text, array $tokens, int $max = 800): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?: '');
        if ($text === '') {
            return '';
        }
        $lower = mb_strtolower($text, 'UTF-8');
        $pos = false;
        foreach ($tokens as $tok) {
            if ($tok === '') {
                continue;
            }
            $p = mb_strpos($lower, $tok, 0, 'UTF-8');
            if ($p !== false && ($pos === false || $p < $pos)) {
                $pos = $p;
            }
        }
        $len = mb_strlen($text, 'UTF-8');
        if ($pos === false || $len <= $max) {
            if ($len <= $max) {
                return $text;
            }
            return rtrim(mb_substr($text, 0, $max, 'UTF-8'), " \t.,;:") . '…';
        }
        $half = (int)floor($max / 2);
        $start = max(0, (int)$pos - $half);
        if ($start + $max > $len) {
            $start = max(0, $len - $max);
        }
        $chunk = mb_substr($text, $start, $max, 'UTF-8');
        $prefix = $start > 0 ? '…' : '';
        $suffix = ($start + $max) < $len ? '…' : '';
        return $prefix . trim($chunk, " \t.,;:") . $suffix;
    }

    /**
     * SQL AND of per-token OR groups for listed columns.
     *
     * @param list<string> $tokens
     * @param list<string> $columns
     * @return array{0:string,1:list<string>} sql fragment + params
     */
    public static function likeAndSql(array $tokens, array $columns): array
    {
        if ($tokens === [] || $columns === []) {
            return ['1=0', []];
        }
        $parts = [];
        $params = [];
        foreach ($tokens as $tok) {
            $ors = [];
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $tok) . '%';
            foreach ($columns as $col) {
                $ors[] = $col . ' LIKE ?';
                $params[] = $like;
            }
            $parts[] = '(' . implode(' OR ', $ors) . ')';
        }
        return [implode(' AND ', $parts), $params];
    }
}
