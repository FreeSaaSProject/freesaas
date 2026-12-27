<?php
declare(strict_types=1);

/**
 * What the assistant says after the user confirmed food records (`assistant.confirm.report`): each
 * record with its calories and the total of the day against the target. Read from the diary.
 * On a page the total is a card (block `wellness.day`), in a bot the same numbers are text.
 */
final class WellnessConfirmReport
{
    private const CELLS = 10;
    private const KIND = 'wellness.day';
    private const MACROS = ['proteins', 'fats', 'carbs'];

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
            $state = self::state((string)$day);
            $payload['footer'][] = ['text' => self::text($state), 'block' => ['kind' => self::KIND, 'data' => $state, 'args' => $state]];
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

    /** Eaten and allowed on this day. Calories burned in workouts widen the budget, the same way as on the diary page. @return array<string,mixed> target = null without a target */
    private static function state(string $date): array
    {
        $eaten = FitFoodlogsRepository::list(['date' => $date, 'limit' => 1])['totals'];
        $burned = (int)array_sum(array_column(FitWorkoutsRepository::list(['date' => $date, 'limit' => 50, 'offset' => 0])['items'], 'ccals'));
        $balance = FitDayBalance::compute(FitTargetsRepository::activeAt(WellnessOwner::dayRange($date)[1]), $eaten, $burned);
        $out = ['date' => $date, 'eaten' => ['ccals' => (int)$eaten['ccals']], 'target' => null, 'burned' => $burned];
        foreach (self::MACROS as $k) {
            $out['eaten'][$k] = round((float)$eaten[$k], 1);
        }
        if ($balance !== null) {
            $out['target'] = ['ccals' => $balance['target']['ccals'] + $balance['burned']] + $balance['target'];
        }

        return $out;
    }

    private static function label(string $date): string
    {
        return $date === date('Y-m-d') ? t('wellness.report.today') : t('wellness.report.on_day', ['date' => I18n::formatDate((int)strtotime($date))]);
    }

    /** Left or over, with the workouts in the budget. @param array<string,mixed> $s */
    private static function left(array $s): string
    {
        $left = (int)$s['target']['ccals'] - (int)$s['eaten']['ccals'];

        return t($left >= 0 ? 'wellness.report.left' : 'wellness.report.over', ['kcal' => (string)abs($left)])
            . ((int)$s['burned'] > 0 ? ' ' . t('wellness.report.burned', ['kcal' => (string)$s['burned']]) : '');
    }

    /** Eaten and left on this day, Markdown. @param array<string,mixed> $s */
    private static function text(array $s): string
    {
        $eaten = $s['eaten'];
        $target = $s['target'];
        if ($target === null) {
            $out = [t('wellness.report.total_only', ['label' => self::label($s['date']), 'kcal' => (string)$eaten['ccals']])];
            foreach (self::MACROS as $k) {
                $out[] = t('wellness.report.' . $k, ['n' => self::num((float)$eaten[$k])]);
            }

            return implode("\n", $out);
        }
        $share = $target['ccals'] > 0 ? $eaten['ccals'] / $target['ccals'] : 0.0;
        $out = [
            t('wellness.report.total', ['label' => self::label($s['date']), 'kcal' => (string)$eaten['ccals'], 'target' => (string)$target['ccals'], 'pct' => self::num($share * 100)]),
            '',
            self::bar($share),
            '',
        ];
        foreach (self::MACROS as $k) {
            $out[] = t('wellness.report.' . $k, ['n' => t('wellness.report.of', ['n' => self::num((float)$eaten[$k]), 'target' => self::num((float)$target[$k])])]);
        }
        $out[] = '';
        $out[] = self::left($s);

        return implode("\n", $out);
    }

    /** The same numbers as a card (`assistant.block.render`). The state is kept with the message, so an old card does not change. */
    public static function onBlock($payload)
    {
        $s = $payload['block']['data'] ?? null;
        if (!is_array($payload) || ($payload['block']['kind'] ?? '') !== self::KIND || !is_array($s) || !is_array($s['eaten'] ?? null)) {
            return $payload;
        }
        $rows = '';
        foreach (array_merge(['ccals'], self::MACROS) as $k) {
            $n = (float)($s['eaten'][$k] ?? 0); // more protein than planned is not a warning
            $target = (float)($s['target'][$k] ?? 0);
            $share = $target > 0 ? $n / $target : 0.0;
            $value = $target > 0 ? t('wellness.report.of', ['n' => self::num($n), 'target' => self::num($target)]) : self::num($n);
            $rows .= '<div class="wellness-day__row' . ($k === 'ccals' ? ' is-main' : '') . ($share > 1.0 && $k !== 'proteins' ? ' is-over' : '') . '"><span>' . te('wellness.report.card.' . $k) . '</span><b>' . e($value) . '</b>'
                . ($target > 0 ? '<i style="--w:' . min(100, (int)round($share * 100)) . '%"></i>' : '') . '</div>';
        }
        $payload['html'] = '<div class="wellness-day"><a href="/wellness/food-diary?date=' . e((string)$s['date']) . '">' . e(self::label((string)$s['date'])) . '</a>' . $rows
            . (is_array($s['target'] ?? null) ? '<p>' . str_replace(['**'], '', e(self::left($s))) . '</p>' : '') . '</div>';
        $payload['assets'] = 'wellness';

        return $payload;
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
