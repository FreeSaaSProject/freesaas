<?php
declare(strict_types=1);

/** Rules, recipients and delivery results in plain words. */
final class NotifyText
{
    public static function channel(string $ch): string
    {
        $key = 'notify.channel.' . $ch;
        $label = t($key);
        return $label !== $key ? $label : $ch;
    }

    public static function subject(string $name): string
    {
        $key = 'notify.subject.' . $name;
        $label = t($key);
        return $label !== $key ? $label : ucfirst(str_replace('_', ' ', $name));
    }

    public static function variable(string $name): string
    {
        $key = 'notify.var.' . $name;
        $label = t($key);
        return $label !== $key ? $label : str_replace('_', ' ', $name);
    }

    public static function status(string $status): string
    {
        $key = 'notify.status.' . $status;
        $label = t($key);
        return $label !== $key ? $label : $status;
    }

    /** Why a channel cannot be used (reasons come from NotifyChannels in English for the journal). */
    public static function reason(string $why): string
    {
        $map = [
            'bots disabled' => 'off',
            'sms disabled' => 'off',
            'mail disabled' => 'off',
            'no phone' => 'no_phone',
            'no email address' => 'no_email',
            'client unsubscribed' => 'unsubscribed',
            'in-app is staff only' => 'staff_only',
        ];
        if (isset($map[$why])) {
            return t('notify.reason.' . $map[$why]);
        }
        return strpos($why, 'not linked to') !== false ? t('notify.reason.not_linked') : $why;
    }

    /** @return array{0:int,1:string} number and unit (min|hour|day), the largest unit without a remainder */
    public static function split(int $sec): array
    {
        $sec = abs($sec);
        if ($sec > 0 && $sec % 86400 === 0) {
            return [intdiv($sec, 86400), 'day'];
        }
        if ($sec > 0 && $sec % 3600 === 0) {
            return [intdiv($sec, 3600), 'hour'];
        }
        return [(int)round($sec / 60), 'min'];
    }

    public static function duration(int $sec): string
    {
        [$n, $unit] = self::split($sec);
        return t('notify.unit.' . 'n_' . $unit, ['n' => (string)$n]);
    }

    public static function event(string $id): string
    {
        $def = NotifyCatalog::get($id);
        return $def !== null ? t($def['label']) : $id;
    }

    /** Rule name for people: technical names of older and shipped rules are replaced with readable ones. */
    public static function ruleName(array $rule): string
    {
        $name = trim((string)($rule['name'] ?? ''));
        if ($name !== '' && preg_match('/^(legacy |preset |[a-z_]+ recipe: )/', $name) !== 1) {
            return $name;
        }
        $recipe = NotifyRecipes::shippedById((string)($rule['recipe_id'] ?? ''));
        if ($recipe !== null) {
            return t((string)$recipe['name']);
        }
        return self::autoName($rule);
    }

    /** @param array<string,mixed> $rule */
    public static function autoName(array $rule): string
    {
        $who = [];
        foreach ((array)($rule['targets'] ?? []) as $t) {
            $label = is_array($t) ? self::who($t) : '';
            if ($label !== '') {
                $who[] = $label;
            }
        }
        $event = self::event((string)($rule['event'] ?? ''));
        return mb_substr($who !== [] ? $event . ' → ' . implode(', ', array_slice($who, 0, 2)) : $event, 0, 255);
    }

    /** @param array<string,mixed> $t */
    public static function who(array $t): string
    {
        switch ((string)($t['kind'] ?? '')) {
            case 'subject':
                return self::subject((string)($t['subject'] ?? ''));
            case 'chat':
                $name = NotifyPick::chatName($t);
                return $name !== '' ? t('notify.who.chat_named', ['name' => $name]) : '';
            case 'staff':
                $ids = array_map('strval', (array)($t['user_ids'] ?? []));
                return implode(', ', array_intersect_key(NotifyPick::staff($ids), array_flip($ids)));
            case 'role':
                $id = (int)($t['status_id'] ?? 0);
                return $id > 0 ? t('notify.who.role_named', ['name' => NotifyPick::roles($id)[(string)$id] ?? '#' . $id]) : '';
            case 'flag':
                $flag = (string)($t['flag'] ?? '');
                return $flag !== '' ? t('notify.who.flag_named', ['name' => NotifyPick::flags($flag)[$flag] ?? $flag]) : '';
            case 'on_shift':
                $id = (int)($t['status_id'] ?? 0);
                return $id > 0
                    ? t('notify.who.on_shift_named', ['name' => NotifyPick::roles($id)[(string)$id] ?? '#' . $id])
                    : t('notify.who.on_shift');
        }
        return '';
    }

    /** @param array<string,mixed> $t */
    public static function delivery(array $t, bool $question = false): string
    {
        if ((string)($t['kind'] ?? '') === 'chat') {
            return '';
        }
        $channels = array_values((array)($t['channels'] ?? ['bot']));
        $strategy = (string)($t['strategy'] ?? 'all');
        if ($strategy === 'cascade') {
            $order = implode(' → ', array_map([self::class, 'channel'], $channels));
            if (count($channels) < 2) {
                return $order;
            }
            return t($question ? 'notify.say.turn_question' : 'notify.say.turn', [
                'order' => $order,
                'wait' => self::duration(NotifyConfig::cascadeWaitSec()),
                'answer' => self::duration(NotifyConfig::answerWaitSec()),
            ]);
        }
        if ($channels === ['inapp']) {
            return t('notify.delivery.journal');
        }
        $channels = array_values(array_diff($channels, ['inapp']));
        $names = array_map([self::class, 'channel'], $channels);
        return $strategy === 'first_available'
            ? t('notify.say.first', ['list' => implode(', ', $names)])
            : implode(' + ', $names);
    }

    /**
     * What the rule does, as "label: text" lines.
     *
     * @param array<string,mixed> $rule hydrated rule, repository input or an unfinished form
     * @return array<string,string> when, who, only, what, silence, quiet
     */
    public static function describe(array $rule): array
    {
        $def = NotifyCatalog::get((string)($rule['event'] ?? ''));
        if ($def === null) {
            return [];
        }
        $question = (string)($rule['kind'] ?? 'notify') === 'confirm';
        $stages = array_values(array_filter((array)($rule['stages'] ?? []), 'is_array'));
        $out = ['when' => t($def['label']) . ' — ' . self::times($stages)];

        $who = [];
        foreach ((array)($rule['targets'] ?? []) as $t) {
            $label = is_array($t) ? self::who($t) : '';
            if ($label !== '') {
                $how = self::delivery($t, $question);
                $who[] = $label . ($how !== '' ? ' — ' . $how : '');
            }
        }
        $out['who'] = $who !== [] ? implode("\n", $who) : t('notify.say.nobody');

        $only = self::limits($rule, $def);
        if ($only !== []) {
            $out['only'] = implode("\n", $only);
        }
        if ($question) {
            $stage = $stages[0] ?? [];
            $answers = [];
            $client = in_array('client', array_column((array)($rule['targets'] ?? []), 'subject'), true);
            foreach (($stage['outcomes'] ?? []) !== [] ? (array)$stage['outcomes'] : $def['outcomes'] as $o) {
                if ($o !== 'no_answer') {
                    $answers[] = '«' . NotifyEngine::outcomeLabel((string)$o, $client) . '»';
                }
            }
            $out['what'] = t('notify.say.question', ['answers' => implode(', ', $answers)]);
            $out['silence'] = self::silence($stage);
        }
        $from = (string)($rule['quiet_from'] ?? '');
        $to = (string)($rule['quiet_to'] ?? '');
        if ($from !== '' && $to !== '') {
            $out['quiet'] = t('notify.say.quiet', ['from' => $from, 'to' => $to]);
        }
        return $out;
    }

    /** @param list<array<string,mixed>> $stages */
    public static function times(array $stages): string
    {
        $out = [];
        foreach ($stages as $s) {
            $sec = (int)($s['offset_sec'] ?? 0);
            if ($sec === 0) {
                $out[] = t((string)($s['anchor'] ?? '') === 'now' ? 'notify.say.now' : 'notify.say.at_time');
            } else {
                $out[] = t($sec < 0 ? 'notify.say.before' : 'notify.say.after', ['time' => self::duration($sec)]);
            }
        }
        return $out !== [] ? implode(', ', array_unique($out)) : t('notify.say.now');
    }

    /** @param array<string,mixed> $stage */
    private static function silence(array $stage): string
    {
        $parts = [];
        $times = (int)($stage['max_attempts'] ?? 1) - 1;
        if ($times > 0 && (int)($stage['retry_sec'] ?? 0) > 0) {
            $parts[] = t('notify.say.repeat', ['n' => (string)$times, 'time' => self::duration((int)$stage['retry_sec'])]);
        }
        $wait = self::duration((int)($stage['expire_sec'] ?? 7200));
        $tell = [];
        foreach ((array)($stage['escalate'] ?? []) as $t) {
            $label = is_array($t) ? self::who($t) : '';
            if ($label !== '') {
                $how = self::delivery($t);
                $tell[] = $label . ($how !== '' ? ' — ' . $how : '');
            }
        }
        $parts[] = $tell !== []
            ? t('notify.say.escalate', ['time' => $wait, 'who' => implode('; ', $tell)])
            : t('notify.say.expire', ['time' => $wait]);
        return implode('; ', $parts);
    }

    /**
     * @param array<string,mixed> $rule
     * @param array<string,mixed> $def
     * @return list<string>
     */
    private static function limits(array $rule, array $def): array
    {
        $fields = [];
        foreach ($def['fields'] as $f) {
            $fields[(string)$f['id']] = $f;
        }
        $names = static function (array $field, array $values): string {
            $opts = NotifyCatalog::fieldOptions($field);
            $out = array_map(static fn ($v) => $opts[(string)$v] ?? (string)$v, array_slice($values, 0, 5));
            return implode(', ', $out) . (count($values) > 5 ? ' ' . t('notify.say.more', ['n' => (string)(count($values) - 5)]) : '');
        };
        $out = [];
        foreach (['goods' => 'goods', 'types' => 'procedure_type'] as $k => $fid) {
            $ids = array_values(array_filter(array_map('intval', (array)($rule['match'][$k] ?? []))));
            if ($ids !== []) {
                $f = $fields[$fid] ?? ['id' => $fid];
                $out[] = self::field($f) . ': ' . $names($f, $ids);
            }
        }
        foreach ((array)($rule['conditions'] ?? []) as $c) {
            $f = is_array($c) ? ($fields[(string)($c['field'] ?? '')] ?? null) : null;
            $values = array_values(array_filter(array_map('strval', (array)($c['value'] ?? [])), static fn ($v) => $v !== ''));
            if ($f !== null && $values !== []) {
                $op = ['in' => 'eq', 'nin' => 'neq'][(string)$c['op']] ?? (string)$c['op'];
                $out[] = self::field($f) . ' ' . t('notify.op.' . $op) . ' ' . $names($f, $values);
            }
        }
        return $out;
    }

    /** @param array<string,mixed> $f */
    public static function field(array $f): string
    {
        $label = (string)($f['label'] ?? '');
        return $label !== '' ? t($label) : (string)($f['id'] ?? '');
    }

    /**
     * The message with variable names in place of values.
     *
     * @param array<string,mixed> $rule
     */
    public static function sample(array $rule): string
    {
        $def = NotifyCatalog::get((string)($rule['event'] ?? ''));
        if ($def === null) {
            return '';
        }
        $vars = [];
        foreach ($def['vars'] as $v) {
            $vars[$v] = '‹' . self::variable($v) . '›';
        }
        return NotifyTemplate::toPlain(NotifyTemplate::forRule($rule, $vars, 'bot', (string)$def['default_template']));
    }
}
