<?php
declare(strict_types=1);

/**
 * One visit, one remind/confirm. Prep and aftercare merge.
 */
final class NotifyVisitCompose
{
    public const ROLES = ['remind', 'confirm', 'prep', 'aftercare'];

    /**
     * @param list<array<string,mixed>> $matched hydrated rules that already matched conditions
     * @return list<array<string,mixed>> rules to execute, with optional merged_text
     */
    public static function select(array $matched): array
    {
        $legacy = [];
        $byRole = [];
        foreach ($matched as $rule) {
            $role = (string)($rule['role'] ?? '');
            if ($role === '' || !in_array($role, self::ROLES, true)) {
                $legacy[] = $rule;
                continue;
            }
            $byRole[$role][] = $rule;
        }
        $out = $legacy;
        foreach (['remind', 'confirm'] as $role) {
            if (!empty($byRole[$role])) {
                $out[] = self::winner($byRole[$role]);
            }
        }
        foreach (['prep', 'aftercare'] as $role) {
            if (empty($byRole[$role])) {
                continue;
            }
            $merged = self::mergePrep($byRole[$role]);
            if ($merged !== null) {
                $out[] = $merged;
            }
        }
        return $out;
    }

    /**
     * @param list<array<string,mixed>> $rules
     * @return array<string,mixed>
     */
    public static function winner(array $rules): array
    {
        usort($rules, static function (array $a, array $b): int {
            $sa = self::specificity($a);
            $sb = self::specificity($b);
            if ($sa !== $sb) {
                return $sb <=> $sa;
            }
            $pa = (int)($a['priority'] ?? 0);
            $pb = (int)($b['priority'] ?? 0);
            if ($pa !== $pb) {
                return $pb <=> $pa;
            }
            return ((int)($a['sort'] ?? 100)) <=> ((int)($b['sort'] ?? 100));
        });
        return $rules[0];
    }

    /** @param array<string,mixed> $rule */
    public static function specificity(array $rule): int
    {
        $match = is_array($rule['match'] ?? null) ? $rule['match'] : [];
        $goods = array_filter(array_map('intval', (array)($match['goods'] ?? [])));
        $types = array_filter(array_map('intval', (array)($match['types'] ?? [])));
        if ($goods !== []) {
            return 3;
        }
        if ($types !== []) {
            return 2;
        }
        foreach ((array)($rule['conditions'] ?? []) as $c) {
            $field = (string)($c['field'] ?? '');
            if (in_array($field, ['good_id', 'goods', 'procedure_type', 'type'], true)) {
                return $field === 'good_id' || $field === 'goods' ? 3 : 2;
            }
        }
        return 1;
    }

    /**
     * @param list<array<string,mixed>> $rules
     * @return array<string,mixed>|null
     */
    private static function mergePrep(array $rules): ?array
    {
        $base = self::winner($rules);
        $parts = [];
        foreach ($rules as $rule) {
            $text = trim((string)($rule['template'] ?? ''));
            if ($text !== '' && !in_array($text, $parts, true)) {
                $parts[] = $text;
            }
        }
        if ($parts === []) {
            return $base;
        }
        $base['template'] = implode("\n\n", $parts);
        $base['template_id'] = 0;
        $base['merged_ids'] = array_map(static fn ($r) => (int)$r['id'], $rules);
        return $base;
    }

    /**
     * Compact service list grouped by procedure type.
     *
     * @param list<array{name:string,type_name:string}> $lines
     */
    public static function formatServices(array $lines): string
    {
        $groups = [];
        foreach ($lines as $line) {
            $type = trim((string)($line['type_name'] ?? ''));
            $name = trim((string)($line['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $short = $name;
            if ($type !== '' && mb_stripos($name, $type) === 0) {
                $short = trim(mb_substr($name, mb_strlen($type)), " \t:-");
                if ($short === '') {
                    $short = $name;
                }
            }
            $key = $type !== '' ? $type : '';
            $groups[$key][] = $short;
        }
        $parts = [];
        foreach ($groups as $type => $names) {
            $names = array_values(array_unique($names));
            $parts[] = $type !== '' ? $type . ': ' . implode(', ', $names) : implode(', ', $names);
        }
        return $parts !== [] ? implode('; ', $parts) : '—';
    }
}
