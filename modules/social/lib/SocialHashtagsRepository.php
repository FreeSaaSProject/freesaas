<?php
declare(strict_types=1);

final class SocialHashtagsRepository
{
    /** @return array<string,mixed>|null */
    public static function find(int $id): ?array
    {
        if ($id < 1 || !Database::tableExists('base_social_hashtags')) {
            return null;
        }
        $names = self::hasNamesColumn() ? ', NAMES_JSON AS names_json' : ', NULL AS names_json';
        $st = Database::pdo()->prepare(
            'SELECT ID AS id, NAME AS name' . $names . ', SLUG AS slug, NOTES AS notes, DT_CREATE AS dt_create
             FROM base_social_hashtags WHERE ID = ?'
        );
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }

        return self::normalize($row);
    }

    /** @return array<string,mixed>|null */
    public static function findBySlug(string $slug): ?array
    {
        $slug = self::slugify($slug);
        if ($slug === '' || !Database::tableExists('base_social_hashtags')) {
            return null;
        }
        $names = self::hasNamesColumn() ? ', NAMES_JSON AS names_json' : ', NULL AS names_json';
        $st = Database::pdo()->prepare(
            'SELECT ID AS id, NAME AS name' . $names . ', SLUG AS slug, NOTES AS notes, DT_CREATE AS dt_create
             FROM base_social_hashtags WHERE SLUG = ? LIMIT 1'
        );
        $st->execute([$slug]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }

        return self::normalize($row);
    }

    /** @return list<array<string,mixed>> */
    public static function listAll(): array
    {
        if (!Database::tableExists('base_social_hashtags')) {
            return [];
        }
        $sql = self::hasNamesColumn()
            ? 'SELECT ID AS id, NAME AS name, NAMES_JSON AS names_json, SLUG AS slug, NOTES AS notes, DT_CREATE AS dt_create
               FROM base_social_hashtags ORDER BY NAME ASC'
            : 'SELECT ID AS id, NAME AS name, NULL AS names_json, SLUG AS slug, NOTES AS notes, DT_CREATE AS dt_create
               FROM base_social_hashtags ORDER BY NAME ASC';
        $st = Database::pdo()->query($sql);
        $out = [];
        while ($st && ($row = $st->fetch(PDO::FETCH_ASSOC))) {
            $out[] = self::normalize($row);
        }

        return $out;
    }

    /**
     * Top hashtags by usage on live storefront posts for a channel.
     *
     * @return list<array<string,mixed>>
     */
    public static function topForChannel(int $channelId, int $limit = 8): array
    {
        if ($channelId < 1 || $limit < 1 || !Database::tableExists('base_social_hashtags')
            || !Database::tableExists('base_social_post_hashtags')
            || !Database::tableExists('base_social_posts')
        ) {
            return [];
        }
        $limit = max(1, min(48, $limit));
        $now = time();
        $names = self::hasNamesColumn() ? ', h.NAMES_JSON AS names_json' : ', NULL AS names_json';
        $st = Database::pdo()->prepare(
            'SELECT h.ID AS id, h.NAME AS name' . $names . ', h.SLUG AS slug, h.NOTES AS notes, h.DT_CREATE AS dt_create,
                    COUNT(*) AS usage_count
             FROM base_social_hashtags h
             INNER JOIN base_social_post_hashtags ph ON ph.HASHTAG_ID = h.ID
             INNER JOIN base_social_posts p ON p.ID = ph.POST_ID
             WHERE p.CHANNEL_ID = ?
               AND p.CONTENT_STATUS IN (\'approved\',\'scheduled\')
               AND (p.PUBLISH_AT = 0 OR p.PUBLISH_AT <= ?)
               AND p.SLUG <> \'\'
             GROUP BY h.ID
             ORDER BY usage_count DESC, h.NAME ASC
             LIMIT ' . $limit
        );
        $st->execute([$channelId, $now]);
        $out = [];
        while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            $n = self::normalize($row);
            $n['usage_count'] = (int)($row['usage_count'] ?? 0);
            $out[] = $n;
        }

        return $out;
    }

    /**
     * Localized label; falls back to NAME.
     * For non-ru locales: if NAME is Cyrillic and NAMES_JSON has no translation,
     * prefer a humanized slug (or names.en) so EN/zh storefronts do not show Russian.
     *
     * @param array<string,mixed> $row
     */
    public static function displayName(array $row, string $locale = ''): string
    {
        $fallback = trim((string)($row['name'] ?? ''));
        $locale = strtolower(trim($locale));
        if ($locale === '' && class_exists('SitesHostContext', false)) {
            $locale = strtolower(SitesHostContext::locale());
        }
        if ($locale === '' && class_exists('I18n', false)) {
            $locale = strtolower((string)I18n::locale());
        }
        $names = is_array($row['names'] ?? null) ? $row['names'] : self::decodeNames((string)($row['names_json'] ?? ''));
        if ($locale !== '' && isset($names[$locale]) && trim((string)$names[$locale]) !== '') {
            return trim((string)$names[$locale]);
        }
        // en ← en-US etc.
        $short = $locale;
        if ($locale !== '' && strpos($locale, '-') !== false) {
            $short = substr($locale, 0, (int)strpos($locale, '-'));
            if (isset($names[$short]) && trim((string)$names[$short]) !== '') {
                return trim((string)$names[$short]);
            }
        }
        $isRu = $short === 'ru' || $short === '';
        if (!$isRu) {
            if (isset($names['en']) && trim((string)$names['en']) !== '') {
                return trim((string)$names['en']);
            }
            if (self::hasCyrillic($fallback)) {
                $fromSlug = self::labelFromSlug((string)($row['slug'] ?? ''));
                if ($fromSlug !== '') {
                    return $fromSlug;
                }
            }
        }

        return $fallback;
    }

    private static function hasCyrillic(string $s): bool
    {
        return $s !== '' && (bool)preg_match('/\p{Cyrillic}/u', $s);
    }

    /** automation → Automation; ai-agents → AI Agents */
    private static function labelFromSlug(string $slug): string
    {
        $slug = trim(strtolower($slug), '-');
        if ($slug === '') {
            return '';
        }
        $acronyms = [
            'ai' => 'AI',
            'mcp' => 'MCP',
            'crm' => 'CRM',
            'api' => 'API',
            'seo' => 'SEO',
            'saas' => 'SaaS',
            'llm' => 'LLM',
        ];
        $parts = [];
        foreach (explode('-', $slug) as $part) {
            if ($part === '') {
                continue;
            }
            $parts[] = $acronyms[$part] ?? mb_convert_case($part, MB_CASE_TITLE, 'UTF-8');
        }

        return implode(' ', $parts);
    }

    /** @param array<string,mixed> $data */
    public static function create(array $data): int
    {
        $name = trim((string)($data['name'] ?? ''));
        $slug = trim((string)($data['slug'] ?? ''));
        if ($slug === '') {
            $slug = self::slugify($name);
        } else {
            $slug = self::slugify($slug);
        }
        $namesJson = self::encodeNames($data['names'] ?? null, $data);
        if (self::hasNamesColumn()) {
            Database::pdo()->prepare(
                'INSERT INTO base_social_hashtags (NAME, NAMES_JSON, SLUG, NOTES, DT_CREATE) VALUES (?,?,?,?,?)'
            )->execute([
                substr($name, 0, 128),
                $namesJson,
                substr($slug, 0, 128),
                (string)($data['notes'] ?? ''),
                time(),
            ]);
        } else {
            Database::pdo()->prepare(
                'INSERT INTO base_social_hashtags (NAME, SLUG, NOTES, DT_CREATE) VALUES (?,?,?,?)'
            )->execute([
                substr($name, 0, 128),
                substr($slug, 0, 128),
                (string)($data['notes'] ?? ''),
                time(),
            ]);
        }
        $id = (int)Database::pdo()->lastInsertId();
        SocialJournal::log('hashtag.create', 'hashtag', $id, []);

        return $id;
    }

    /** @param array<string,mixed> $data */
    public static function update(int $id, array $data): void
    {
        $row = self::find($id);
        if ($row === null) {
            throw new InvalidArgumentException('hashtag not found');
        }
        $name = array_key_exists('name', $data) ? trim((string)$data['name']) : (string)$row['name'];
        $slug = array_key_exists('slug', $data) ? trim((string)$data['slug']) : (string)$row['slug'];
        if ($slug === '') {
            $slug = self::slugify($name);
        } else {
            $slug = self::slugify($slug);
        }
        $namesJson = array_key_exists('names', $data) || array_key_exists('name_ru', $data) || array_key_exists('name_en', $data)
            ? self::encodeNames($data['names'] ?? $row['names'], $data)
            : (string)($row['names_json'] ?? '');
        if (self::hasNamesColumn()) {
            Database::pdo()->prepare(
                'UPDATE base_social_hashtags SET NAME=?, NAMES_JSON=?, SLUG=?, NOTES=? WHERE ID=?'
            )->execute([
                substr($name, 0, 128),
                $namesJson !== '' ? $namesJson : null,
                substr($slug, 0, 128),
                (string)($data['notes'] ?? $row['notes']),
                $id,
            ]);
        } else {
            Database::pdo()->prepare(
                'UPDATE base_social_hashtags SET NAME=?, SLUG=?, NOTES=? WHERE ID=?'
            )->execute([
                substr($name, 0, 128),
                substr($slug, 0, 128),
                (string)($data['notes'] ?? $row['notes']),
                $id,
            ]);
        }
        SocialJournal::log('hashtag.update', 'hashtag', $id, []);
    }

    public static function delete(int $id): void
    {
        if ($id < 1) {
            return;
        }
        Database::pdo()->prepare('DELETE FROM base_social_post_hashtags WHERE HASHTAG_ID = ?')->execute([$id]);
        Database::pdo()->prepare('DELETE FROM base_social_hashtags WHERE ID = ?')->execute([$id]);
        SocialJournal::log('hashtag.delete', 'hashtag', $id, []);
    }

    public static function slugify(string $s): string
    {
        $s = mb_strtolower(trim($s), 'UTF-8');
        $s = preg_replace('/[^\p{L}\p{N}]+/u', '-', $s) ?? '';
        $s = trim($s, '-');

        return $s !== '' ? $s : 'tag';
    }

    /** @param array<string,mixed> $row */
    private static function normalize(array $row): array
    {
        $row['id'] = (int)$row['id'];
        $row['dt_create'] = (int)($row['dt_create'] ?? 0);
        $row['names_json'] = (string)($row['names_json'] ?? '');
        $row['names'] = self::decodeNames($row['names_json']);
        if (!array_key_exists('notes', $row)) {
            $row['notes'] = '';
        }

        return $row;
    }

    /** @return array<string,string> */
    private static function decodeNames(string $json): array
    {
        if ($json === '') {
            return [];
        }
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return [];
        }
        $out = [];
        foreach ($decoded as $k => $v) {
            $loc = strtolower(trim((string)$k));
            $label = trim((string)$v);
            if ($loc === '' || $label === '') {
                continue;
            }
            $out[$loc] = substr($label, 0, 128);
        }

        return $out;
    }

    /**
     * @param mixed $names
     * @param array<string,mixed> $data
     */
    private static function encodeNames($names, array $data): string
    {
        $map = is_array($names) ? $names : [];
        foreach (['ru' => 'name_ru', 'en' => 'name_en', 'zh' => 'name_zh'] as $loc => $key) {
            if (array_key_exists($key, $data)) {
                $map[$loc] = trim((string)$data[$key]);
            }
        }
        $clean = [];
        foreach ($map as $k => $v) {
            $loc = strtolower(trim((string)$k));
            $label = trim((string)$v);
            if ($loc === '' || $label === '') {
                continue;
            }
            $clean[$loc] = substr($label, 0, 128);
        }
        if ($clean === []) {
            return '';
        }

        return (string)json_encode($clean, JSON_UNESCAPED_UNICODE);
    }

    private static function hasNamesColumn(): bool
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }
        if (!Database::tableExists('base_social_hashtags')) {
            return $cached = false;
        }
        $st = Database::pdo()->prepare(
            'SELECT 1 FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1'
        );
        $st->execute(['base_social_hashtags', 'NAMES_JSON']);

        return $cached = (bool)$st->fetchColumn();
    }
}
