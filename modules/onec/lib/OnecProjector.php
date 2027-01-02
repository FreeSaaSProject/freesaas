<?php
declare(strict_types=1);

/**
 * The field policy of the hub. Decides, from the plugin's field map and the instance data mode, WHICH source
 * fields are requested from 1C at all, and rebuilds every response record from that list only.
 *
 * - Fields the plugin does not list are never requested and never read (even if a careless server returns them).
 * - `default:false` fields are never requested.
 * - In the pseudonymized data mode, `pseudo:drop` fields are not requested either: names, addresses, diagnoses
 *   never leave 1C. `input` fields (phone, birth date) are requested only because the import hub has to tokenise
 *   or generalise them; they are not stored as they are (ImportMinimizer).
 * - `optin:keep_staff_names` fields are requested in that mode only when the director chose to keep doctor names.
 */
final class OnecProjector
{
    private const ZERO_GUID = '00000000-0000-0000-0000-000000000000';

    /**
     * @param array<string,mixed> $def entity definition (OnecConfigurations::entityDefs)
     * @return array{map:array<string,string>,select:list<string>}  map: canonical key => source field
     */
    public static function plan(array $def, bool $pseudonymized, bool $keepStaffNames = false): array
    {
        $map = [];
        foreach ((array)($def['fields'] ?? []) as $canonical => $f) {
            if (!is_array($f) || ($f['default'] ?? true) === false) {
                continue;
            }
            if ($pseudonymized) {
                $optin = (string)($f['optin'] ?? '');
                if ((string)($f['pseudo'] ?? 'drop') === 'drop' && !($optin === 'keep_staff_names' && $keepStaffNames)) {
                    continue;
                }
            }
            $map[(string)$canonical] = (string)$f['src'];
        }
        $select = array_values(array_unique(array_merge(
            [(string)$def['key']],
            ($def['cursor']['type'] ?? '') === 'datetime' ? [(string)$def['cursor']['field']] : [],
            array_values($map)
        )));

        return ['map' => $map, 'select' => $select];
    }

    /**
     * @param array{map:array<string,string>,select:list<string>} $plan
     * @param array<string,mixed> $record one record of the response
     * @param array<string,mixed> $def
     * @return array<string,mixed> `external_id` + planned canonical keys (scalars; a `Part/Field` source gives a
     *   list of scalars, one per line of that tabular section)
     */
    public static function project(array $plan, array $record, array $def): array
    {
        $out = ['external_id' => self::scalar($record[(string)$def['key']] ?? '')];
        foreach ($plan['map'] as $canonical => $src) {
            if (str_contains($src, '/')) {
                [$part, $field] = explode('/', $src, 2);
                if (is_array($record[$part] ?? null)) {
                    $out[$canonical] = array_map(
                        static fn ($line) => is_array($line) ? self::scalar($line[$field] ?? '') : '',
                        array_values($record[$part])
                    );
                }
                continue;
            }
            if (array_key_exists($src, $record)) {
                $out[$canonical] = self::scalar($record[$src]);
            }
        }

        return $out;
    }

    /** @param mixed $v */
    private static function scalar($v)
    {
        if (is_array($v) || is_object($v)) {
            return '';
        }
        if (is_string($v) && $v === self::ZERO_GUID) {
            return '';
        }

        return $v;
    }
}
