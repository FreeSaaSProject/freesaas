<?php
declare(strict_types=1);

/**
 * JSON recipe ↔ stored rule. Shipped files come from notify.recipes.
 */
final class NotifyRecipes
{
    /** @var array<string,array<string,mixed>>|null */
    private static $shipped = null;

    public static function legend(): array
    {
        $events = [];
        foreach (NotifyCatalog::collect() as $def) {
            $def['label_text'] = t((string)$def['label']);
            foreach ($def['fields'] as $i => $f) {
                $def['fields'][$i]['options_map'] = ($f['type'] ?? '') === 'enum' ? NotifyCatalog::fieldOptions($f) : [];
            }
            $events[] = $def;
        }
        return [
            'v' => 1,
            'agent_howto' => [
                'GET /agent/notify/legend then validate, then save after confirm',
                'POST recipe JSON; do not invent SQL or BI datasets as audience',
                'Scan facts come from owning modules via notify.scan',
                'Visit remind/confirm: one message; more specific match wins',
            ],
            'recipe_shape' => [
                'v' => 1,
                'id' => 'snake_case',
                'name' => 'plain title',
                'event' => 'catalog event id',
                'kind' => 'notify|confirm',
                'role' => 'remind|confirm|prep|aftercare|empty',
                'match' => ['goods' => [], 'types' => []],
                'conditions' => [],
                'targets' => [],
                'template_id' => 0,
                'template' => '',
                'cascade' => ['telegram', 'max', 'sms'],
                'stages' => [],
            ],
            'channels' => NotifyRulesRepository::CHANNELS,
            'strategies' => NotifyRulesRepository::STRATEGIES,
            'roles' => NotifyVisitCompose::ROLES,
            'events' => $events,
            'scan_sources' => self::scanSources($events),
            'templates' => NotifyTemplatesRepository::names(false),
            'examples' => [
                [
                    'id' => 'calendar_remind_type',
                    'event' => 'calendar.remind',
                    'role' => 'remind',
                    'match' => ['types' => [1]],
                    'targets' => [['kind' => 'subject', 'subject' => 'client', 'channels' => ['telegram', 'max', 'sms'], 'strategy' => 'cascade']],
                ],
            ],
        ];
    }

    /**
     * @param array<string,mixed>|string $recipe
     * @return array{ok:bool,errors:list<string>,recipe?:array<string,mixed>,rule?:array<string,mixed>}
     */
    public static function validate($recipe): array
    {
        $errors = [];
        if (is_string($recipe)) {
            $decoded = json_decode($recipe, true);
            $recipe = is_array($decoded) ? $decoded : null;
        }
        if (!is_array($recipe)) {
            return ['ok' => false, 'errors' => ['recipe_not_object']];
        }
        try {
            $rule = self::toRuleInput($recipe);
            NotifyRulesRepository::normalizeInput($rule);
        } catch (Throwable $e) {
            $errors[] = $e->getMessage();
        }
        $cascade = (array)($recipe['cascade'] ?? []);
        if ($cascade !== [] && in_array('bot', $cascade, true) && !in_array('telegram', $cascade, true) && !in_array('max', $cascade, true)) {
            $errors[] = 'cascade: split bot into telegram and max';
        }
        $tplId = (int)($recipe['template_id'] ?? 0);
        if ($tplId > 0 && NotifyTemplatesRepository::find($tplId) === null) {
            $errors[] = 'template_id not found';
        }
        $rule = [];
        try {
            $rule = NotifyRulesRepository::normalizeInput(self::toRuleInput($recipe));
        } catch (Throwable $e) {
            // already recorded
        }
        if ($rule !== []) {
            foreach (self::transportErrors($rule) as $err) {
                $errors[] = $err;
            }
            foreach (self::templateVarErrors($rule) as $err) {
                $errors[] = $err;
            }
        }
        return $errors === []
            ? ['ok' => true, 'errors' => [], 'recipe' => $recipe, 'rule' => self::toRuleInput($recipe)]
            : ['ok' => false, 'errors' => $errors];
    }

    /**
     * @param list<array<string,mixed>> $events
     * @return list<array{event:string,module:string}>
     */
    private static function scanSources(array $events): array
    {
        $out = [];
        foreach ($events as $def) {
            $id = (string)($def['id'] ?? '');
            if ($id === '') {
                continue;
            }
            if (str_contains($id, '.remind') || str_contains($id, '.prep') || str_contains($id, '.confirm')
                || str_contains($id, '.noshow') || str_contains($id, '.aftercare')) {
                $out[] = ['event' => $id, 'module' => (string)($def['module'] ?? '')];
            }
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $rule
     * @return list<string>
     */
    private static function transportErrors(array $rule): array
    {
        $channels = (array)($rule['cascade'] ?? []);
        foreach ((array)($rule['targets'] ?? []) as $t) {
            foreach ((array)($t['channels'] ?? []) as $ch) {
                $channels[] = (string)$ch;
            }
        }
        $errors = [];
        foreach (array_unique($channels) as $ch) {
            $ch = (string)$ch;
            if (in_array($ch, ['bot', 'telegram', 'max'], true) && !ModuleManager::isEnabled('bots')) {
                $errors[] = 'channel ' . $ch . ' needs bots';
            } elseif ($ch === 'email' && !ModuleManager::isEnabled('mail')) {
                $errors[] = 'channel email needs mail';
            } elseif ($ch === 'sms' && !ModuleManager::isEnabled('sms')) {
                $errors[] = 'channel sms needs sms';
            }
        }
        return $errors;
    }

    /**
     * @param array<string,mixed> $rule
     * @return list<string>
     */
    private static function templateVarErrors(array $rule): array
    {
        $def = NotifyCatalog::get((string)($rule['event'] ?? ''));
        $allowed = is_array($def['vars'] ?? null) ? $def['vars'] : [];
        $allowed[] = 'task_id';
        $texts = [(string)($rule['template'] ?? '')];
        foreach ((array)($rule['stages'] ?? []) as $st) {
            $texts[] = (string)($st['template'] ?? '');
        }
        $tplId = (int)($rule['template_id'] ?? 0);
        if ($tplId > 0) {
            $row = NotifyTemplatesRepository::find($tplId);
            if ($row !== null) {
                $texts[] = (string)($row['text_bot'] ?? '');
                $texts[] = (string)($row['text_email'] ?? '');
                $texts[] = (string)($row['text_sms'] ?? '');
            }
        }
        $errors = [];
        foreach ($texts as $tpl) {
            foreach (NotifyTemplate::unknownVars($tpl, $allowed) as $bad) {
                $errors[] = 'unknown {' . $bad . '}';
            }
        }
        return $errors;
    }

    /**
     * @param array<string,mixed> $recipe
     * @return array<string,mixed>
     */
    public static function toRuleInput(array $recipe): array
    {
        $targets = (array)($recipe['targets'] ?? []);
        $cascade = array_values(array_map('strval', (array)($recipe['cascade'] ?? [])));
        if ($cascade !== [] && $targets === []) {
            $targets = [[
                'kind' => 'subject',
                'subject' => 'client',
                'channels' => $cascade,
                'strategy' => 'cascade',
            ]];
        }
        $kind = (string)($recipe['kind'] ?? '');
        if ($kind === '') {
            $kind = ((string)($recipe['role'] ?? '') === 'confirm') ? 'confirm' : 'notify';
        }
        return [
            'name' => (string)($recipe['name'] ?? $recipe['id'] ?? ''),
            'recipe_id' => (string)($recipe['id'] ?? ''),
            'event' => (string)($recipe['event'] ?? $recipe['scan'] ?? ''),
            'enabled' => !array_key_exists('enabled', $recipe) || !empty($recipe['enabled']) ? 1 : 0,
            'sort' => (int)($recipe['sort'] ?? 100),
            'stop_on_match' => !empty($recipe['stop_on_match']) ? 1 : 0,
            'kind' => $kind,
            'role' => (string)($recipe['role'] ?? ''),
            'priority' => (int)($recipe['priority'] ?? 0),
            'match' => is_array($recipe['match'] ?? null) ? $recipe['match'] : [],
            'conditions' => (array)($recipe['conditions'] ?? []),
            'targets' => $targets,
            'cascade' => $cascade,
            'template_id' => (int)($recipe['template_id'] ?? 0),
            'template' => (string)($recipe['template'] ?? ''),
            'stages' => (array)($recipe['stages'] ?? []),
            'quiet_from' => (string)($recipe['quiet_from'] ?? $recipe['quiet']['from'] ?? ''),
            'quiet_to' => (string)($recipe['quiet_to'] ?? $recipe['quiet']['to'] ?? ''),
            'recipe' => $recipe,
        ];
    }

    /**
     * Recipe of a rule, always built from its current fields.
     *
     * @param array<string,mixed> $rule
     */
    public static function fromRule(array $rule): array
    {
        $targets = (array)($rule['targets'] ?? []);
        $orders = [];
        foreach ($targets as $t) {
            if (is_array($t) && ($t['strategy'] ?? '') === 'cascade') {
                $orders[implode(',', (array)$t['channels'])] = array_values((array)$t['channels']);
            }
        }
        $recipe = [
            'v' => 1,
            'id' => (string)($rule['recipe_id'] ?? '') !== '' ? (string)$rule['recipe_id'] : 'rule_' . (int)($rule['id'] ?? 0),
            'name' => (string)($rule['name'] ?? ''),
            'event' => (string)($rule['event'] ?? ''),
            'kind' => (string)($rule['kind'] ?? 'notify'),
            'role' => (string)($rule['role'] ?? ''),
            'priority' => (int)($rule['priority'] ?? 0),
            'match' => (array)($rule['match'] ?? []),
            'conditions' => (array)($rule['conditions'] ?? []),
            'targets' => $targets,
            // One common order only; recipients with different orders keep them in their own channels.
            'cascade' => count($orders) === 1 ? reset($orders) : [],
            'template_id' => (int)($rule['template_id'] ?? 0),
            'template' => (string)($rule['template'] ?? ''),
            'stages' => (array)($rule['stages'] ?? []),
            'enabled' => !empty($rule['enabled']),
            'sort' => (int)($rule['sort'] ?? 100),
            'stop_on_match' => !empty($rule['stop_on_match']),
            'quiet_from' => (string)($rule['quiet_from'] ?? ''),
            'quiet_to' => (string)($rule['quiet_to'] ?? ''),
        ];
        // The stored recipe only adds keys the rule has no column for (author notes and the like).
        $extra = is_array($rule['recipe'] ?? null) ? array_diff_key($rule['recipe'], $recipe, ['quiet' => 1, 'scan' => 1]) : [];
        return $recipe + $extra;
    }

    public static function save(array $recipe, int $id = 0): int
    {
        $v = self::validate($recipe);
        if (empty($v['ok'])) {
            throw new InvalidArgumentException(implode('; ', $v['errors']));
        }
        return NotifyRulesRepository::save($id, $v['rule']);
    }

    /** @return list<array<string,mixed>> */
    public static function shipped(): array
    {
        if (self::$shipped !== null) {
            return array_values(self::$shipped);
        }
        $payload = EventBus::emit('notify.recipes', ['recipes' => []]);
        $map = [];
        foreach ((array)($payload['recipes'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $recipe = $item;
            if (!empty($item['path']) && is_file((string)$item['path'])) {
                $decoded = json_decode((string)file_get_contents((string)$item['path']), true);
                $recipe = is_array($decoded) ? $decoded : [];
            } elseif (isset($item['recipe']) && is_array($item['recipe'])) {
                $recipe = $item['recipe'];
            }
            $id = trim((string)($recipe['id'] ?? ''));
            if ($id !== '') {
                $map[$id] = $recipe;
            }
        }
        self::$shipped = $map;
        return array_values($map);
    }

    /** @return array<string,mixed>|null */
    public static function shippedById(string $id): ?array
    {
        if ($id === '') {
            return null;
        }
        self::shipped();
        return self::$shipped[$id] ?? null;
    }

    /**
     * @param string $only one recipe id; empty = all of them
     * @return array{created:int,skipped:int,ids:list<int>}
     */
    public static function applyShipped(bool $enabled = false, string $only = ''): array
    {
        $created = 0;
        $skipped = 0;
        $ids = [];
        foreach (self::shipped() as $recipe) {
            $rid = (string)($recipe['id'] ?? '');
            if ($only !== '' && $rid !== $only) {
                continue;
            }
            if ($rid !== '' && NotifyRulesRepository::findByRecipeId($rid) !== null) {
                $skipped++;
                continue;
            }
            if (NotifyCatalog::get((string)($recipe['event'] ?? '')) === null) {
                $skipped++;
                continue;
            }
            $recipe['enabled'] = $enabled;
            $recipe['name'] = t((string)($recipe['name'] ?? $rid)); // shipped texts are i18n keys
            if (preg_match('/^[a-z_]+(\.[a-z_]+)+$/', (string)($recipe['template'] ?? '')) === 1) {
                $recipe['template'] = t((string)$recipe['template']);
            }
            unset($recipe['description']);
            try {
                $ids[] = self::save($recipe, 0);
            } catch (Throwable $e) {
                $skipped++;
                continue;
            }
            $created++;
        }
        return ['created' => $created, 'skipped' => $skipped, 'ids' => $ids];
    }
}
