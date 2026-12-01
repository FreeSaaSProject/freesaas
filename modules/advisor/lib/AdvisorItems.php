<?php
declare(strict_types=1);

/**
 * Item contract for EventBus `advisor.collect` / `advisor.deep_steps` providers.
 *
 * Provider payload: `['items' => list<array>]` — append arrays and `return $payload`.
 * Item keys: id, owner (module id), severity (danger|warn|info|ok), title, detail?, why, risk,
 * href?, action? {path, label, method=POST, fields{}, confirm?}, capability?, hideable?.
 * `why` and `risk` are mandatory for everything except severity=ok.
 */
final class AdvisorItems
{
    public const SEVERITIES = ['danger' => 0, 'warn' => 1, 'info' => 2, 'ok' => 3];

    /**
     * @param mixed $raw
     * @return array<string,mixed>|null null when the item is invalid (logged)
     */
    public static function normalize($raw, string $source = ''): ?array
    {
        if (!is_array($raw)) {
            return null;
        }
        $id = trim((string)($raw['id'] ?? ''));
        if ($id === '' || strlen($id) > 120 || !preg_match('/^[A-Za-z0-9_.:\-]+$/', $id)) {
            self::reject($source, 'bad id', $id);
            return null;
        }
        $sev = strtolower(trim((string)($raw['severity'] ?? 'info')));
        if (!isset(self::SEVERITIES[$sev])) {
            $sev = 'info';
        }
        $title = trim((string)($raw['title'] ?? ''));
        if ($title === '') {
            self::reject($source, 'empty title', $id);
            return null;
        }
        $why = trim((string)($raw['why'] ?? ''));
        $risk = trim((string)($raw['risk'] ?? ''));
        if ($sev !== 'ok' && ($why === '' || $risk === '')) {
            self::reject($source, 'why/risk required', $id);
            return null;
        }
        $owner = trim((string)($raw['owner'] ?? ''));
        if ($owner === '') {
            $owner = 'core';
        }
        $hideable = array_key_exists('hideable', $raw)
            ? !empty($raw['hideable'])
            : ($sev === 'info' || $sev === 'warn');
        if ($sev === 'danger' || $sev === 'ok') {
            $hideable = false;
        }
        return [
            'id' => $id,
            'owner' => $owner,
            'severity' => $sev,
            'title' => $title,
            'detail' => trim((string)($raw['detail'] ?? '')),
            'why' => $why,
            'risk' => $risk,
            'href' => self::safePath($raw['href'] ?? ''),
            'action' => self::normalizeAction($raw['action'] ?? null),
            'capability' => trim((string)($raw['capability'] ?? '')),
            'hideable' => $hideable,
        ];
    }

    /**
     * @param mixed $list
     * @return list<array<string,mixed>>
     */
    public static function normalizeList($list, string $source = ''): array
    {
        $out = [];
        foreach (is_array($list) ? $list : [] as $raw) {
            $item = self::normalize($raw, $source);
            if ($item !== null) {
                $out[$item['id']] = $item;
            }
        }
        return array_values($out);
    }

    /**
     * danger → warn → info → ok, then owner, then title.
     *
     * @param list<array<string,mixed>> $items
     * @return list<array<string,mixed>>
     */
    public static function sort(array $items): array
    {
        usort($items, static function (array $a, array $b): int {
            $d = self::SEVERITIES[$a['severity']] <=> self::SEVERITIES[$b['severity']];
            if ($d !== 0) {
                return $d;
            }
            $d = strcmp((string)$a['owner'], (string)$b['owner']);
            if ($d !== 0) {
                return $d;
            }
            return strcmp((string)$a['title'], (string)$b['title']);
        });
        return $items;
    }

    /** Human label for an owner module id. */
    public static function ownerLabel(string $moduleId): string
    {
        if ($moduleId === 'core') {
            return t('advisor.owner.core');
        }
        $meta = ModuleManager::get($moduleId);
        $key = is_array($meta) ? (string)($meta['name'] ?? '') : '';
        if ($key !== '') {
            $label = t($key);
            if ($label !== '' && $label !== $key) {
                return $label;
            }
        }
        return $moduleId;
    }

    /** Only same-site absolute paths; anything else is dropped. */
    public static function safePath($path): string
    {
        $p = trim((string)$path);
        if ($p === '' || $p[0] !== '/' || strpos($p, '//') === 0 || strpos($p, '\\') !== false
            || preg_match('/[\x00-\x1f]/', $p)) {
            return '';
        }
        return $p;
    }

    /**
     * @param mixed $raw
     * @return array{method:string,path:string,label:string,confirm:string,fields:array<string,string>}|null
     */
    private static function normalizeAction($raw): ?array
    {
        if (!is_array($raw)) {
            return null;
        }
        $path = self::safePath($raw['path'] ?? '');
        $label = trim((string)($raw['label'] ?? ''));
        if ($path === '' || $label === '') {
            return null;
        }
        $fields = [];
        foreach (is_array($raw['fields'] ?? null) ? $raw['fields'] : [] as $k => $v) {
            if (is_string($k) && $k !== '' && is_scalar($v)) {
                $fields[$k] = (string)$v;
            }
        }
        return [
            'method' => 'POST',
            'path' => $path,
            'label' => $label,
            'confirm' => is_string($raw['confirm'] ?? null) ? trim((string)$raw['confirm']) : '',
            'fields' => $fields,
        ];
    }

    private static function reject(string $source, string $why, string $id): void
    {
        error_log('[advisor] dropped item' . ($id !== '' ? ' ' . $id : '') . ($source !== '' ? ' from ' . $source : '') . ': ' . $why);
    }
}
