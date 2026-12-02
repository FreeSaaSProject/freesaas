<?php
declare(strict_types=1);

/**
 * Soft EventBus collector for ai_employees.knowledge.collect: storefront-visible products
 * with shop URL on the sites host (when sites is available).
 */
final class CatalogKnowledge
{
    private const TEXT_MAX = 800;

    /** @param array<string,mixed> $payload @return array<string,mixed> */
    public static function onCollect(array $payload): array
    {
        $levels = is_array($payload['levels'] ?? null) ? $payload['levels'] : [];
        if ($levels !== [] && !in_array('public', $levels, true)) {
            return $payload;
        }
        $q = trim((string)($payload['q'] ?? ''));
        if ($q === '' || !Database::tableExists('base_products')) {
            return $payload;
        }
        $tokens = is_array($payload['tokens'] ?? null) ? $payload['tokens'] : [];
        if ($tokens === [] && class_exists(AiEmpKnowledgeQuery::class, false)) {
            $tokens = AiEmpKnowledgeQuery::tokens($q);
        }
        if ($tokens === []) {
            $tokens = [mb_strtolower($q, 'UTF-8')];
        }
        $limit = max(1, min(20, (int)($payload['limit'] ?? 12)));
        $fetch = max($limit * 3, 12);
        $base = self::storefrontBase((int)($payload['host_id'] ?? 0));

        $hits = is_array($payload['hits'] ?? null) ? $payload['hits'] : [];
        $sources = is_array($payload['sources'] ?? null) ? $payload['sources'] : [];
        $scored = [];

        foreach (self::searchProducts($tokens, $fetch) as $row) {
            $id = (int)($row['id'] ?? 0);
            if ($id < 1) {
                continue;
            }
            $title = trim((string)($row['name_price'] ?? ''));
            if ($title === '') {
                $title = (string)($row['name'] ?? '');
            }
            $text = trim((string)($row['description'] ?? ''));
            if ($text === '' && isset($row['descr_proc'])) {
                $text = trim((string)$row['descr_proc']);
            }
            if ($title === '' && $text === '') {
                continue;
            }
            $score = class_exists(AiEmpKnowledgeQuery::class, false)
                ? AiEmpKnowledgeQuery::score($title, $text, $tokens)
                : 1.0;
            if ($score <= 0) {
                continue;
            }
            $url = $base !== '' ? ($base . '/shop/' . $id) : '';
            $scored[] = [
                'level' => 'public',
                'fact_marking' => 'catalog',
                'title' => $title,
                'text' => class_exists(AiEmpKnowledgeQuery::class, false)
                    ? AiEmpKnowledgeQuery::snippet($text, $tokens, self::TEXT_MAX)
                    : self::excerpt($text),
                'source_url' => $url,
                'module' => 'catalog',
                'ref' => ['table' => 'base_products', 'id' => $id],
                '_score' => $score,
            ];
        }

        usort($scored, static fn (array $a, array $b): int => ($b['_score'] <=> $a['_score']));
        foreach (array_slice($scored, 0, $limit) as $hit) {
            $hits[] = $hit;
        }

        $sources[] = 'catalog';
        $payload['hits'] = $hits;
        $payload['sources'] = $sources;
        return $payload;
    }

    private static function storefrontBase(int $hostId): string
    {
        if (!class_exists(SiteHostsRepository::class, false) || !Database::tableExists('base_site_hosts')) {
            return '';
        }
        $h = null;
        if ($hostId > 0) {
            $h = SiteHostsRepository::find($hostId);
        }
        if (!is_array($h) || (string)($h['host'] ?? '') === '') {
            $h = SiteHostsRepository::findDefault();
        }
        if (!is_array($h) || (string)($h['host'] ?? '') === '') {
            return '';
        }
        return 'https://' . (string)$h['host'];
    }

    /**
     * @param list<string> $tokens
     * @return list<array<string,mixed>>
     */
    private static function searchProducts(array $tokens, int $limit): array
    {
        $hideCol = Database::columnExists('base_products', 'hide_on_site')
            ? 'hide_on_site'
            : 'is_status_card';
        $descrProc = Database::columnExists('base_products', 'descr_proc');
        $cols = ['name', 'name_price', 'description'];
        if ($descrProc) {
            $cols[] = 'descr_proc';
        }
        if (class_exists(AiEmpKnowledgeQuery::class, false)) {
            [$frag, $params] = AiEmpKnowledgeQuery::likeAndSql($tokens, $cols);
        } else {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], (string)($tokens[0] ?? '')) . '%';
            $frag = 'name LIKE ? OR name_price LIKE ? OR description LIKE ?'
                . ($descrProc ? ' OR descr_proc LIKE ?' : '');
            $params = [$like, $like, $like];
            if ($descrProc) {
                $params[] = $like;
            }
        }
        $sql = 'SELECT id, name, name_price, description'
            . ($descrProc ? ', descr_proc' : '')
            . " FROM base_products
                WHERE enabled = 1 AND is_material = 0 AND {$hideCol} = 0
                  AND ({$frag})
                ORDER BY id DESC LIMIT " . (int)$limit;
        try {
            $st = Database::pdo()->prepare($sql);
            $st->execute($params);
            return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            return [];
        }
    }

    private static function excerpt(string $html): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?: '');
        if ($text === '' || mb_strlen($text, 'UTF-8') <= self::TEXT_MAX) {
            return $text;
        }
        return rtrim(mb_substr($text, 0, self::TEXT_MAX, 'UTF-8'), " \t.,;:") . '…';
    }
}
