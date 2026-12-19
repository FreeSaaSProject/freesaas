<?php
declare(strict_types=1);

/**
 * Recipe-driven run controls (period / selects). Legacy default when controls[] absent.
 */
final class BiControls
{
    public const LEGACY_SELECTS = [
        [
            'type' => 'select',
            'param' => 'id_operator',
            'label' => 'bi.run.operator',
            'options' => 'staff',
            'filter' => 'operator',
            'empty' => 'all',
        ],
        [
            'type' => 'select',
            'param' => 'id_admin',
            'label' => 'bi.run.admin',
            'options' => 'admins',
            'filter' => 'admin',
            'empty' => 'all',
        ],
        [
            'type' => 'select',
            'param' => 'id_good',
            'label' => 'bi.run.product',
            'options' => 'products',
            'filter' => 'good',
            'empty' => 'all',
        ],
    ];

    /**
     * @return list<array<string,mixed>>
     */
    public static function forFamily(string $familyId): array
    {
        $recipe = self::recipeFor($familyId);
        return self::fromRecipe($recipe);
    }

    /**
     * @param array<string,mixed> $recipe
     * @return list<array<string,mixed>>
     */
    public static function fromRecipe(array $recipe): array
    {
        $raw = $recipe['controls'] ?? null;
        if (!is_array($raw) || $raw === []) {
            return self::legacyControls();
        }
        $out = [];
        foreach ($raw as $c) {
            if (!is_array($c)) {
                continue;
            }
            $norm = self::normalizeControl($c);
            if ($norm !== null) {
                $out[] = $norm;
            }
        }
        return $out !== [] ? $out : self::legacyControls();
    }

    /**
     * @return list<array<string,mixed>>
     */
    public static function legacyControls(): array
    {
        $list = [
            ['type' => 'period', 'grain' => true],
            ['type' => 'checkbox', 'param' => 'dayshow', 'label' => 'bi.run.dayshow'],
        ];
        foreach (self::LEGACY_SELECTS as $s) {
            $list[] = $s;
        }
        return $list;
    }

    /**
     * filter short-key → request param name (for BiQueryBuilder).
     *
     * @param array<string,mixed> $recipe
     * @return array<string,string>
     */
    public static function filterParamMap(array $recipe): array
    {
        $map = [];
        foreach (self::fromRecipe($recipe) as $c) {
            $filter = trim((string)($c['filter'] ?? ''));
            $param = trim((string)($c['param'] ?? ''));
            if ($filter !== '' && $param !== '') {
                $map[$filter] = $param;
            }
        }
        // Convention fallbacks for datasets that declare filters without matching controls.
        foreach (['operator', 'admin', 'good', 'branch', 'account', 'source', 'result', 'poll'] as $fk) {
            if (!isset($map[$fk])) {
                $map[$fk] = 'id_' . $fk;
            }
        }
        return $map;
    }

    /**
     * Int-lockable share params for this family.
     *
     * @return list<string>
     */
    public static function lockableParams(string $familyId): array
    {
        $out = [];
        foreach (self::forFamily($familyId) as $c) {
            if (($c['type'] ?? '') !== 'select') {
                continue;
            }
            $param = (string)($c['param'] ?? '');
            if ($param !== '' && preg_match('/^id_[a-z][a-z0-9_]*$/', $param)) {
                $out[] = $param;
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * Resolve select options for a control (EventBus bi.filter_options).
     *
     * @param array<string,mixed> $control
     * @return list<array{id:int|string,label:string}>
     */
    public static function optionsFor(array $control): array
    {
        $source = trim((string)($control['options'] ?? ''));
        if ($source === '') {
            return [];
        }
        return BiFilterOptions::resolve($source);
    }

    /**
     * Human label for a control (i18n key or plain).
     */
    public static function label(array $control): string
    {
        $raw = trim((string)($control['label'] ?? $control['param'] ?? ''));
        if ($raw === '') {
            return '';
        }
        if (strpos($raw, '.') !== false && strpos($raw, ' ') === false) {
            $t = t($raw);
            if ($t !== $raw) {
                return $t;
            }
        }
        return $raw;
    }

    /**
     * @param array<string,mixed> $c
     * @return array<string,mixed>|null
     */
    private static function normalizeControl(array $c): ?array
    {
        $type = strtolower(trim((string)($c['type'] ?? '')));
        if ($type === 'period') {
            return [
                'type' => 'period',
                'grain' => !isset($c['grain']) || !empty($c['grain']),
            ];
        }
        if ($type === 'checkbox') {
            $param = self::safeParam((string)($c['param'] ?? ''));
            if ($param === '') {
                return null;
            }
            return [
                'type' => 'checkbox',
                'param' => $param,
                'label' => (string)($c['label'] ?? $param),
            ];
        }
        if ($type === 'select') {
            $param = self::safeParam((string)($c['param'] ?? ''));
            if ($param === '') {
                return null;
            }
            $filter = trim((string)($c['filter'] ?? ''));
            if ($filter !== '' && !preg_match('/^[a-z][a-z0-9_]*$/', $filter)) {
                $filter = '';
            }
            $options = trim((string)($c['options'] ?? ''));
            if ($options !== '' && !preg_match('/^[a-z][a-z0-9_.]*$/', $options)) {
                $options = '';
            }
            return [
                'type' => 'select',
                'param' => $param,
                'label' => (string)($c['label'] ?? $param),
                'options' => $options,
                'filter' => $filter,
                'empty' => strtolower(trim((string)($c['empty'] ?? 'all'))) === 'none' ? 'none' : 'all',
            ];
        }
        return null;
    }

    private static function safeParam(string $param): string
    {
        $param = strtolower(trim($param));
        if ($param === '' || !preg_match('/^[a-z][a-z0-9_]*$/', $param)) {
            return '';
        }
        return $param;
    }

    /**
     * @return array<string,mixed>
     */
    private static function recipeFor(string $familyId): array
    {
        $family = ReportRegistry::get($familyId);
        if ($family instanceof RecipeFamily) {
            return $family->recipe();
        }
        if (class_exists('BiShippedRecipes', false)) {
            $r = BiShippedRecipes::get($familyId);
            if (is_array($r)) {
                return $r;
            }
        }
        return [];
    }
}
