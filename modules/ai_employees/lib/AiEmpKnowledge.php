<?php
declare(strict_types=1);

/**
 * Federated knowledge search for digital employees (sites as public SoT).
 * Local sources (KB / memory / skills / module catalog) + EventBus collectors
 * (`ai_employees.knowledge.collect`) from sites/catalog. Hits carry level + source_url
 * so the runtime can cite public pages to clients without copying articles into corporate KB.
 */
final class AiEmpKnowledge
{
    public const LEVELS = ['public', 'corporate', 'job', 'personal'];
    private const TEXT_MAX = 800;
    private const LIMIT_MAX = 20;

    /**
     * @param array{q?:string,limit?:int,levels?:list<string>|string,host_id?:int} $opts
     * @return array{ok:true,q:string,hits:list<array<string,mixed>>,sources:list<string>}
     */
    public static function search(int $employeeId, array $opts): array
    {
        $q = AiEmpSupport::str($opts['q'] ?? '', 200);
        if ($q === '') {
            throw new AiEmpException('q_required', 400);
        }
        $limit = AiEmpSupport::int($opts['limit'] ?? 12, 1, self::LIMIT_MAX, 12);
        $levels = self::parseLevels($opts['levels'] ?? null);
        $hostId = AiEmpSupport::int($opts['host_id'] ?? 0, 0, PHP_INT_MAX, 0);
        $tokens = AiEmpKnowledgeQuery::tokens($q);
        if ($tokens === []) {
            $tokens = [mb_strtolower($q, 'UTF-8')];
        }

        $payload = EventBus::emit('ai_employees.knowledge.collect', [
            'q' => $q,
            'tokens' => $tokens,
            'limit' => $limit,
            'levels' => $levels,
            'host_id' => $hostId,
            'employee_id' => $employeeId,
            'hits' => [],
            'sources' => [],
        ]);
        if (!is_array($payload)) {
            $payload = ['hits' => [], 'sources' => []];
        }

        $hits = is_array($payload['hits'] ?? null) ? $payload['hits'] : [];
        $sources = is_array($payload['sources'] ?? null) ? $payload['sources'] : [];

        self::appendLocal($hits, $sources, $employeeId, $q, $tokens, $levels, $limit, $hostId);

        $hits = self::normalizeAndDedupe($hits, $levels, $limit, $tokens);

        return [
            'ok' => true,
            'q' => $q,
            'hits' => $hits,
            'sources' => array_values(array_unique(array_map('strval', $sources))),
            'hint' => 'Prefer local freesaas-knowledge skill when synced. Cite level=public source_url to clients. Do not send corporate/personal/job text outside.',
        ];
    }

    /**
     * @param list<array<string,mixed>> $hits
     * @param list<string> $sources
     * @param list<string> $levels
     */
    /**
     * @param list<string> $tokens
     * @param list<string> $levels
     */
    private static function appendLocal(
        array &$hits,
        array &$sources,
        int $employeeId,
        string $q,
        array $tokens,
        array $levels,
        int $limit,
        int $hostId = 0
    ): void {
        $wantCorporate = in_array('corporate', $levels, true);
        $wantPersonal = in_array('personal', $levels, true);
        $wantJob = in_array('job', $levels, true);
        $wantPublic = in_array('public', $levels, true);
        $per = max(3, (int)ceil($limit / 2));

        if ($wantCorporate || $wantPersonal) {
            $scope = '';
            if ($wantCorporate && !$wantPersonal) {
                $scope = 'corporate';
            } elseif ($wantPersonal && !$wantCorporate) {
                $scope = 'personal';
            }
            foreach (AiEmpKb::search($employeeId, $q, $scope, $per) as $row) {
                $isCorp = (string)($row['scope'] ?? '') === 'corporate'
                    || (int)($row['EMPLOYEE_ID'] ?? -1) === 0;
                $title = (string)($row['TITLE'] ?? '');
                $text = (string)($row['CONTENT_MD'] ?? '');
                $hits[] = [
                    'level' => $isCorp ? 'corporate' : 'personal',
                    'fact_marking' => (string)($row['fact_marking'] ?? ($isCorp ? 'corporate_curated' : 'personal_note')),
                    'title' => $title,
                    'text' => AiEmpKnowledgeQuery::snippet($text, $tokens, self::TEXT_MAX),
                    'source_url' => (string)($row['EXTERNAL_URL'] ?? ''),
                    'module' => 'ai_employees',
                    'ref' => ['table' => 'base_ai_emp_kb_items', 'id' => (int)($row['ID'] ?? 0)],
                    '_score' => AiEmpKnowledgeQuery::score($title, $text, $tokens),
                ];
            }
            $sources[] = 'ai_employees.kb';
        }

        if ($wantPersonal) {
            foreach (AiEmpMemory::search($employeeId, ['q' => $q, 'limit' => $per]) as $row) {
                $title = (string)($row['TITLE'] ?? '');
                $text = (string)($row['BODY_MD'] ?? '');
                $hits[] = [
                    'level' => 'personal',
                    'fact_marking' => 'personal_note',
                    'title' => $title,
                    'text' => AiEmpKnowledgeQuery::snippet($text, $tokens, self::TEXT_MAX),
                    'source_url' => '',
                    'module' => 'ai_employees',
                    'ref' => ['table' => 'base_ai_emp_memories', 'id' => (int)($row['ID'] ?? 0)],
                    '_score' => AiEmpKnowledgeQuery::score($title, $text, $tokens),
                ];
            }
            $sources[] = 'ai_employees.memory';
        }

        if ($wantJob) {
            foreach (AiEmpSkills::search($employeeId, $q, $per) as $row) {
                $title = (string)($row['TITLE'] ?? '');
                $text = trim((string)($row['DESCRIPTION'] ?? ''));
                $hits[] = [
                    'level' => 'job',
                    'fact_marking' => 'skill',
                    'title' => $title,
                    'text' => AiEmpKnowledgeQuery::snippet($text, $tokens, self::TEXT_MAX),
                    'source_url' => '',
                    'module' => 'ai_employees',
                    'ref' => ['table' => 'base_ai_emp_skills', 'id' => (int)($row['ID'] ?? 0)],
                    '_score' => AiEmpKnowledgeQuery::score($title, $text, $tokens),
                ];
            }
            $sources[] = 'ai_employees.skills';
        }

        if ($wantPublic) {
            self::appendModuleCatalog($hits, $sources, $tokens, $per, $hostId);
        }
    }

    /**
     * Lightweight public layer: modules-catalog.json. source_url only when a published sites page matches.
     *
     * @param list<array<string,mixed>> $hits
     * @param list<string> $sources
     * @param list<string> $tokens
     */
    private static function appendModuleCatalog(array &$hits, array &$sources, array $tokens, int $limit, int $hostId = 0): void
    {
        $path = base_path('modules-catalog.json');
        if (!is_file($path)) {
            return;
        }
        $raw = json_decode((string)file_get_contents($path), true);
        $mods = is_array($raw) ? ($raw['modules'] ?? $raw) : null;
        if (!is_array($mods)) {
            return;
        }
        $locale = class_exists('I18n', false) ? (string)I18n::locale() : 'en';
        $pageIndex = [];
        $base = '';
        if (class_exists(SiteHostsRepository::class, false) && Database::tableExists('base_site_hosts')) {
            $h = $hostId > 0 ? SiteHostsRepository::find($hostId) : null;
            if (!is_array($h)) {
                $h = SiteHostsRepository::findDefault();
            }
            if (is_array($h) && (string)($h['host'] ?? '') !== '') {
                $base = 'https://' . (string)$h['host'];
                $pageIndex = self::modulePageIndex((int)$h['id']);
            }
        }
        $scored = [];
        foreach ($mods as $m) {
            if (!is_array($m)) {
                continue;
            }
            $mid = (string)($m['id'] ?? '');
            if ($mid === '' || $mid === 'core') {
                continue;
            }
            $title = self::catalogLocaleText($m['name'] ?? null, $locale, $mid);
            $desc = self::catalogLocaleText($m['description'] ?? null, $locale, '');
            $sum = self::catalogLocaleText($m['summary'] ?? null, $locale, '');
            $text = trim($desc !== '' ? $desc : $sum);
            if ($text === '') {
                continue;
            }
            $score = AiEmpKnowledgeQuery::score($title . ' ' . $mid, $text . ' ' . $sum, $tokens);
            if ($score <= 0) {
                continue;
            }
            $url = '';
            if ($base !== '' && isset($pageIndex[strtolower($mid)])) {
                $url = $base . $pageIndex[strtolower($mid)];
            }
            $scored[] = [
                'level' => 'public',
                'fact_marking' => 'module_catalog',
                'title' => $title,
                'text' => AiEmpKnowledgeQuery::snippet($text, $tokens, self::TEXT_MAX),
                'source_url' => $url,
                'module' => 'ai_employees',
                'ref' => ['table' => 'module', 'id' => $mid],
                '_score' => $score,
            ];
        }
        usort($scored, static fn (array $a, array $b): int => ($b['_score'] <=> $a['_score']));
        $n = 0;
        foreach ($scored as $hit) {
            if ($n >= $limit) {
                break;
            }
            $hits[] = $hit;
            $n++;
        }
        if ($n > 0) {
            $sources[] = 'modules-catalog';
        }
    }

    /** @return array<string,string> */
    private static function modulePageIndex(int $hostId): array
    {
        if (!Database::tableExists('base_page_categories')) {
            return [];
        }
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
            if ($path !== '' && preg_match('#/modules?/([a-z0-9_-]+)#i', $path, $m)) {
                $map[strtolower($m[1])] = str_starts_with($path, '/') ? $path : '/' . $path;
            }
        }
        return $map;
    }

    /**
     * @param mixed $raw
     * @return list<string>
     */
    private static function parseLevels($raw): array
    {
        if (is_string($raw) && $raw !== '') {
            $raw = preg_split('/\s*,\s*/', $raw) ?: [];
        }
        if (!is_array($raw) || $raw === []) {
            return self::LEVELS;
        }
        $out = [];
        foreach ($raw as $l) {
            $l = strtolower(trim((string)$l));
            if (in_array($l, self::LEVELS, true)) {
                $out[] = $l;
            }
        }
        return $out !== [] ? array_values(array_unique($out)) : self::LEVELS;
    }

    /**
     * @param list<array<string,mixed>> $hits
     * @param list<string> $levels
     * @return list<array<string,mixed>>
     */
    /**
     * @param list<array<string,mixed>> $hits
     * @param list<string> $levels
     * @param list<string> $tokens
     * @return list<array<string,mixed>>
     */
    private static function normalizeAndDedupe(array $hits, array $levels, int $limit, array $tokens = []): array
    {
        $seen = [];
        $ranked = [];
        foreach ($hits as $h) {
            if (!is_array($h)) {
                continue;
            }
            $level = strtolower(trim((string)($h['level'] ?? '')));
            if (!in_array($level, $levels, true)) {
                continue;
            }
            $title = AiEmpSupport::str($h['title'] ?? '', 255);
            $rawText = (string)($h['text'] ?? '');
            $text = $tokens !== []
                ? AiEmpKnowledgeQuery::snippet($rawText, $tokens, self::TEXT_MAX)
                : AiEmpKnowledgeQuery::snippet($rawText, [], self::TEXT_MAX);
            if ($title === '' && $text === '') {
                continue;
            }
            $url = trim((string)($h['source_url'] ?? ''));
            if ($url !== '' && !preg_match('{^(https?://|/|#)}i', $url)) {
                $url = '';
            }
            $module = AiEmpSupport::str($h['module'] ?? '', 64);
            $ref = is_array($h['ref'] ?? null) ? $h['ref'] : [];
            $refTable = (string)($ref['table'] ?? '');
            $refId = (string)($ref['id'] ?? '');
            $key = $url !== '' ? 'u:' . $url : ('r:' . $module . ':' . $refTable . ':' . $refId . ':' . mb_strtolower($title, 'UTF-8'));
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $score = isset($h['_score']) ? (float)$h['_score'] : AiEmpKnowledgeQuery::score($title, $rawText, $tokens);
            $ranked[] = [
                'level' => $level,
                'fact_marking' => AiEmpSupport::str($h['fact_marking'] ?? $level, 64),
                'title' => $title,
                'text' => $text,
                'source_url' => $url,
                'module' => $module !== '' ? $module : 'unknown',
                'score' => round($score, 3),
                'ref' => [
                    'table' => $refTable,
                    'id' => is_int($ref['id'] ?? null) || ctype_digit($refId) ? (int)$refId : $refId,
                ],
                '_score' => $score,
            ];
        }
        usort($ranked, static fn (array $a, array $b): int => ($b['_score'] <=> $a['_score']));
        $out = [];
        foreach ($ranked as $row) {
            unset($row['_score']);
            $out[] = $row;
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
    }

    /** @param mixed $field */
    private static function catalogLocaleText($field, string $locale, string $fallback): string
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
