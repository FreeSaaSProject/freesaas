<?php
declare(strict_types=1);

/**
 * What the assistant says after the user confirmed food records (`assistant.confirm.report`): each
 * record with its calories and the total of the day against the target. Read from the diary.
 */
final class WellnessConfirmReport
{
    private const CELLS = 10;

    public static function onReport($payload)
    {
        if (!is_array($payload) || !is_array($payload['items'] ?? null)) {
            return $payload;
        }
        $days = [];
        foreach ($payload['items'] as $i => $it) {
            $op = (string)($it['op_id'] ?? '');
            if (!in_array($op, ['wellness.food_diary.create', 'wellness.food_diary.update', 'wellness.foods.create'], true)) {
                continue;
            }
            $id = (int)($it['result']['id'] ?? $it['args']['id'] ?? 0);
            if ($op === 'wellness.foods.create') {
                $payload['items'][$i]['text'] = self::food(!empty($it['ok']) ? FitFoodsRepository::findOwned($id) : null, (array)$it['args']);
                continue;
            }
            $row = !empty($it['ok']) ? FitFoodlogsRepository::findOwned($id) : null;
            if ($row === null) {
                $food = FitFoodsRepository::findOwned((int)($it['args']['food_id'] ?? 0));
                $payload['items'][$i]['text'] = $food === null ? '' : t('wellness.report.item', ['name' => $food['name'], 'g' => self::num((float)($it['args']['weight'] ?? 0))]);
                continue;
            }
            $payload['items'][$i]['text'] = t($op === 'wellness.food_diary.create' ? 'wellness.report.added' : 'wellness.report.changed', [
                'name' => (string)$row['food_name'],
                'g' => self::num((float)$row['weight']),
                'kcal' => (string)(int)$row['ccals'],
            ]);
            $days[date('Y-m-d', (int)$row['dt'])] = true;
        }
        ksort($days);
        foreach (array_keys($days) as $day) {
            $payload['footer'][] = self::day((string)$day);
        }

        return $payload;
    }

    /** @param array<string,mixed>|null $food @param array<string,mixed> $args */
    private static function food(?array $food, array $args): string
    {
        return $food === null
            ? trim((string)($args['name'] ?? ''))
            : t('wellness.report.food', ['name' => (string)$food['name'], 'kcal' => (string)(int)$food['ccals']]);
    }

    /** Eaten and left on this day, Markdown. */
    public static function day(string $date): string
    {
        $eaten = FitFoodlogsRepository::list(['date' => $date, 'limit' => 1])['totals'];
        $burned = (int)array_sum(array_column(FitWorkoutsRepository::list(['date' => $date, 'limit' => 50, 'offset' => 0])['items'], 'ccals'));
        $balance = FitDayBalance::compute(FitTargetsRepository::activeAt(WellnessOwner::dayRange($date)[1]), $eaten, $burned);
        $label = $date === date('Y-m-d') ? t('wellness.report.today') : t('wellness.report.on_day', ['date' => I18n::formatDate((int)strtotime($date))]);
        $macros = ['proteins', 'fats', 'carbs'];
        if ($balance === null) {
            $out = [t('wellness.report.total_only', ['label' => $label, 'kcal' => (string)$eaten['ccals']])];
            foreach ($macros as $k) {
                $out[] = t('wellness.report.' . $k, ['n' => self::num((float)$eaten[$k])]);
            }

            return implode("\n", $out);
        }
        // Calories burned in workouts widen the budget, the same way as on the diary page.
        $budget = $balance['target']['ccals'] + $balance['burned'];
        $share = $budget > 0 ? $eaten['ccals'] / $budget : 0.0;
        $out = [
            t('wellness.report.total', ['label' => $label, 'kcal' => (string)$eaten['ccals'], 'target' => (string)$budget, 'pct' => self::num($share * 100)]),
            '',
            self::bar($share),
            '',
        ];
        foreach ($macros as $k) {
            $out[] = t('wellness.report.' . $k, ['n' => t('wellness.report.of', ['n' => self::num((float)$eaten[$k]), 'target' => self::num((float)$balance['target'][$k])])]);
        }
        $out[] = '';
        $left = $balance['left']['ccals'];
        $out[] = t($left >= 0 ? 'wellness.report.left' : 'wellness.report.over', ['kcal' => (string)abs($left)])
            . ($balance['burned'] > 0 ? ' ' . t('wellness.report.burned', ['kcal' => (string)$balance['burned']]) : '');

        return implode("\n", $out);
    }

    /** Ten cells: green = full tenths, yellow = the started one, red = every tenth above the target (three at most). */
    public static function bar(float $share): string
    {
        $tenths = max(0.0, round($share * self::CELLS, 2));
        if ($tenths > self::CELLS) {
            return str_repeat('🟩', self::CELLS) . str_repeat('🟥', min(3, (int)ceil($tenths - self::CELLS)));
        }
        $full = (int)floor($tenths);
        $part = $tenths > $full ? 1 : 0;

        return str_repeat('🟩', $full) . str_repeat('🟨', $part) . str_repeat('⬜', self::CELLS - $full - $part);
    }

    private static function num(float $n): string
    {
        $s = number_format($n, 1, t('wellness.report.decimal'), '');

        return (string)preg_replace('/\D0$/', '', $s);
    }
}
