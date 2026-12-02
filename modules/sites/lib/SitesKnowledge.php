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
        $limit = max(1, min(20, (int)($payload['limit'] ?? 12)));
        $per = max(3, (int)ceil($limit / 2));
        $hostId = (int)($payload['host_id'] ?? 0);
        $host = self::resolveHost($hostId);
        if ($host === null) {
            return $payload;
        }
        $hostId = (int)$host['id'];
        $base = 'https://' . (string)$host['host'];

        $hits = is_array($payload['hits'] ?? null) ? $payload['hits'] : [];
        $sources = is_array($payload['sources'] ?? null) ? $payload['sources'] : [];

        foreach (self::searchPages($q, $hostId, $per) as $row) {
            $path = SitesFront::pageHref($row);
            if ($path === '' || $path === '#') {
                continue;
            }
            $url = preg_match('#^https?://#i', $path) ? $path : ($base . (str_starts_with($path, '/') ? $path : '/' . $path));
            $hits[] = [
                'level' => 'public',
                'fact_marking' => 'site_published',
                'title' => (string)($row['name'] ?? ''),
                'text' => self::excerpt((string)($row['content'] ?? '')),
                'source_url' => $url,
                'module' => 'sites',
                'ref' => ['table' => 'base_page_categories', 'id' => (int)($row['id'] ?? 0)],
            ];
        }

        foreach (self::searchPromos($q, $per) as $row) {
            $code = trim((string)($row['code'] ?? ''));
            if ($code === '') {
                continue;
            }
            $hits[] = [
                'level' => 'public',
                'fact_marking' => 'site_published',
                'title' => (string)($row['descr'] ?? $code),
                'text' => self::excerpt(trim((string)($row['meta_descr'] ?? '') . ' ' . (string)($row['synonims'] ?? ''))),
                'source_url' => $base . '/promo/' . rawurlencode($code) . '/',
                'module' => 'sites',
                'ref' => ['table' => 'base_promopages', 'id' => (int)($row['id'] ?? 0)],
            ];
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
     * @return list<array<string,mixed>>
     */
    private static function searchPages(string $q, int $hostId, int $limit): array
    {
        if (!Database::tableExists('base_page_categories')) {
            return [];
        }
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
        $hasHost = Database::columnExists('base_page_categories', 'site_host_id');
        $hostSelect = $hasHost ? ', site_host_id' : '';
        $sql = "SELECT id, name, parent_to, link, linkRW AS link_rw, content{$hostSelect}
                FROM base_page_categories
                WHERE enabled = 1
                  AND (name LIKE ? OR link LIKE ? OR content LIKE ?)";
        $params = [$like, $like, $like];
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
     * @return list<array<string,mixed>>
     */
    private static function searchPromos(string $q, int $limit): array
    {
        if (!Database::tableExists('base_promopages')) {
            return [];
        }
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
        try {
            $st = Database::pdo()->prepare(
                "SELECT ID AS id, DESCR AS descr, CODE AS code, META_DESCR AS meta_descr, SYNONIMS AS synonims
                 FROM base_promopages
                 WHERE ENABLED = 1
                   AND (DESCR LIKE ? OR CODE LIKE ? OR META_DESCR LIKE ? OR SYNONIMS LIKE ?)
                 ORDER BY ID DESC LIMIT " . (int)$limit
            );
            $st->execute([$like, $like, $like, $like]);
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
