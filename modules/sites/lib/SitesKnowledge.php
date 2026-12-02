<?php
declare(strict_types=1);

/**
 * EventBus collector for ai_employees.knowledge.collect: published CMS pages and promo LPs
 * with absolute public source_url (site = product knowledge SoT).
 */
final class SitesKnowledge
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
        if ($q === '') {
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
        $hostId = (int)($payload['host_id'] ?? 0);
        $host = self::resolveHost($hostId);
        if ($host === null) {
            return $payload;
        }
        $hostId = (int)$host['id'];
        $base = 'https://' . (string)$host['host'];

        $hits = is_array($payload['hits'] ?? null) ? $payload['hits'] : [];
        $sources = is_array($payload['sources'] ?? null) ? $payload['sources'] : [];
        $scored = [];

        foreach (self::searchPages($tokens, $hostId, $fetch) as $row) {
            $path = SitesFront::pageHref($row);
            if ($path === '' || $path === '#') {
                continue;
            }
            $url = preg_match('#^https?://#i', $path) ? $path : ($base . (str_starts_with($path, '/') ? $path : '/' . $path));
            $title = (string)($row['name'] ?? '');
            $body = (string)($row['content'] ?? '');
            $score = class_exists(AiEmpKnowledgeQuery::class, false)
                ? AiEmpKnowledgeQuery::score($title, strip_tags($body), $tokens)
                : 1.0;
            if ($score <= 0) {
                continue;
            }
            $text = class_exists(AiEmpKnowledgeQuery::class, false)
                ? AiEmpKnowledgeQuery::snippet($body, $tokens, self::TEXT_MAX)
                : self::excerpt($body);
            $scored[] = [
                'level' => 'public',
                'fact_marking' => 'site_published',
                'title' => $title,
                'text' => $text,
                'source_url' => $url,
                'module' => 'sites',
                'ref' => ['table' => 'base_page_categories', 'id' => (int)($row['id'] ?? 0)],
                '_score' => $score,
            ];
        }

        foreach (self::searchPromos($tokens, $fetch) as $row) {
            $code = trim((string)($row['code'] ?? ''));
            if ($code === '') {
                continue;
            }
            $title = (string)($row['descr'] ?? $code);
            $body = trim((string)($row['meta_descr'] ?? '') . ' ' . (string)($row['synonims'] ?? ''));
            $score = class_exists(AiEmpKnowledgeQuery::class, false)
                ? AiEmpKnowledgeQuery::score($title, $body, $tokens)
                : 1.0;
            if ($score <= 0) {
                continue;
            }
            $scored[] = [
                'level' => 'public',
                'fact_marking' => 'site_published',
                'title' => $title,
                'text' => class_exists(AiEmpKnowledgeQuery::class, false)
                    ? AiEmpKnowledgeQuery::snippet($body, $tokens, self::TEXT_MAX)
                    : self::excerpt($body),
                'source_url' => $base . '/promo/' . rawurlencode($code) . '/',
                'module' => 'sites',
                'ref' => ['table' => 'base_promopages', 'id' => (int)($row['id'] ?? 0)],
                '_score' => $score,
            ];
        }

        usort($scored, static fn (array $a, array $b): int => ($b['_score'] <=> $a['_score']));
        foreach (array_slice($scored, 0, $limit) as $hit) {
            $hits[] = $hit;
        }

        $sources[] = 'sites';
        $payload['hits'] = $hits;
        $payload['sources'] = $sources;
        return $payload;
    }

    /** @return array<string,mixed>|null */
    private static function resolveHost(int $hostId): ?array
    {
        if (!class_exists(SiteHostsRepository::class, false) || !Database::tableExists('base_site_hosts')) {
            return null;
        }
        if ($hostId > 0) {
            $h = SiteHostsRepository::find($hostId);
            if (is_array($h) && !empty($h['enabled']) && (string)($h['host'] ?? '') !== '') {
                return $h;
            }
        }
        $h = SiteHostsRepository::findDefault();
        if (is_array($h) && (string)($h['host'] ?? '') !== '') {
            return $h;
        }
        return null;
    }

    /**
     * @param list<string> $tokens
     * @return list<array<string,mixed>>
     */
    private static function searchPages(array $tokens, int $hostId, int $limit): array
    {
        if (!Database::tableExists('base_page_categories')) {
            return [];
        }
        $hasHost = Database::columnExists('base_page_categories', 'site_host_id');
        $hostSelect = $hasHost ? ', site_host_id' : '';
        if (class_exists(AiEmpKnowledgeQuery::class, false)) {
            [$frag, $params] = AiEmpKnowledgeQuery::likeAndSql($tokens, ['name', 'link', 'content']);
        } else {
            $frag = 'name LIKE ? OR link LIKE ? OR content LIKE ?';
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], (string)($tokens[0] ?? '')) . '%';
            $params = [$like, $like, $like];
        }
        $sql = "SELECT id, name, parent_to, link, linkRW AS link_rw, content{$hostSelect}
                FROM base_page_categories
                WHERE enabled = 1 AND ({$frag})";
        if ($hasHost && $hostId > 0) {
            $sql .= ' AND (site_host_id = 0 OR site_host_id = ?)';
            $params[] = $hostId;
        }
        $sql .= ' ORDER BY id DESC LIMIT ' . (int)$limit;
        try {
            $st = Database::pdo()->prepare($sql);
            $st->execute($params);
            return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * @param list<string> $tokens
     * @return list<array<string,mixed>>
     */
    private static function searchPromos(array $tokens, int $limit): array
    {
        if (!Database::tableExists('base_promopages')) {
            return [];
        }
        if (class_exists(AiEmpKnowledgeQuery::class, false)) {
            [$frag, $params] = AiEmpKnowledgeQuery::likeAndSql($tokens, ['DESCR', 'CODE', 'META_DESCR', 'SYNONIMS']);
        } else {
            $frag = 'DESCR LIKE ? OR CODE LIKE ? OR META_DESCR LIKE ? OR SYNONIMS LIKE ?';
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], (string)($tokens[0] ?? '')) . '%';
            $params = [$like, $like, $like, $like];
        }
        try {
            $st = Database::pdo()->prepare(
                "SELECT ID AS id, DESCR AS descr, CODE AS code, META_DESCR AS meta_descr, SYNONIMS AS synonims
                 FROM base_promopages
                 WHERE ENABLED = 1 AND ({$frag})
                 ORDER BY ID DESC LIMIT " . (int)$limit
            );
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
