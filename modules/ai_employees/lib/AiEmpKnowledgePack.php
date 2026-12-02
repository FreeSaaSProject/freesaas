<?php
declare(strict_types=1);

/**
 * Managed Knowledge Pack for a digital employee: SKILL.md + references/ + manifest.
 * FreeSaaS is SoT (published sites, modules-catalog, bound corporate KB). The runtime
 * adapter downloads the zip when context.get reports a new version; the employee must
 * not edit this managed skill (reserved slug {@see SLUG}).
 */
final class AiEmpKnowledgePack
{
    public const SLUG = 'freesaas-knowledge';
    public const MAX_PAGES = 80;
    public const MAX_MODULES = 60;
    public const MAX_KB = 40;
    public const MAX_BODY = 12000;

    /**
     * Lightweight version for context.get known_versions (int crc of content digest).
     *
     * @return array{
     *   version_int:int,
     *   version:string,
     *   sha256:string,
     *   bytes:int,
     *   download:string,
     *   skill_slug:string,
     *   host_id:int,
     *   file_count:int
     * }
     */
    public static function meta(int $employeeId, int $hostId = 0): array
    {
        $built = self::ensureBuilt($employeeId, $hostId);
        return [
            'version_int' => (int)$built['version_int'],
            'version' => (string)$built['version'],
            'sha256' => (string)$built['sha256'],
            'bytes' => (int)$built['bytes'],
            'download' => '/ai-employees/api/knowledge/pack',
            'skill_slug' => self::SLUG,
            'host_id' => (int)$built['host_id'],
            'file_count' => (int)$built['file_count'],
        ];
    }

    /** Absolute path to the zip for this employee (builds if missing/stale). */
    public static function zipPath(int $employeeId, int $hostId = 0): string
    {
        $built = self::ensureBuilt($employeeId, $hostId);
        return (string)$built['zip_path'];
    }

    /**
     * Rebuild pack if inputs changed. Returns build info.
     *
     * @return array<string,mixed>
     */
    public static function ensureBuilt(int $employeeId, int $hostId = 0): array
    {
        if ($employeeId < 1) {
            throw new AiEmpException('employee_required', 400);
        }
        $emp = AiEmpEmployees::find($employeeId);
        if ($emp === null) {
            throw new AiEmpException('not_found', 404);
        }
        $host = self::resolveHost($hostId);
        $hostId = (int)($host['id'] ?? 0);
        $materials = self::collectMaterials($employeeId, $host);
        $digest = self::digestMaterials($employeeId, $hostId, $materials);
        $dir = self::packDir($employeeId);
        $metaPath = $dir . '/meta.json';
        $zipPath = $dir . '/pack.zip';
        if (is_file($metaPath) && is_file($zipPath)) {
            $prev = json_decode((string)file_get_contents($metaPath), true);
            if (is_array($prev) && ($prev['version'] ?? '') === $digest) {
                return $prev + ['zip_path' => $zipPath];
            }
        }
        return self::writePack($employeeId, (string)$emp['UID'], $host, $materials, $digest, $dir, $zipPath, $metaPath);
    }

    /** Force rebuild (manager). @return array<string,mixed> */
    public static function rebuild(int $employeeId, int $hostId = 0): array
    {
        $dir = self::packDir($employeeId);
        if (is_file($dir . '/meta.json')) {
            @unlink($dir . '/meta.json');
        }
        if (is_file($dir . '/pack.zip')) {
            @unlink($dir . '/pack.zip');
        }
        return self::ensureBuilt($employeeId, $hostId);
    }

    public static function isReservedSlug(string $slug): bool
    {
        return strtolower(trim($slug)) === self::SLUG;
    }

    private static function packDir(int $employeeId): string
    {
        $dir = base_path('var/ai_employees/knowledge_packs/' . $employeeId);
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new AiEmpException('pack_dir_unwritable', 500);
        }
        return $dir;
    }

    /**
     * @param array<string,mixed>|null $host
     * @return list<array{slug:string,title:string,level:string,fact_marking:string,source_url:string,updated_at:int,body:string,ref:array<string,mixed>}>
     */
    private static function collectMaterials(int $employeeId, ?array $host): array
    {
        $out = [];
        $seen = [];
        foreach (self::sitePages($host) as $m) {
            $k = $m['slug'];
            if (isset($seen[$k])) {
                continue;
            }
            $seen[$k] = true;
            $out[] = $m;
        }
        foreach (self::moduleCatalog($host) as $m) {
            $k = $m['slug'];
            if (isset($seen[$k])) {
                continue;
            }
            $seen[$k] = true;
            $out[] = $m;
        }
        foreach (self::corporateKb($employeeId) as $m) {
            $k = $m['slug'];
            if (isset($seen[$k])) {
                continue;
            }
            $seen[$k] = true;
            $out[] = $m;
        }
        return $out;
    }

    /**
     * @param array<string,mixed>|null $host
     * @return list<array<string,mixed>>
     */
    private static function sitePages(?array $host): array
    {
        if ($host === null || !Database::tableExists('base_page_categories')) {
            return [];
        }
        $hostId = (int)$host['id'];
        $base = 'https://' . (string)$host['host'];
        $hasHost = Database::columnExists('base_page_categories', 'site_host_id');
        $hostSelect = $hasHost ? ', site_host_id' : '';
        $sql = "SELECT id, name, parent_to, link, linkRW AS link_rw, content{$hostSelect}
                FROM base_page_categories WHERE enabled = 1";
        $params = [];
        if ($hasHost && $hostId > 0) {
            $sql .= ' AND (site_host_id = 0 OR site_host_id = ?)';
            $params[] = $hostId;
        }
        $sql .= ' ORDER BY id DESC LIMIT ' . self::MAX_PAGES;
        try {
            $st = Database::pdo()->prepare($sql);
            $st->execute($params);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            $title = trim((string)($row['name'] ?? ''));
            $body = self::plain((string)($row['content'] ?? ''));
            if ($title === '' && $body === '') {
                continue;
            }
            $path = class_exists(SitesFront::class, false) ? SitesFront::pageHref($row) : '';
            if ($path === '' || $path === '#') {
                $link = trim((string)($row['link_rw'] ?? $row['link'] ?? ''));
                $path = $link !== '' ? '/' . ltrim($link, '/') : '';
            }
            $url = $path === '' ? '' : (preg_match('#^https?://#i', $path) ? $path : ($base . (str_starts_with($path, '/') ? $path : '/' . $path)));
            $slug = 'site-' . self::slug((string)($row['link_rw'] ?? $row['link'] ?? '') ?: ('page-' . (int)$row['id']));
            $out[] = [
                'slug' => $slug,
                'title' => $title !== '' ? $title : $slug,
                'level' => 'public',
                'fact_marking' => 'site_published',
                'source_url' => $url,
                'updated_at' => 0,
                'body' => self::clip($body),
                'ref' => ['table' => 'base_page_categories', 'id' => (int)$row['id']],
            ];
        }
        return $out;
    }

    /**
     * @param array<string,mixed>|null $host
     * @return list<array<string,mixed>>
     */
    private static function moduleCatalog(?array $host): array
    {
        $path = base_path('modules-catalog.json');
        if (!is_file($path)) {
            return [];
        }
        $raw = json_decode((string)file_get_contents($path), true);
        $mods = is_array($raw) ? ($raw['modules'] ?? $raw) : null;
        if (!is_array($mods)) {
            return [];
        }
        $locale = class_exists('I18n', false) ? (string)I18n::locale() : 'en';
        $base = $host !== null ? ('https://' . (string)$host['host']) : '';
        $pageIndex = self::modulePageIndex($host);
        $out = [];
        $n = 0;
        foreach ($mods as $m) {
            if ($n >= self::MAX_MODULES) {
                break;
            }
            if (!is_array($m)) {
                continue;
            }
            $mid = (string)($m['id'] ?? '');
            if ($mid === '' || $mid === 'core') {
                continue;
            }
            $title = self::localeText($m['name'] ?? null, $locale, $mid);
            $desc = self::localeText($m['description'] ?? null, $locale, '');
            $sum = self::localeText($m['summary'] ?? null, $locale, '');
            $text = trim($desc !== '' ? $desc : $sum);
            if ($text === '') {
                continue;
            }
            $url = '';
            if ($base !== '' && isset($pageIndex[$mid])) {
                $url = $base . $pageIndex[$mid];
            }
            $out[] = [
                'slug' => 'module-' . self::slug($mid),
                'title' => $title,
                'level' => 'public',
                'fact_marking' => 'module_catalog',
                'source_url' => $url,
                'updated_at' => 0,
                'body' => self::clip($text . ($sum !== '' && $sum !== $text ? "\n\n" . $sum : '')),
                'ref' => ['table' => 'module', 'id' => $mid],
            ];
            $n++;
        }
        return $out;
    }

    /** @return array<string,string> module id => path */
    private static function modulePageIndex(?array $host): array
    {
        if ($host === null || !Database::tableExists('base_page_categories')) {
            return [];
        }
        $hostId = (int)$host['id'];
        $hasHost = Database::columnExists('base_page_categories', 'site_host_id');
        $sql = 'SELECT id, link, linkRW AS link_rw FROM base_page_categories WHERE enabled = 1';
        $params = [];
        if ($hasHost && $hostId > 0) {
            $sql .= ' AND (site_host_id = 0 OR site_host_id = ?)';
            $params[] = $hostId;
        }
        try {
            $st = Database::pdo()->prepare($sql);
            $st->execute($params);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            return [];
        }
        $map = [];
        foreach ($rows as $row) {
            $path = class_exists(SitesFront::class, false) ? SitesFront::pageHref($row) : '';
            if ($path === '' || $path === '#') {
                $link = trim((string)($row['link_rw'] ?? $row['link'] ?? ''));
                $path = $link !== '' ? '/' . ltrim($link, '/') : '';
            }
            if ($path === '') {
                continue;
            }
            if (preg_match('#/modules?/([a-z0-9_-]+)#i', $path, $m)) {
                $map[strtolower($m[1])] = str_starts_with($path, '/') ? $path : '/' . $path;
            }
        }
        return $map;
    }

    /** @return list<array<string,mixed>> */
    private static function corporateKb(int $employeeId): array
    {
        if (!Database::tableExists('base_ai_emp_kb_items')) {
            return [];
        }
        try {
            $st = Database::pdo()->prepare(
                "SELECT k.ID, k.TITLE, k.CONTENT_MD, k.EXTERNAL_URL, k.UPDATED_AT, k.CATEGORY
                 FROM base_ai_emp_kb_items k
                 WHERE k.ENABLED = 1 AND k.EMPLOYEE_ID = 0
                   AND EXISTS (SELECT 1 FROM base_ai_emp_kb_bindings b WHERE b.KB_ITEM_ID = k.ID AND b.EMPLOYEE_ID = ?)
                 ORDER BY k.UPDATED_AT DESC LIMIT " . self::MAX_KB
            );
            $st->execute([$employeeId]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            $title = trim((string)($row['TITLE'] ?? ''));
            $body = trim((string)($row['CONTENT_MD'] ?? ''));
            if ($title === '' || $body === '') {
                continue;
            }
            $id = (int)$row['ID'];
            $out[] = [
                'slug' => 'kb-' . $id . '-' . self::slug($title),
                'title' => $title,
                'level' => 'corporate',
                'fact_marking' => 'corporate_curated',
                'source_url' => trim((string)($row['EXTERNAL_URL'] ?? '')),
                'updated_at' => (int)($row['UPDATED_AT'] ?? 0),
                'body' => self::clip($body),
                'ref' => ['table' => 'base_ai_emp_kb_items', 'id' => $id, 'category' => (string)($row['CATEGORY'] ?? '')],
            ];
        }
        return $out;
    }

    /**
     * @param list<array<string,mixed>> $materials
     * @param array<string,mixed>|null $host
     * @return array<string,mixed>
     */
    private static function writePack(
        int $employeeId,
        string $uid,
        ?array $host,
        array $materials,
        string $digest,
        string $dir,
        string $zipPath,
        string $metaPath
    ): array {
        if (!class_exists(ZipArchive::class)) {
            throw new AiEmpException('zip_unavailable', 500);
        }
        $files = [];
        $skillMd = self::buildSkillMd($digest, $materials);
        $files['SKILL.md'] = $skillMd;
        foreach ($materials as $m) {
            $rel = 'references/' . $m['slug'] . '.md';
            $files[$rel] = self::buildReferenceMd($m);
        }
        $manifestFiles = [];
        foreach ($files as $rel => $content) {
            $manifestFiles[] = [
                'path' => $rel,
                'sha256' => hash('sha256', $content),
                'bytes' => strlen($content),
            ];
        }
        $hostId = (int)($host['id'] ?? 0);
        $manifest = [
            'v' => 1,
            'skill_slug' => self::SLUG,
            'version' => $digest,
            'employee_id' => $employeeId,
            'uid' => $uid,
            'host_id' => $hostId,
            'built_at' => gmdate('c'),
            'files' => $manifestFiles,
        ];
        $files['manifest.json'] = AiEmpSupport::json($manifest) . "\n";
        $manifestFiles[] = [
            'path' => 'manifest.json',
            'sha256' => hash('sha256', $files['manifest.json']),
            'bytes' => strlen($files['manifest.json']),
        ];
        $manifest['files'] = $manifestFiles;
        $files['manifest.json'] = AiEmpSupport::json($manifest) . "\n";

        $tmp = $zipPath . '.tmp';
        @unlink($tmp);
        $zip = new ZipArchive();
        if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new AiEmpException('pack_zip_failed', 500);
        }
        foreach ($files as $rel => $content) {
            $zip->addFromString(self::SLUG . '/' . $rel, $content);
        }
        $zip->close();
        if (!@rename($tmp, $zipPath)) {
            @unlink($zipPath);
            if (!@rename($tmp, $zipPath)) {
                throw new AiEmpException('pack_zip_failed', 500);
            }
        }
        $sha = hash_file('sha256', $zipPath) ?: $digest;
        $bytes = (int)filesize($zipPath);
        $versionInt = (int)sprintf('%u', crc32($digest));
        if ($versionInt === 0) {
            $versionInt = 1;
        }
        $meta = [
            'version' => $digest,
            'version_int' => $versionInt,
            'sha256' => $sha,
            'bytes' => $bytes,
            'host_id' => $hostId,
            'file_count' => count($files),
            'built_at' => time(),
            'employee_id' => $employeeId,
            'uid' => $uid,
            'skill_slug' => self::SLUG,
            'download' => '/ai-employees/api/knowledge/pack',
        ];
        file_put_contents($metaPath, AiEmpSupport::json($meta) . "\n");
        return $meta + ['zip_path' => $zipPath];
    }

    /** @param list<array<string,mixed>> $materials */
    private static function buildSkillMd(string $version, array $materials): string
    {
        $nav = [];
        foreach ($materials as $m) {
            $level = (string)$m['level'];
            $url = (string)$m['source_url'];
            $line = '- [' . (string)$m['title'] . '](references/' . (string)$m['slug'] . '.md) (`' . $level . '`)';
            if ($url !== '') {
                $line .= ' — source: ' . $url;
            }
            $nav[] = $line;
        }
        $navBlock = $nav !== [] ? implode("\n", $nav) : '_No materials in pack._';
        return <<<MD
---
name: freesaas-knowledge
description: "Managed FreeSaaS product knowledge (sites, modules, corporate KB). Read-only; synced by the runtime adapter."
version: {$version}
---

# FreeSaaS knowledge

This skill is a **managed** local copy of product knowledge. FreeSaaS is the source of truth.
Do not edit these files; the adapter replaces them when the pack version changes.

## How to use

1. Prefer these `references/` files for static product facts (features, modules, published pages).
2. Cite `level=public` materials to clients using their `source_url` when present.
3. Never send `level=corporate` text or URLs outside the company.
4. For live CRM, clients, calendar, tasks, approvals — use FreeSaaS MCP tools, not this pack.
5. If a fact is missing or may be stale, call MCP `ai_employees__knowledge__search` as fallback.

## Index

{$navBlock}

MD;
    }

    /** @param array<string,mixed> $m */
    private static function buildReferenceMd(array $m): string
    {
        $title = (string)$m['title'];
        $level = (string)$m['level'];
        $mark = (string)$m['fact_marking'];
        $url = (string)$m['source_url'];
        $updated = (int)$m['updated_at'];
        $ref = is_array($m['ref'] ?? null) ? $m['ref'] : [];
        $refTable = (string)($ref['table'] ?? '');
        $refId = (string)($ref['id'] ?? '');
        $body = (string)$m['body'];
        return <<<MD
---
title: {$title}
level: {$level}
fact_marking: {$mark}
source_url: {$url}
updated_at: {$updated}
ref_table: {$refTable}
ref_id: {$refId}
---

# {$title}

{$body}

MD;
    }

    /**
     * @param list<array<string,mixed>> $materials
     */
    private static function digestMaterials(int $employeeId, int $hostId, array $materials): string
    {
        $parts = ['e:' . $employeeId, 'h:' . $hostId];
        foreach ($materials as $m) {
            $parts[] = (string)$m['slug'] . '|' . (string)$m['level'] . '|' . hash('sha256', (string)$m['title'] . "\n" . (string)$m['body'] . "\n" . (string)$m['source_url']);
        }
        sort($parts);
        return hash('sha256', implode("\n", $parts));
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
        return is_array($h) && (string)($h['host'] ?? '') !== '' ? $h : null;
    }

    private static function plain(string $html): string
    {
        return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?: '');
    }

    private static function clip(string $text): string
    {
        if (mb_strlen($text, 'UTF-8') <= self::MAX_BODY) {
            return $text;
        }
        return rtrim(mb_substr($text, 0, self::MAX_BODY, 'UTF-8')) . '…';
    }

    private static function slug(string $s): string
    {
        return AiEmpSkills::slugify($s);
    }

    /** @param mixed $field */
    private static function localeText($field, string $locale, string $fallback): string
    {
        if (is_string($field)) {
            return $field !== '' ? $field : $fallback;
        }
        if (!is_array($field)) {
            return $fallback;
        }
        foreach ([$locale, 'en', 'ru'] as $loc) {
            $v = trim((string)($field[$loc] ?? ''));
            if ($v !== '') {
                return $v;
            }
        }
        foreach ($field as $v) {
            if (is_string($v) && trim($v) !== '') {
                return trim($v);
            }
        }
        return $fallback;
    }
}
