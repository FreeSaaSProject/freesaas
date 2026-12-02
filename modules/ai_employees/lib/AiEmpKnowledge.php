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

        $payload = EventBus::emit('ai_employees.knowledge.collect', [
            'q' => $q,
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

        self::appendLocal($hits, $sources, $employeeId, $q, $levels, $limit);

        $hits = self::normalizeAndDedupe($hits, $levels, $limit);

        return [
            'ok' => true,
            'q' => $q,
            'hits' => $hits,
            'sources' => array_values(array_unique(array_map('strval', $sources))),
            'hint' => 'Cite level=public source_url to clients. Do not send corporate/personal/job text or URLs outside the company.',
        ];
    }

    /**
     * @param list<array<string,mixed>> $hits
     * @param list<string> $sources
     * @param list<string> $levels
     */
    private static function appendLocal(
        array &$hits,
        array &$sources,
        int $employeeId,
        string $q,
        array $levels,
        int $limit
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
                $hits[] = [
                    'level' => $isCorp ? 'corporate' : 'personal',
                    'fact_marking' => (string)($row['fact_marking'] ?? ($isCorp ? 'corporate_curated' : 'personal_note')),
                    'title' => (string)($row['TITLE'] ?? ''),
                    'text' => (string)($row['CONTENT_MD'] ?? ''),
                    'source_url' => (string)($row['EXTERNAL_URL'] ?? ''),
                    'module' => 'ai_employees',
                    'ref' => ['table' => 'base_ai_emp_kb_items', 'id' => (int)($row['ID'] ?? 0)],
                ];
            }
            $sources[] = 'ai_employees.kb';
        }

        if ($wantPersonal) {
            foreach (AiEmpMemory::search($employeeId, ['q' => $q, 'limit' => $per]) as $row) {
                $hits[] = [
                    'level' => 'personal',
                    'fact_marking' => 'personal_note',
                    'title' => (string)($row['TITLE'] ?? ''),
                    'text' => (string)($row['BODY_MD'] ?? ''),
                    'source_url' => '',
                    'module' => 'ai_employees',
                    'ref' => ['table' => 'base_ai_emp_memories', 'id' => (int)($row['ID'] ?? 0)],
                ];
            }
            $sources[] = 'ai_employees.memory';
        }

        if ($wantJob) {
            foreach (AiEmpSkills::search($employeeId, $q, $per) as $row) {
                $hits[] = [
                    'level' => 'job',
                    'fact_marking' => 'skill',
                    'title' => (string)($row['TITLE'] ?? ''),
                    'text' => trim((string)($row['DESCRIPTION'] ?? '')),
                    'source_url' => '',
                    'module' => 'ai_employees',
                    'ref' => ['table' => 'base_ai_emp_skills', 'id' => (int)($row['ID'] ?? 0)],
                ];
            }
            $sources[] = 'ai_employees.skills';
        }

        if ($wantPublic) {
            self::appendModuleCatalog($hits, $sources, $q, $per);
        }
    }

    /**
     * Lightweight public layer: enabled product modules from modules-catalog.json (no invented URLs).
     *
     * @param list<array<string,mixed>> $hits
     * @param list<string> $sources
     */
    private static function appendModuleCatalog(array &$hits, array &$sources, string $q, int $limit): void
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
        $needle = mb_strtolower($q, 'UTF-8');
        $n = 0;
        foreach ($mods as $m) {
            if ($n >= $limit) {
                break;
            }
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
            $blob = mb_strtolower($mid . ' ' . $title . ' ' . $desc . ' ' . $sum, 'UTF-8');
            if (mb_strpos($blob, $needle, 0, 'UTF-8') === false) {
                continue;
            }
            $text = trim($desc !== '' ? $desc : $sum);
            if ($text === '') {
                continue;
            }
            $hits[] = [
                'level' => 'public',
                'fact_marking' => 'module_catalog',
                'title' => $title,
                'text' => $text,
                'source_url' => '',
                'module' => 'ai_employees',
                'ref' => ['table' => 'module', 'id' => $mid],
            ];
            $n++;
        }
        if ($n > 0) {
            $sources[] = 'modules-catalog';
        }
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
    private static function normalizeAndDedupe(array $hits, array $levels, int $limit): array
    {
        $seen = [];
        $out = [];
        foreach ($hits as $h) {
            if (!is_array($h)) {
                continue;
            }
            $level = strtolower(trim((string)($h['level'] ?? '')));
            if (!in_array($level, $levels, true)) {
                continue;
            }
            $title = AiEmpSupport::str($h['title'] ?? '', 255);
            $text = self::excerpt((string)($h['text'] ?? ''), self::TEXT_MAX);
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
            $out[] = [
                'level' => $level,
                'fact_marking' => AiEmpSupport::str($h['fact_marking'] ?? $level, 64),
                'title' => $title,
                'text' => $text,
                'source_url' => $url,
                'module' => $module !== '' ? $module : 'unknown',
                'ref' => [
                    'table' => $refTable,
                    'id' => is_int($ref['id'] ?? null) || ctype_digit($refId) ? (int)$refId : $refId,
                ],
            ];
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
    }

    private static function excerpt(string $text, int $max): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?: '');
        if ($text === '' || mb_strlen($text, 'UTF-8') <= $max) {
            return $text;
        }
        return rtrim(mb_substr($text, 0, $max, 'UTF-8'), " \t.,;:") . '…';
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
