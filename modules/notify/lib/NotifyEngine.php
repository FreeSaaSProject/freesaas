<?php
declare(strict_types=1);

/**
 * Rule engine. Producers emit `notify.event`:
 *   event, ctx (vars + condition fields), subjects (client|operator|author → ids), entity, entity_id,
 *   client_id, anchor_ts, closes_tasks, dedupe_suffix.
 * Listener result keys: handled, matched (rule ids), results (delivery rows), error.
 * Producers that offer confirm timers also answer `notify.scan` (see tick()).
 */
final class NotifyEngine
{
    /** The furthest a rule may be from its event, either way; NotifyRulesRepository::save refuses more. */
    public const MAX_OFFSET = 7776000; // 90 days

    /**
     * EventBus listener for notify.event. Never throws into the host action.
     *
     * @param mixed $payload
     * @return array<string,mixed>
     */
    public static function onEvent($payload): array
    {
        if (!is_array($payload)) {
            return ['handled' => false, 'error' => 'invalid payload'];
        }
        try {
            return self::process($payload, false);
        } catch (Throwable $e) {
            error_log('[notify.event] ' . $e->getMessage());
            $payload['handled'] = false;
            $payload['error'] = $e->getMessage();
            return $payload;
        }
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed> payload + handled/matched/results (+ tasks when planning confirm rules)
     */
    public static function process(array $payload, bool $dry = false): array
    {
        $p = self::normalize($payload);
        $payload['handled'] = false;
        $payload['matched'] = [];
        $payload['results'] = [];
        $payload['tasks'] = [];
        if ($p['event'] === '' || !NotifyRulesRepository::tableReady()) {
            return $payload;
        }
        if (!$dry && !empty($payload['closes_tasks']) && $p['entity_id'] > 0) {
            NotifyTasksRepository::cancelByEntity($p['entity'], $p['entity_id'], 'closed');
            if (class_exists('NotifyCascade', false)) {
                NotifyCascade::stopByEntity($p['entity'], $p['entity_id']);
            }
        }
        $def = NotifyCatalog::get($p['event']) ?? ['default_template' => '', 'outcomes' => [], 'anchor' => ''];
        $queued = false;
        $matched = [];
        foreach (NotifyRulesRepository::listEnabledByEvent($p['event']) as $rule) {
            if (!self::ruleMatches($rule, $p['ctx'])) {
                continue;
            }
            $matched[] = $rule;
            if (!empty($rule['stop_on_match']) && (string)($rule['role'] ?? '') === '') {
                break;
            }
        }
        $selected = class_exists('NotifyVisitCompose', false) ? NotifyVisitCompose::select($matched) : $matched;
        foreach ($selected as $rule) {
            $payload['matched'][] = (int)$rule['id'];
            if ($rule['kind'] === 'confirm') {
                foreach (self::ensureTasks($rule, $p, $def, $dry) as $t) {
                    $payload['tasks'][] = $t['task'];
                    $payload['results'] = array_merge($payload['results'], $t['results']);
                }
            } else {
                $payload['results'] = array_merge($payload['results'], self::runNotify($rule, $p, $def, $dry));
            }
            if (!empty($rule['stop_on_match'])) {
                break;
            }
        }
        foreach ($payload['results'] as $r) {
            if (($r['status'] ?? '') === 'queued') {
                $queued = true;
            }
        }
        if ($queued && !$dry) {
            NotifyChannels::flush();
        }
        $payload['handled'] = $payload['matched'] !== [];
        return $payload;
    }

    /**
     * Dry run of ONE rule (enabled or not): nothing is written or sent.
     *
     * @param array<string,mixed> $rule hydrated rule
     * @param array<string,mixed> $payload event, ctx, subjects, entity, entity_id, client_id, anchor_ts
     * @return array{matched:bool,text:string,results:list<array<string,mixed>>,tasks:list<array<string,mixed>>}
     */
    public static function testRule(array $rule, array $payload): array
    {
        $payload['event'] = $rule['event'];
        $p = self::normalize($payload);
        $def = NotifyCatalog::get($p['event']) ?? ['default_template' => '', 'outcomes' => []];
        $out = ['matched' => self::ruleMatches($rule, $p['ctx']), 'text' => '', 'results' => [], 'tasks' => []];
        $tpl = (string)$rule['template'];
        if ($rule['kind'] === 'confirm' && $rule['stages'] !== [] && trim((string)$rule['stages'][0]['template']) !== '') {
            $tpl = (string)$rule['stages'][0]['template'];
        }
        $vars = $p['ctx'] + ['task_id' => 0];
        $out['text'] = NotifyTemplate::forRule($rule, $vars, 'bot', (string)$def['default_template']);
        if ($tpl !== '' && (int)($rule['template_id'] ?? 0) < 1) {
            $out['text'] = NotifyTemplate::render($tpl, $vars, (string)$def['default_template']);
        }
        $out['sms'] = NotifyTemplate::smsLength(NotifyTemplate::forRule($rule, $vars, 'sms', (string)$def['default_template']));
        if (!$out['matched']) {
            return $out;
        }
        if ($rule['kind'] === 'confirm') {
            foreach (self::ensureTasks($rule, $p, $def, true) as $t) {
                $out['tasks'][] = $t['task'];
            }
        }
        $out['results'] = self::sendToTargets($rule, $rule['targets'], $out['text'], $p, ['dry' => true]);
        return $out;
    }

    /**
     * Placeholder values for every var of an event (rule test form).
     *
     * @param array<string,mixed> $def
     * @return array<string,string>
     */
    public static function sampleCtx(array $def): array
    {
        $out = [];
        foreach ((array)($def['vars'] ?? []) as $v) {
            $out[(string)$v] = '[' . $v . ']';
        }
        return $out;
    }

    /**
     * Conditions plus recipe match (goods / procedure types on the visit).
     *
     * @param array<string,mixed> $rule
     * @param array<string,mixed> $ctx
     */
    public static function ruleMatches(array $rule, array $ctx): bool
    {
        if (!self::conditionsMatch((array)($rule['conditions'] ?? []), $ctx)) {
            return false;
        }
        $match = is_array($rule['match'] ?? null) ? $rule['match'] : [];
        $wantGoods = array_values(array_filter(array_map('intval', (array)($match['goods'] ?? []))));
        $wantTypes = array_values(array_filter(array_map('intval', (array)($match['types'] ?? []))));
        if ($wantGoods !== []) {
            $have = array_map('intval', is_array($ctx['goods'] ?? null) ? $ctx['goods'] : [$ctx['good_id'] ?? 0]);
            if (array_intersect($wantGoods, $have) === []) {
                return false;
            }
        }
        if ($wantTypes !== []) {
            $have = array_map('intval', is_array($ctx['procedure_type'] ?? null) ? $ctx['procedure_type'] : [$ctx['procedure_type'] ?? 0]);
            if (array_intersect($wantTypes, $have) === []) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param array<string,mixed> $ctx
     * @param list<array{field:string,op:string,value:mixed}> $conditions
     */
    public static function conditionsMatch(array $conditions, array $ctx): bool
    {
        foreach ($conditions as $c) {
            if (!self::evaluateCondition((string)($c['field'] ?? ''), (string)($c['op'] ?? 'eq'), $c['value'] ?? '', $ctx)) {
                return false;
            }
        }
        return true;
    }

    /**
     * List context values (e.g. product_categories) match when ANY element matches (eq/in/contains)
     * and for neq/nin when NONE matches.
     *
     * @param mixed $value
     * @param array<string,mixed> $ctx
     */
    public static function evaluateCondition(string $field, string $op, $value, array $ctx): bool
    {
        $have = $ctx[$field] ?? '';
        $haveList = [];
        foreach (is_array($have) ? $have : [$have] as $h) {
            $haveList[] = is_bool($h) ? ($h ? '1' : '0') : (string)(is_scalar($h) ? $h : '');
        }
        $want = is_array($value) ? array_map('strval', $value) : [(string)$value];
        $eq = static function (string $a, string $b): bool {
            return is_numeric($a) && is_numeric($b) ? (float)$a === (float)$b : strcasecmp($a, $b) === 0;
        };
        $anyIn = static function (array $haves, array $wants) use ($eq): bool {
            foreach ($haves as $h) {
                foreach ($wants as $w) {
                    if ($eq($h, $w)) {
                        return true;
                    }
                }
            }
            return false;
        };
        switch ($op) {
            case 'eq':
            case 'in':
                return $anyIn($haveList, $want);
            case 'neq':
            case 'nin':
                return !$anyIn($haveList, $want);
            case 'contains':
                foreach ($haveList as $h) {
                    if ($want[0] !== '' && mb_stripos($h, $want[0]) !== false) {
                        return true;
                    }
                }
                return false;
            case 'gt':
            case 'gte':
            case 'lt':
            case 'lte':
                $h = $haveList[0] ?? '';
                if (!is_numeric($h) || !is_numeric($want[0])) {
                    return false;
                }
                $a = (float)$h;
                $b = (float)$want[0];
                return $op === 'gt' ? $a > $b : ($op === 'gte' ? $a >= $b : ($op === 'lt' ? $a < $b : $a <= $b));
        }
        return false;
    }

    // ---- notify kind -----------------------------------------------------------------

    /**
     * @param array<string,mixed> $rule
     * @param array<string,mixed> $p
     * @param array<string,mixed> $def
     * @return list<array<string,mixed>>
     */
    private static function runNotify(array $rule, array $p, array $def, bool $dry): array
    {
        $text = NotifyTemplate::forRule($rule, $p['ctx'], 'bot', (string)($def['default_template'] ?? ''));
        if (trim($text) === '') {
            return [];
        }
        $extra = [
            'dedupe' => 'n' . $rule['id'] . ':' . $p['event'] . ':' . $p['entity_id'] . ':' . $p['dedupe_suffix'],
            'dry' => $dry,
            'texts' => NotifyTemplate::channelTexts($rule, $p['ctx']),
        ];
        // Event context may carry bot attachments: images (absolute paths under var/) and inline buttons.
        if (is_array($p['ctx']['images'] ?? null) && $p['ctx']['images'] !== []) {
            $extra['images'] = $p['ctx']['images'];
        }
        if (is_array($p['ctx']['buttons'] ?? null) && $p['ctx']['buttons'] !== []) {
            $extra['buttons'] = $p['ctx']['buttons'];
        }
        return self::sendToTargets($rule, $rule['targets'], $text, $p, $extra);
    }

    /**
     * @param array<string,mixed> $rule
     * @param list<array<string,mixed>> $targets
     * @param array<string,mixed> $p
     * @param array<string,mixed> $extra dedupe, dry, buttons, task_id
     * @return list<array<string,mixed>>
     */
    private static function sendToTargets(array $rule, array $targets, string $text, array $p, array $extra): array
    {
        $out = [];
        foreach (NotifyTargets::expand($targets, $p['subjects']) as $rcpt) {
            $opts = array_merge($extra, [
                'rule_id' => (int)$rule['id'],
                'event' => $p['event'],
                'entity' => $p['entity'],
                'entity_id' => $p['entity_id'],
                'client_id' => $p['client_id'],
                'dtsend' => self::quietUntil($rule, (string)$rcpt['rcpt_kind']),
            ]);
            // Only recipients set to "one by one" cascade; the order lives in their channel list.
            if ((string)($rcpt['strategy'] ?? '') === 'cascade' && class_exists('NotifyCascade', false) && empty($extra['dry'])) {
                foreach (NotifyCascade::start($rule, $rcpt, (array)$rcpt['channels'], $text, $p, $opts) as $r) {
                    $out[] = $r;
                }
                continue;
            }
            foreach (NotifyChannels::deliver($rcpt, $text, $opts) as $r) {
                $out[] = $r;
            }
        }
        return $out;
    }

    /**
     * When a message may leave: 0 = now, otherwise the end of the quiet window.
     *
     * @param array<string,mixed> $rule
     */
    public static function quietUntil(array $rule, string $rcptKind): int
    {
        $from = (string)($rule['quiet_from'] ?? '');
        $to = (string)($rule['quiet_to'] ?? '');
        $now = time();
        if ($from !== '' && $to !== '') {
            $ts = NotifyConfig::quietShift($now, $from, $to);
        } elseif ($rcptKind === 'client') {
            $ts = NotifyConfig::quietShift($now, NotifyConfig::get('quiet_from'), NotifyConfig::get('quiet_to'));
        } else {
            return 0;
        }
        return $ts > $now ? $ts : 0;
    }

    // ---- confirm kind ----------------------------------------------------------------

    /**
     * Create (idempotently) one task per stage; immediate stages fire right away.
     *
     * @param array<string,mixed> $rule
     * @param array<string,mixed> $p
     * @param array<string,mixed> $def
     * @return list<array{task:array<string,mixed>,results:list<array<string,mixed>>}>
     */
    public static function ensureTasks(array $rule, array $p, array $def, bool $dry = false): array
    {
        $out = [];
        $now = time();
        foreach ($rule['stages'] as $stage) {
            $immediate = $stage['anchor'] === 'now' && $stage['offset_sec'] <= 0;
            $anchor = $stage['anchor'] === 'now' ? $now : ($p['anchor_ts'] > 0 ? $p['anchor_ts'] : $now);
            $due = $immediate ? $now : $anchor + $stage['offset_sec'];
            if (!$immediate && $due < $now - 60) {
                continue; // stage window already passed for this entity
            }
            $row = [
                'rule_id' => $rule['id'],
                'event' => $p['event'],
                'entity' => $p['entity'],
                'entity_id' => $p['entity_id'],
                'client_id' => $p['client_id'],
                'stage_key' => $stage['key'],
                'anchor_ts' => $anchor,
                'due_ts' => $due,
                'dedupe_key' => 't:' . $rule['id'] . ':' . $p['entity'] . ':' . $p['entity_id'] . ':' . $stage['key'],
            ];
            if ($dry) {
                $out[] = ['task' => $row + ['status' => 'planned'], 'results' => []];
                continue;
            }
            $task = NotifyTasksRepository::create($row);
            if ($task === null) {
                continue;
            }
            $results = [];
            if ($task['STATUS'] === 'pending' && (int)$task['ATTEMPTS'] === 0) {
                // Entity moved (e.g. appointment rescheduled): follow the event anchor until first send.
                if ($stage['anchor'] === 'event' && (int)$task['DUE_TS'] !== $due) {
                    NotifyTasksRepository::touch((int)$task['ID'], 0, $due, 0);
                }
                if ($immediate) {
                    $results = self::fireTask($task, $rule, $stage, $p, $def);
                }
            }
            $out[] = ['task' => $task, 'results' => $results];
        }
        return $out;
    }

    /**
     * Send the stage message with outcome buttons; schedule retry or expiry.
     *
     * @param array<string,mixed> $task
     * @param array<string,mixed> $rule
     * @param array<string,mixed> $stage
     * @param array<string,mixed> $p
     * @param array<string,mixed> $def
     * @return list<array<string,mixed>>
     */
    private static function fireTask(array $task, array $rule, array $stage, array $p, array $def, bool $escalate = false): array
    {
        $vars = $p['ctx'] + ['task_id' => (int)$task['ID']];
        $stageTpl = trim((string)$stage['template']);
        $text = $stageTpl !== ''
            ? NotifyTemplate::render($stageTpl, $vars, (string)($def['default_template'] ?? ''))
            : NotifyTemplate::forRule($rule, $vars, 'bot', (string)($def['default_template'] ?? ''));
        $prefix = $escalate ? t('notify.escalation.prefix') . "\n" : '';
        $text = $prefix . $text;
        $attempt = (int)$task['ATTEMPTS'] + 1;
        $results = self::sendToTargets(
            $rule,
            $escalate && $stage['escalate'] !== [] ? $stage['escalate'] : $rule['targets'],
            $text,
            $p,
            [
                'dedupe' => 'task' . $task['ID'] . ':' . ($escalate ? 'esc' : 'a' . $attempt),
                'buttons' => self::buttons((int)$task['ID'], self::stageOutcomes($stage, $def)),
                'task_id' => (int)$task['ID'],
                'texts' => $stageTpl !== '' ? [] : NotifyTemplate::channelTexts($rule, $vars, $prefix),
            ]
        );
        $lastId = 0;
        foreach ($results as $r) {
            if (!empty($r['delivery_id'])) {
                $lastId = (int)$r['delivery_id'];
            }
        }
        $now = time();
        $effMax = $stage['retry_sec'] > 0 ? $stage['max_attempts'] : 1;
        $next = $attempt < $effMax ? $now + $stage['retry_sec'] : $now + $stage['expire_sec'];
        NotifyTasksRepository::touch((int)$task['ID'], $attempt, $next, $lastId, $escalate ? 'escalated' : '');
        return $results;
    }

    /**
     * @param array<string,mixed> $stage
     * @param array<string,mixed> $def
     * @return list<string>
     */
    public static function stageOutcomes(array $stage, array $def): array
    {
        $o = $stage['outcomes'] !== [] ? $stage['outcomes'] : (array)($def['outcomes'] ?? []);
        return array_values(array_filter(array_map('strval', $o), static fn ($x) => preg_match('/^[a-z][a-z0-9_]{0,31}$/', $x) === 1));
    }

    /**
     * Inline keyboard; callback_data = nt:<taskId>:<outcome>.
     *
     * @param list<string> $outcomes
     * @return array{inline_keyboard:list<list<array<string,string>>>}
     */
    public static function buttons(int $taskId, array $outcomes): array
    {
        $rows = [];
        foreach ($outcomes as $o) {
            $rows[] = [['text' => self::outcomeLabel($o), 'callback_data' => 'nt:' . $taskId . ':' . $o]];
        }
        return ['inline_keyboard' => $rows];
    }

    /**
     * Buttons for a client: in the first person and without the staff-only "did not answer".
     *
     * @param array<string,mixed> $buttons
     * @return array<string,mixed>
     */
    public static function clientButtons(array $buttons): array
    {
        $rows = [];
        foreach ((array)($buttons['inline_keyboard'] ?? []) as $row) {
            $row = array_values(array_filter((array)$row, static function ($b): bool {
                return !is_array($b) || preg_match('/^nt:\d+:no_answer$/', (string)($b['callback_data'] ?? '')) !== 1;
            }));
            foreach ($row as $i => $b) {
                if (is_array($b) && preg_match('/^nt:\d+:([a-z][a-z0-9_]*)$/', (string)($b['callback_data'] ?? ''), $m) === 1) {
                    $row[$i]['text'] = self::outcomeLabel($m[1], true);
                }
            }
            if ($row !== []) {
                $rows[] = $row;
            }
        }
        $buttons['inline_keyboard'] = $rows;
        return $buttons;
    }

    /** @param bool $client the client answers for themselves ("I will come"), staff mark the result ("Confirmed") */
    public static function outcomeLabel(string $outcome, bool $client = false): string
    {
        if ($client && ($own = t('notify.outcome.client.' . $outcome)) !== 'notify.outcome.client.' . $outcome) {
            return $own;
        }
        $key = 'notify.outcome.' . $outcome;
        $label = t($key);
        return $label !== $key ? $label : ucfirst(str_replace('_', ' ', $outcome));
    }

    /**
     * Resolve a pending task exactly once and announce it (`notify.task.resolved`).
     *
     * @return array{ok:bool,error:string,task:?array<string,mixed>}
     */
    public static function resolveTask(int $taskId, string $outcome, int $by = 0, string $comment = ''): array
    {
        $task = NotifyTasksRepository::find($taskId);
        if ($task === null) {
            return ['ok' => false, 'error' => t('notify.err.task_not_found'), 'task' => null];
        }
        $rule = NotifyRulesRepository::find((int)$task['RULE_ID']);
        $def = NotifyCatalog::get((string)$task['EVENT']) ?? [];
        $allowed = (array)($def['outcomes'] ?? []);
        foreach ((array)($rule['stages'] ?? []) as $st) {
            if ($st['key'] === $task['STAGE_KEY'] && $st['outcomes'] !== []) {
                $allowed = $st['outcomes'];
            }
        }
        if ($allowed !== [] && !in_array($outcome, $allowed, true)) {
            return ['ok' => false, 'error' => t('notify.err.outcome'), 'task' => $task];
        }
        if (!NotifyTasksRepository::resolve($taskId, $outcome, $by, $comment)) {
            return ['ok' => false, 'error' => t('notify.err.task_closed'), 'task' => $task];
        }
        $task = NotifyTasksRepository::find($taskId) ?? $task;
        if (class_exists('NotifyCascade', false)) {
            NotifyCascade::stopByTask($taskId, $outcome);
        }
        EventBus::emit('notify.task.resolved', [
            'task_id' => $taskId,
            'task' => $task,
            'outcome' => $outcome,
            'event' => (string)$task['EVENT'],
            'entity' => (string)$task['ENTITY'],
            'entity_id' => (int)$task['ENTITY_ID'],
            'client_id' => (int)$task['CLIENT_ID'],
            'resolved_by' => $by,
            'comment' => $comment,
        ]);
        return ['ok' => true, 'error' => '', 'task' => $task];
    }

    // ---- cron ------------------------------------------------------------------------

    /**
     * Scan providers, ensure timed tasks, fire due stages / retries / escalations, expire.
     *
     * @return array<string,mixed>
     */
    public static function tick(): array
    {
        $stats = ['synced' => 0, 'scanned' => 0, 'tasks_new' => 0, 'fired' => 0, 'escalated' => 0, 'expired' => 0, 'cancelled' => 0, 'cascade' => 0];
        if (!NotifyRulesRepository::tableReady()) {
            return $stats;
        }
        $stats['synced'] = NotifyChannels::syncQueued(200);
        if (class_exists('NotifyCascade', false)) {
            $stats['cascade'] = NotifyCascade::tick(50);
        }
        $limit = NotifyConfig::int('tick_limit', 5, 500);

        // 1) timed stages for entities that already exist
        $rules = class_exists('NotifyRulesRepository', false) ? NotifyRulesRepository::listEnabledTimed() : NotifyRulesRepository::listEnabledConfirm();
        $events = [];
        foreach ($rules as $rule) {
            $w = $events[$rule['event']] ?? ['back' => 86400, 'ahead' => 3600];
            foreach ($rule['stages'] as $st) {
                $sec = max(-self::MAX_OFFSET, min(self::MAX_OFFSET, (int)$st['offset_sec']));
                $w['ahead'] = max($w['ahead'], abs($sec) + 3600);
                // "3 days after the visit": the visit itself is already 3 days old when the message is due.
                $w['back'] = max($w['back'], $sec + 86400);
            }
            $events[$rule['event']] = $w;
        }
        if ($events !== []) {
            $now = time();
            $byEvent = [];
            foreach ($events as $event => $w) {
                foreach (self::collectScan([(string)$event], $now - $w['back'], $now + $w['ahead'], null) as $item) {
                    $stats['scanned']++;
                    $byEvent[$item['event']][] = $item;
                }
            }
            foreach ($byEvent as $event => $items) {
                $eventRules = array_values(array_filter($rules, static fn ($r) => $r['event'] === $event));
                foreach ($items as $item) {
                    $matched = [];
                    foreach ($eventRules as $rule) {
                        if (self::ruleMatches($rule, $item['ctx'])) {
                            $matched[] = $rule;
                        }
                    }
                    $selected = class_exists('NotifyVisitCompose', false) ? NotifyVisitCompose::select($matched) : $matched;
                    $def = NotifyCatalog::get($event) ?? [];
                    foreach ($selected as $rule) {
                        if ($rule['kind'] === 'confirm') {
                            $stats['tasks_new'] += count(self::ensureTasks($rule, $item, $def));
                        } else {
                            $stats['fired'] += self::fireTimedNotify($rule, $item, $def);
                        }
                    }
                }
            }
        }

        // 2) due tasks
        foreach (NotifyTasksRepository::listDue($limit) as $task) {
            self::tickTask($task, $stats);
        }
        NotifyChannels::flush();

        // 3) housekeeping (once around 03:00)
        if ((int)date('G') === 3 && (int)date('i') < 5) {
            NotifyDeliveriesRepository::purgeOlderThan(NotifyConfig::int('journal_keep_days', 0, 3650));
        }
        return $stats;
    }

    /**
     * Timed notify (remind/prep): fire when the stage window is due; deliveries dedupe repeats.
     *
     * @param array<string,mixed> $rule
     * @param array<string,mixed> $item
     * @param array<string,mixed> $def
     */
    private static function fireTimedNotify(array $rule, array $item, array $def): int
    {
        $now = time();
        $stages = (array)($rule['stages'] ?? []);
        if ($stages === []) {
            $stages = [['key' => 'now', 'anchor' => 'event', 'offset_sec' => 0, 'template' => '']];
        }
        $n = 0;
        foreach ($stages as $stage) {
            $anchor = ((string)($stage['anchor'] ?? 'event') === 'now') ? $now : ((int)$item['anchor_ts'] > 0 ? (int)$item['anchor_ts'] : $now);
            $due = $anchor + (int)($stage['offset_sec'] ?? 0);
            if ($due > $now + 60 || $due < $now - 3600) {
                continue;
            }
            // Each stage has its own key: a neighbour leaving its window must not make this one look new.
            $one = $item;
            $one['dedupe_suffix'] = (string)($item['dedupe_suffix'] ?? '') . ':' . (string)($stage['key'] ?? 's');
            $copy = $rule;
            if (trim((string)($stage['template'] ?? '')) !== '') {
                $copy['template'] = (string)$stage['template'];
            }
            self::runNotify($copy, $one, $def, false);
            $n++;
        }
        return $n;
    }

    /** @param array<string,mixed> $task @param array<string,int> $stats */
    private static function tickTask(array $task, array &$stats): void
    {
        $id = (int)$task['ID'];
        $rule = NotifyRulesRepository::find((int)$task['RULE_ID']);
        if ($rule === null || !$rule['enabled']) {
            $stats['cancelled'] += NotifyTasksRepository::setStatus($id, 'cancelled', 'rule_off') ? 1 : 0;
            return;
        }
        $stage = null;
        foreach ($rule['stages'] as $st) {
            if ($st['key'] === $task['STAGE_KEY']) {
                $stage = $st;
            }
        }
        $item = self::resolveItem((string)$task['EVENT'], (int)$task['ENTITY_ID']);
        if ($stage === null || $item === null || !self::ruleMatches($rule, $item['ctx'])) {
            $stats['cancelled'] += NotifyTasksRepository::setStatus($id, 'cancelled', 'gone') ? 1 : 0;
            return;
        }
        $def = NotifyCatalog::get($item['event']) ?? [];
        $effMax = $stage['retry_sec'] > 0 ? $stage['max_attempts'] : 1;
        $attempts = (int)$task['ATTEMPTS'];
        if ($attempts < $effMax) {
            self::fireTask($task, $rule, $stage, $item, $def);
            $stats['fired']++;
            return;
        }
        if ($stage['escalate'] !== [] && (string)$task['OUTCOME'] !== 'escalated') {
            self::fireTask($task, $rule, $stage, $item, $def, true);
            $stats['escalated']++;
            return;
        }
        $stats['expired'] += NotifyTasksRepository::setStatus($id, 'expired', 'no_answer') ? 1 : 0;
    }

    /**
     * Current producer view of one entity (null when it no longer awaits confirmation).
     *
     * @return array<string,mixed>|null
     */
    public static function resolveItem(string $event, int $entityId): ?array
    {
        foreach (self::collectScan([$event], 0, PHP_INT_MAX, ['event' => $event, 'entity_id' => $entityId]) as $item) {
            if ($item['event'] === $event && $item['entity_id'] === $entityId) {
                return $item;
            }
        }
        return null;
    }

    /**
     * @param list<string> $events
     * @param array{event:string,entity_id:int}|null $only
     * @return list<array<string,mixed>> normalized notify.event payloads
     */
    private static function collectScan(array $events, int $from, int $to, ?array $only): array
    {
        $res = EventBus::emit('notify.scan', [
            'events' => $events,
            'from' => $from,
            'to' => $to,
            'only' => $only,
            'items' => [],
        ]);
        $out = [];
        foreach ((array)($res['items'] ?? []) as $item) {
            if (is_array($item)) {
                $n = self::normalize($item);
                if ($n['event'] !== '' && in_array($n['event'], $events, true)) {
                    $out[] = $n;
                }
            }
        }
        return $out;
    }

    // ---- helpers ---------------------------------------------------------------------

    /**
     * @param array<string,mixed> $in
     * @return array{event:string,ctx:array<string,mixed>,subjects:array<string,mixed>,entity:string,entity_id:int,client_id:int,anchor_ts:int,dedupe_suffix:string}
     */
    public static function normalize(array $in): array
    {
        $ctx = is_array($in['ctx'] ?? null) ? $in['ctx'] : [];
        $subjects = is_array($in['subjects'] ?? null) ? $in['subjects'] : [];
        $clientId = (int)($in['client_id'] ?? ($subjects['client']['client_id'] ?? 0));
        if ($clientId > 0 && !isset($subjects['client'])) {
            $subjects['client'] = ['client_id' => $clientId];
        }
        $event = trim((string)($in['event'] ?? ''));
        $anchor = (int)($in['anchor_ts'] ?? 0);
        if ($anchor < 1) {
            $def = NotifyCatalog::get($event);
            $key = (string)($def['anchor'] ?? '');
            $anchor = $key !== '' ? (int)($ctx[$key] ?? 0) : 0;
        }
        return [
            'event' => $event,
            'ctx' => $ctx,
            'subjects' => $subjects,
            'entity' => (string)($in['entity'] ?? ''),
            'entity_id' => (int)($in['entity_id'] ?? 0),
            'client_id' => $clientId,
            'anchor_ts' => $anchor,
            'dedupe_suffix' => (string)($in['dedupe_suffix'] ?? ''),
        ];
    }
}
