<?php
declare(strict_types=1);

/** Assemble the /planner payload: baseline snapshot, three scenarios, evaluated numbers. */
final class PlannerScreen
{
    /**
     * @param array<string,float> $manual
     * @return array<string,mixed>
     */
    public static function load(string $ym, int $branchId, string $kind, string $profile, array $manual, bool $rebuild): array
    {
        if (!preg_match('/^\d{4}-\d{2}$/', $ym)) {
            $ym = BudgetPlan::nextMonth();
        }
        if ($branchId < 0) {
            $branchId = 0;
        }
        $saved = (!$rebuild && $manual === []) ? PlannerStore::find($ym, $branchId) : null;
        if ($saved !== null && (int)($saved['base']['v'] ?? 0) === PlannerFormulas::VERSION && $saved['base_kind'] === $kind && ($profile === '' || $saved['profile'] === $profile)) {
            $base = $saved['base'];
            $state = self::normalizeState($base, $saved['state']);
            $fromSave = true;
        } else {
            $cfg = PlannerConfig::values();
            if ($profile === '') {
                $profile = $cfg['profile'];
            }
            $base = PlannerBaseline::build($ym, $branchId, $kind, $profile, $manual);
            $state = self::fresh($base);
            $fromSave = false;
        }
        $results = [];
        foreach (['pess', 'base', 'opt'] as $name) {
            $results[$name] = PlannerModel::evaluate($base, $state['scenarios'][$name]);
        }
        return [
            'base' => $base,
            'state' => $state,
            'results' => $results,
            'saved' => $fromSave,
            'presets' => PlannerModel::presets(),
        ];
    }

    /**
     * @param array<string,mixed> $base
     * @return array<string,mixed>
     */
    public static function fresh(array $base): array
    {
        $state = PlannerBaseline::freshState($base);
        $shift = ((float)($base['shift_pct'] ?? 15)) / 100.0;
        foreach (['pess' => 1.0 - $shift, 'opt' => 1.0 + $shift] as $name => $factor) {
            $fit = PlannerModel::fitCash($base, $state['scenarios'][$name], $factor);
            $state['scenarios'][$name] = $fit['scenario'];
            $state['notes'][$name] = $fit['note'];
        }
        $state['notes']['base'] = '';
        return $state;
    }

    /**
     * @param array<string,mixed> $base
     * @param array<string,mixed> $state
     * @return array<string,mixed>
     */
    public static function normalizeState(array $base, array $state): array
    {
        $fresh = self::fresh($base);
        $active = (string)($state['active'] ?? 'base');
        if (!in_array($active, ['pess', 'base', 'opt'], true)) {
            $active = 'base';
        }
        $out = ['active' => $active, 'scenarios' => [], 'notes' => ['pess' => '', 'base' => '', 'opt' => '']];
        foreach (['pess', 'base', 'opt'] as $name) {
            $src = is_array($state['scenarios'][$name] ?? null) ? $state['scenarios'][$name] : $fresh['scenarios'][$name];
            $out['scenarios'][$name] = PlannerModel::normalize($base, $src);
        }
        return $out;
    }

    /** @return list<string> */
    public static function monthsFromRequest(array $in, string $fallback): array
    {
        $raw = $in['months'] ?? [$fallback];
        if (is_string($raw)) {
            $raw = preg_split('/\s*,\s*/', $raw) ?: [];
        }
        $out = [];
        foreach ((array)$raw as $ym) {
            $ym = trim((string)$ym);
            if (preg_match('/^\d{4}-\d{2}$/', $ym) && !in_array($ym, $out, true)) {
                $out[] = $ym;
            }
        }
        return $out === [] ? [$fallback] : $out;
    }
}
