<?php
declare(strict_types=1);

/**
 * Rule form ⇄ repository input.
 *
 * The screen posts `form=1` with human fields (who, delivery, number + unit). Agents post any subset of rule
 * keys, conditions/targets/stages as rows or JSON strings: keys they leave out keep their stored values.
 * What the form does not show (recipe id, priority, own text and answers of a stage) is carried over.
 */
final class NotifyRuleForm
{
    public const UNITS = ['min' => 60, 'hour' => 3600, 'day' => 86400];
    public const DELIVERY = ['bot', 'turn', 'all'];

    /**
     * @param array<string,mixed> $post
     * @param array<string,mixed> $rule stored rule or blank()
     * @return array<string,mixed>
     */
    public static function fromPost(array $post, array $rule): array
    {
        $json = $post['recipe_json'] ?? '';
        if (is_string($json) && trim($json) !== '' && empty($post['form'])) {
            return self::fromJson($json, $rule);
        }
        return !empty($post['form']) ? self::fromScreen($post, $rule) : self::fromAgent($post, $rule);
    }

    /**
     * @param array<string,mixed> $rule
     * @return array<string,mixed>
     */
    private static function fromJson(string $json, array $rule): array
    {
        $recipe = json_decode($json, true);
        if (!is_array($recipe)) {
            throw new InvalidArgumentException(t('notify.err.json', ['error' => json_last_error_msg()]));
        }
        $v = NotifyRecipes::validate($recipe);
        if (empty($v['ok'])) {
            throw new InvalidArgumentException(implode('; ', $v['errors']));
        }
        $in = $v['rule'];
        if (preg_match('/^rule_\d+$/', (string)$in['recipe_id']) === 1) {
            $in['recipe_id'] = (string)($rule['recipe_id'] ?? '');
        }
        return $in;
    }

    /**
     * @param array<string,mixed> $post
     * @param array<string,mixed> $rule
     * @return array<string,mixed>
     */
    private static function fromAgent(array $post, array $rule): array
    {
        $in = $rule;
        foreach (['name', 'event', 'kind', 'sort', 'role', 'priority', 'template', 'template_id', 'quiet_from', 'quiet_to', 'recipe_id', 'stop_on_match', 'match', 'cascade'] as $k) {
            if (array_key_exists($k, $post)) {
                $in[$k] = $post[$k];
            }
        }
        $in['enabled'] = array_key_exists('enabled', $post)
            ? (!empty($post['enabled']) ? 1 : 0)
            : ((int)$rule['id'] > 0 ? (int)$rule['enabled'] : 0);
        if (is_string($in['cascade'] ?? null) && strpos((string)$in['cascade'], '[') !== 0) {
            $in['cascade'] = self::csv($in['cascade']);
        }
        // Every stored recipient already keeps its own order.
        if (!array_key_exists('cascade', $post)) {
            $in['cascade'] = [];
        }
        foreach (['goods', 'types'] as $k) {
            if (array_key_exists('match_' . $k, $post)) {
                $in['match'] = is_array($in['match'] ?? null) ? $in['match'] : [];
                $in['match'][$k] = array_map('intval', self::csv($post['match_' . $k]));
            }
        }
        foreach (['conditions', 'targets', 'stages'] as $k) {
            if (!array_key_exists($k, $post)) {
                continue;
            }
            if (is_string($post[$k])) {
                $in[$k] = $post[$k]; // JSON is validated by the repository
                continue;
            }
            $rows = array_values(array_filter((array)$post[$k], 'is_array'));
            if ($k === 'targets') {
                $rows = array_values(array_filter(array_map([self::class, 'targetFromRow'], $rows)));
            } elseif ($k === 'stages') {
                $rows = array_map([self::class, 'stageFromRow'], $rows);
            }
            $in[$k] = $rows;
        }
        return $in;
    }

    /**
     * @param array<string,mixed> $post
     * @param array<string,mixed> $rule
     * @return array<string,mixed>
     */
    private static function fromScreen(array $post, array $rule): array
    {
        $in = $rule;
        $in['name'] = trim((string)($post['name'] ?? ''));
        $in['event'] = trim((string)($post['event'] ?? ''));
        $in['enabled'] = !empty($post['enabled']) ? 1 : 0;
        $def = NotifyCatalog::get($in['event']);
        if ($def === null) {
            return $in;
        }
        if ((string)($post['event_was'] ?? '') !== $in['event']) {
            return self::forEvent($in, $def);
        }
        $question = $def['outcomes'] !== [] && (string)($post['kind'] ?? '') === 'confirm';
        $in['kind'] = $question ? 'confirm' : 'notify';
        $in['stop_on_match'] = !empty($post['stop_on_match']) ? 1 : 0;
        $in['sort'] = (int)($post['sort'] ?? $rule['sort']);
        if (!empty($post['one_per_visit'])) {
            $in['role'] = (string)$rule['role'] !== '' && (string)$rule['event'] === $in['event'] ? (string)$rule['role'] : (string)$def['role'];
        } else {
            $in['role'] = '';
        }

        $in['template'] = (string)($post['template'] ?? '');
        $in['template_id'] = (string)($post['text_source'] ?? '') === 'library' ? max(0, (int)($post['template_id'] ?? 0)) : 0;

        $in['match'] = [
            'goods' => array_map('intval', (array)($post['match_goods'] ?? [])),
            'types' => array_map('intval', (array)($post['match_types'] ?? [])),
        ];
        $in['conditions'] = self::conditionsFromScreen((array)($post['conditions'] ?? []), $def);

        $in['targets'] = [];
        foreach ((array)($post['targets'] ?? []) as $r) {
            $t = is_array($r) ? self::targetFromScreen($r) : null;
            if ($t !== null) {
                $in['targets'][] = $t;
            }
        }
        $in['cascade'] = []; // the order is kept by each recipient

        $stored = [];
        foreach ((array)($rule['stages'] ?? []) as $s) {
            $stored[(string)$s['key']] = $s;
        }
        if (isset($post['stages'])) {
            $in['stages'] = [];
            foreach (array_filter((array)$post['stages'], 'is_array') as $r) {
                $in['stages'][] = self::stageFromScreen($r, $stored[(string)($r['key'] ?? '')] ?? [], (string)$def['timing'], $question);
            }
        } elseif ($question && $in['stages'] === []) {
            $in['stages'] = [self::defaultStage($def)];
        }

        $quiet = !empty($post['quiet']);
        $in['quiet_from'] = $quiet ? trim((string)($post['quiet_from'] ?? '')) : '';
        $in['quiet_to'] = $quiet ? trim((string)($post['quiet_to'] ?? '')) : '';
        if ($quiet && $in['quiet_from'] === '' && $in['quiet_to'] === '') {
            $in['quiet_from'] = '21:00';
            $in['quiet_to'] = '09:00';
        }
        return $in;
    }

    /**
     * A different event: keep the recipients that still make sense, start the rest from its defaults.
     *
     * @param array<string,mixed> $in
     * @param array<string,mixed> $def
     * @return array<string,mixed>
     */
    public static function forEvent(array $in, array $def): array
    {
        $in['event'] = $def['id'];
        $in['kind'] = $def['role'] === 'confirm' ? 'confirm' : 'notify';
        $in['role'] = (string)$def['role'];
        $in['conditions'] = [];
        $in['match'] = [];
        $in['cascade'] = [];
        $in['stages'] = $def['timing'] !== '' ? [self::defaultStage($def)] : [];
        $in['targets'] = array_values(array_filter((array)$in['targets'], static function ($t) use ($def): bool {
            return ($t['kind'] ?? '') !== 'subject' || in_array((string)($t['subject'] ?? ''), $def['subjects'], true);
        }));
        if ($in['targets'] === []) {
            $in['targets'] = [self::defaultTarget($def)];
        }
        return $in;
    }

    /**
     * Add or remove a row of an unsaved form.
     *
     * @param array<string,mixed> $in result of fromPost
     * @param string $step add_target | del_target:N | add_stage | del_stage:N | add_escalate:S | del_escalate:S:N | add_condition | del_condition:N
     * @return array<string,mixed>
     */
    public static function step(array $in, string $step): array
    {
        $def = NotifyCatalog::get((string)$in['event']);
        if ($def === null) {
            return $in;
        }
        $p = explode(':', $step);
        $n = (int)($p[1] ?? 0);
        $staff = ['kind' => 'staff', 'user_ids' => [], 'channels' => ['bot'], 'strategy' => 'all'];
        switch ($p[0]) {
            case 'add_target':
                $in['targets'][] = $in['targets'] === [] ? self::defaultTarget($def) : $staff;
                break;
            case 'del_target':
                unset($in['targets'][$n]);
                break;
            case 'add_stage':
                $stage = self::defaultStage($def, count($in['stages']));
                $keys = array_column($in['stages'], 'key');
                for ($i = 1; in_array($stage['key'], $keys, true); $i++) {
                    $stage['key'] = 's' . $i;
                }
                $in['stages'][] = $stage;
                break;
            case 'del_stage':
                unset($in['stages'][$n]);
                break;
            case 'add_escalate':
                if (isset($in['stages'][$n])) {
                    $in['stages'][$n]['escalate'][] = $staff;
                }
                break;
            case 'del_escalate':
                unset($in['stages'][$n]['escalate'][(int)($p[2] ?? 0)]);
                break;
            case 'add_condition':
                foreach ($def['fields'] as $f) {
                    if (!self::isMatchField($def, (string)$f['id'])) {
                        $in['conditions'][] = ['field' => $f['id'], 'op' => $f['op'][0], 'value' => ''];
                        break;
                    }
                }
                break;
            case 'del_condition':
                unset($in['conditions'][$n]);
                break;
        }
        foreach (['targets', 'stages', 'conditions'] as $k) {
            $in[$k] = array_values((array)$in[$k]);
        }
        return $in;
    }

    /**
     * Services and their types have pickers of their own for events that know the services of a visit.
     *
     * @param array<string,mixed> $def
     */
    public static function isMatchField(array $def, string $field): bool
    {
        return in_array($field, ['goods', 'procedure_type'], true)
            && in_array('goods', array_column($def['fields'], 'id'), true);
    }

    /** @param array<string,mixed> $def @return array<string,mixed> */
    public static function defaultTarget(array $def): array
    {
        return $def['subjects'] !== []
            ? ['kind' => 'subject', 'subject' => $def['subjects'][0], 'channels' => ['bot'], 'strategy' => 'all']
            : ['kind' => 'staff', 'user_ids' => [], 'channels' => ['bot'], 'strategy' => 'all'];
    }

    /** @param array<string,mixed> $def @return array<string,mixed> */
    public static function defaultStage(array $def, int $n = 0): array
    {
        $timing = (string)$def['timing'];
        return [
            'key' => 's' . ($n + 1),
            'anchor' => $timing === '' ? 'now' : 'event',
            'offset_sec' => $timing === 'before' ? ($n > 0 ? -7200 : -86400) : ($timing === 'after' ? 7200 : 0),
            'retry_sec' => 0,
            'max_attempts' => 1,
            'expire_sec' => 7200,
            'template' => '',
            'outcomes' => [],
            'escalate' => [],
        ];
    }

    /**
     * Unfinished recipients (nobody picked yet) stay in the form; saving them is refused by missing().
     *
     * @param array<string,mixed> $r who, chat, staff[], role, flag, shift_role, delivery, channels[]
     * @return array<string,mixed>|null
     */
    public static function targetFromScreen(array $r): ?array
    {
        $who = (string)($r['who'] ?? '');
        if ($who === '') {
            return null;
        }
        if ($who === 'chat') {
            $t = self::chatTarget(trim((string)($r['chat'] ?? '')));
            $t['platform'] = $t['bot_chat_id'] > 0 ? '' : (string)($r['platform'] ?? '');
            return $t;
        }
        if (strpos($who, 'subject:') === 0) {
            $t = ['kind' => 'subject', 'subject' => substr($who, 8)];
        } elseif ($who === 'staff') {
            $t = ['kind' => 'staff', 'user_ids' => array_values(array_map('intval', (array)($r['staff'] ?? [])))];
        } elseif ($who === 'role') {
            $t = ['kind' => 'role', 'status_id' => (int)($r['role'] ?? 0)];
        } elseif ($who === 'flag') {
            $t = ['kind' => 'flag', 'flag' => (string)($r['flag'] ?? '')];
        } elseif ($who === 'on_shift') {
            $t = ['kind' => 'on_shift', 'status_id' => (int)($r['shift_role'] ?? 0)];
        } else {
            return null;
        }
        $channels = array_values(array_intersect(array_map('strval', (array)($r['channels'] ?? [])), NotifyRulesRepository::CHANNELS));
        switch ((string)($r['delivery'] ?? 'bot')) {
            case 'turn':
                $channels = array_values(array_diff($channels, ['bot', 'inapp']));
                if ($channels === []) {
                    $channels = ModuleManager::isEnabled('sms') ? ['telegram', 'max', 'sms'] : ['telegram', 'max'];
                }
                return $t + ['channels' => $channels, 'strategy' => 'cascade'];
            case 'all':
                return $t + ['channels' => $channels !== [] ? $channels : ['bot'], 'strategy' => 'all'];
            case 'first':
                return $t + ['channels' => $channels !== [] ? $channels : ['telegram', 'max'], 'strategy' => 'first_available'];
            case 'journal':
                return $t + ['channels' => ['inapp'], 'strategy' => 'all'];
        }
        return $t + ['channels' => ['bot'], 'strategy' => 'all'];
    }

    /** Which delivery choice a stored recipient corresponds to. */
    public static function deliveryOf(array $t): string
    {
        $strategy = (string)($t['strategy'] ?? 'all');
        if ($strategy === 'cascade') {
            return 'turn';
        }
        if ($strategy === 'first_available') {
            return 'first';
        }
        $channels = array_values((array)($t['channels'] ?? ['bot']));
        if ($channels === ['inapp']) {
            return 'journal';
        }
        return array_values(array_diff($channels, ['inapp'])) === ['bot'] ? 'bot' : 'all';
    }

    /** @return array<string,mixed> */
    private static function chatTarget(string $value): array
    {
        $id = preg_match('/^#(\d+)$/', $value, $m) === 1 ? (int)$m[1] : 0;
        return ['kind' => 'chat', 'bot_chat_id' => $id, 'chat_id' => $id > 0 ? '' : $value, 'platform' => '', 'channels' => ['bot'], 'strategy' => 'all'];
    }

    /**
     * First thing still not chosen, in words; empty when the rule can be saved.
     *
     * @param array<string,mixed> $in result of fromPost
     */
    public static function missing(array $in): string
    {
        if ((string)$in['event'] === '') {
            return t('notify.err.pick_event');
        }
        $targets = (array)$in['targets'];
        foreach ((array)$in['stages'] as $s) {
            $targets = array_merge($targets, (array)($s['escalate'] ?? []));
        }
        foreach ($targets as $t) {
            if (is_array($t) && NotifyText::who($t) === '') {
                return t('notify.err.' . 'pick_' . (string)$t['kind']);
            }
        }
        return '';
    }

    /**
     * @param array<string,mixed> $r
     * @param array<string,mixed> $stored stage with the same key: its text and answers are kept
     * @return array<string,mixed>
     */
    private static function stageFromScreen(array $r, array $stored, string $timing, bool $question): array
    {
        $sec = static function (string $k, int $default) use ($r): int {
            if (!isset($r[$k])) {
                return $default;
            }
            return max(0, (int)$r[$k]) * (self::UNITS[(string)($r[$k . '_unit'] ?? 'min')] ?? 60);
        };
        $s = $stored + ['key' => (string)($r['key'] ?? ''), 'template' => '', 'outcomes' => []];
        $s['anchor'] = $timing === '' ? 'now' : 'event';
        $offset = $sec('offset', 0);
        // "After" needs a lead: the fact is noticed by a tick that runs every 5 minutes.
        $s['offset_sec'] = $timing === 'before' ? -$offset : ($timing === 'after' ? max(600, $offset) : 0);
        if (isset($r['template'])) {
            $s['template'] = (string)$r['template'];
        }
        $repeat = $question ? max(0, min(9, (int)($r['repeat'] ?? 0))) : 0;
        $s['max_attempts'] = $repeat + 1;
        $s['retry_sec'] = $repeat > 0 ? max(300, $sec('retry', 3600)) : 0;
        $s['expire_sec'] = max(300, $sec('expire', (int)($stored['expire_sec'] ?? 7200)));
        $s['escalate'] = [];
        foreach ($question ? (array)($r['escalate'] ?? []) : [] as $row) {
            $t = is_array($row) ? self::targetFromScreen($row) : null;
            if ($t !== null) {
                $s['escalate'][] = $t;
            }
        }
        return $s;
    }

    /**
     * @param array<int|string,mixed> $rows field, field_was, op, value (scalar or list)
     * @param array<string,mixed> $def
     * @return list<array{field:string,op:string,value:mixed}>
     */
    private static function conditionsFromScreen(array $rows, array $def): array
    {
        $fields = [];
        foreach ($def['fields'] as $f) {
            $fields[(string)$f['id']] = $f;
        }
        $out = [];
        foreach ($rows as $r) {
            $fid = is_array($r) ? (string)($r['field'] ?? '') : '';
            if (!isset($fields[$fid])) {
                continue;
            }
            $ops = $fields[$fid]['op'];
            if ((string)($r['field_was'] ?? $fid) !== $fid) {
                $out[] = ['field' => $fid, 'op' => $ops[0], 'value' => ''];
                continue;
            }
            $op = in_array((string)($r['op'] ?? ''), $ops, true) ? (string)$r['op'] : $ops[0];
            $values = array_values(array_filter(array_map('strval', (array)($r['value'] ?? [])), static fn ($v) => trim($v) !== ''));
            if (count($values) < 2) {
                $out[] = ['field' => $fid, 'op' => $op, 'value' => $values[0] ?? ''];
                continue;
            }
            $many = ['eq' => 'in', 'neq' => 'nin'][$op] ?? $op;
            if (in_array($many, $ops, true)) {
                $out[] = ['field' => $fid, 'op' => $many, 'value' => $values];
            } else {
                // "is not A and is not B" without a list operator is two conditions.
                foreach ($op === 'neq' ? $values : [$values[0]] as $v) {
                    $out[] = ['field' => $fid, 'op' => $op, 'value' => $v];
                }
            }
        }
        return $out;
    }

    /**
     * Drop conditions without a value before saving.
     *
     * @param list<array<string,mixed>> $conditions
     * @return list<array<string,mixed>>
     */
    public static function filled(array $conditions): array
    {
        return array_values(array_filter($conditions, static fn ($c) => is_array($c) && ($c['value'] ?? '') !== '' && ($c['value'] ?? []) !== []));
    }

    /**
     * Agent row: kind, value, platform, channels[], strategy, or a target in the stored shape.
     *
     * @param array<string,mixed> $r
     * @return array<string,mixed>|null
     */
    public static function targetFromRow(array $r): ?array
    {
        $kind = (string)($r['kind'] ?? '');
        if ($kind === '') {
            return self::targetFromScreen($r);
        }
        if (!array_key_exists('value', $r)) {
            return $r;
        }
        $value = trim((string)$r['value']);
        if ($value === '' && $kind !== 'on_shift') {
            return null;
        }
        $t = [
            'kind' => $kind,
            'channels' => (array)($r['channels'] ?? ['bot']),
            'strategy' => (string)($r['strategy'] ?? 'all'),
            'platform' => (string)($r['platform'] ?? ''),
        ];
        if ($kind === 'chat') {
            return array_merge(self::chatTarget($value), ['platform' => $t['platform']]);
        }
        $key = ['staff' => 'user_ids', 'role' => 'status_id', 'on_shift' => 'status_id', 'flag' => 'flag', 'subject' => 'subject'][$kind] ?? '';
        if ($key !== '') {
            $t[$key] = $value;
        }
        return $t;
    }

    /**
     * Agent row: offset_min / retry_min / expire_min, or a stage in the stored shape (seconds).
     *
     * @param array<string,mixed> $r
     * @return array<string,mixed>
     */
    private static function stageFromRow(array $r): array
    {
        foreach (['offset', 'retry', 'expire'] as $k) {
            if (isset($r[$k . '_min'])) {
                $r[$k . '_sec'] = (int)$r[$k . '_min'] * 60;
            }
        }
        $r['escalate'] = array_values(array_filter(array_map(
            [self::class, 'targetFromRow'],
            array_filter((array)($r['escalate'] ?? []), 'is_array')
        )));
        return $r;
    }

    /** @param mixed $v @return list<string> */
    private static function csv($v): array
    {
        if (is_array($v)) {
            return array_values(array_map('strval', $v));
        }
        return preg_split('/[\s,;]+/', trim((string)$v), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /** @return array<string,mixed> empty rule for the "new" form */
    public static function blank(string $event = ''): array
    {
        return [
            'id' => 0, 'name' => '', 'event' => $event, 'enabled' => 1, 'sort' => 100, 'stop_on_match' => 0,
            'kind' => 'notify', 'role' => '', 'priority' => 0, 'match' => [], 'cascade' => [],
            'conditions' => [], 'targets' => [], 'template' => '', 'template_id' => 0, 'stages' => [],
            'quiet_from' => '', 'quiet_to' => '', 'recipe' => [], 'recipe_id' => '',
        ];
    }
}
