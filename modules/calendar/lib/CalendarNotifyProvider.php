<?php
declare(strict_types=1);

/**
 * Native calendar visits → notify.catalog / notify.event / notify.scan / recipes / confirm outcomes.
 */
final class CalendarNotifyProvider
{
    public static function active(): bool
    {
        return ModuleManager::isEnabled('notify')
            && class_exists('NotifyEngine', false)
            && Database::tableExists('base_notify_rules');
    }

    public static function register(): void
    {
        EventBus::on('notify.catalog', [self::class, 'onCatalog']);
        EventBus::on('notify.options', [self::class, 'onOptions']);
        EventBus::on('notify.scan', [self::class, 'onScan']);
        EventBus::on('notify.recipes', [self::class, 'onRecipes']);
        EventBus::on('notify.task.resolved', [self::class, 'onResolved']);
        EventBus::on('calendar.event.saved', [self::class, 'onSaved']);
        EventBus::on('calendar.event.deleted', [self::class, 'onDeleted']);
    }

    /** @param mixed $payload */
    public static function onCatalog($payload)
    {
        if (!is_array($payload)) {
            $payload = ['events' => []];
        }
        $events = is_array($payload['events'] ?? null) ? $payload['events'] : [];
        foreach (self::catalogEvents() as $def) {
            $events[] = $def;
        }
        $payload['events'] = $events;
        return $payload;
    }

    /** @param mixed $payload */
    public static function onOptions($payload)
    {
        if (!is_array($payload)) {
            return $payload;
        }
        $key = (string)($payload['key'] ?? '');
        $opts = is_array($payload['options'] ?? null) ? $payload['options'] : [];
        if ($key === 'calendar.goods' && class_exists('ProductsRepository', false) && method_exists('ProductsRepository', 'names')) {
            foreach (ProductsRepository::names() as $id => $name) {
                $opts[(string)$id] = (string)$name;
            }
        }
        if ($key === 'calendar.types' && class_exists('ProcedureTypesRepository', false)) {
            foreach (ProcedureTypesRepository::names() as $id => $name) {
                $opts[(string)$id] = (string)$name;
            }
        }
        $payload['options'] = $opts;
        return $payload;
    }

    /** @param mixed $payload */
    public static function onScan($payload)
    {
        if (!is_array($payload)) {
            return $payload;
        }
        $want = array_intersect((array)($payload['events'] ?? []), [
            'calendar.remind', 'calendar.prep', 'calendar.confirm', 'calendar.noshow', 'calendar.aftercare',
        ]);
        if ($want === []) {
            return $payload;
        }
        $from = (int)($payload['from'] ?? 0);
        $to = (int)($payload['to'] ?? 0);
        $only = is_array($payload['only'] ?? null) ? $payload['only'] : null;
        $items = is_array($payload['items'] ?? null) ? $payload['items'] : [];
        if ($only !== null && (int)($only['entity_id'] ?? 0) > 0) {
            $ev = EventsRepository::find((int)$only['entity_id']);
            if ($ev !== null && empty($ev['is_block']) && (int)$ev['enabled'] === 1) {
                foreach ($want as $event) {
                    $items[] = self::item((string)$event, $ev);
                }
            }
            $payload['items'] = $items;
            return $payload;
        }
        if ($from < 1 || $to < $from) {
            return $payload;
        }
        $events = self::scanEvents($from, $to);
        $done = array_intersect($want, ['calendar.noshow', 'calendar.aftercare']) !== []
            ? self::withProcedure(array_map(static fn ($e) => (int)$e['id'], $events))
            : [];
        foreach ($events as $ev) {
            $came = isset($done[(int)$ev['id']]);
            foreach ($want as $event) {
                if ($event === 'calendar.noshow' && ($came || !self::isOver($ev))) {
                    continue;
                }
                if ($event === 'calendar.aftercare' && !$came) {
                    continue;
                }
                if (in_array($event, ['calendar.remind', 'calendar.prep', 'calendar.confirm'], true)
                    && (int)$ev['dtstart'] < time() - 60) {
                    continue;
                }
                $items[] = self::item((string)$event, $ev);
            }
        }
        $payload['items'] = $items;
        return $payload;
    }

    /** @param mixed $payload */
    public static function onRecipes($payload)
    {
        if (!is_array($payload)) {
            $payload = ['recipes' => []];
        }
        $recipes = is_array($payload['recipes'] ?? null) ? $payload['recipes'] : [];
        $dir = base_path('modules/calendar/recipes/notify');
        if (is_dir($dir)) {
            foreach (glob($dir . '/*.json') ?: [] as $path) {
                $recipes[] = ['path' => $path];
            }
        }
        $payload['recipes'] = $recipes;
        return $payload;
    }

    /** @param mixed $payload */
    public static function onResolved($payload)
    {
        if (!is_array($payload) || (string)($payload['entity'] ?? '') !== 'event') {
            return $payload;
        }
        $id = (int)($payload['entity_id'] ?? 0);
        $outcome = (string)($payload['outcome'] ?? '');
        if ($id < 1) {
            return $payload;
        }
        if ($outcome === 'confirmed') {
            EventsRepository::setClientConfirm($id, 'confirmed');
        } elseif ($outcome === 'client_cancelled') {
            try {
                EventsRepository::cancelVisit($id);
            } catch (Throwable $e) {
                error_log('[calendar.notify] cancel: ' . $e->getMessage());
            }
        }
        return $payload;
    }

    /** @param mixed $payload */
    public static function onSaved($payload)
    {
        if (!is_array($payload) || !self::active()) {
            return $payload;
        }
        $id = (int)($payload['id'] ?? 0);
        $ev = $id > 0 ? EventsRepository::find($id) : null;
        if ($ev === null || !empty($ev['is_block'])) {
            return $payload;
        }
        $isNew = !empty($payload['is_new']);
        if ($isNew) {
            self::emit('calendar.created', $ev);
        } else {
            self::emit('calendar.updated', $ev, ['closes_tasks' => true]);
        }
        return $payload;
    }

    /** @param mixed $payload */
    public static function onDeleted($payload)
    {
        if (!is_array($payload) || !self::active()) {
            return $payload;
        }
        $row = is_array($payload['row'] ?? null) ? $payload['row'] : [];
        $id = (int)($payload['id'] ?? $row['id'] ?? 0);
        if ($id < 1) {
            return $payload;
        }
        if ($row === [] || empty($row['ctx'])) {
            $found = EventsRepository::find($id);
            $row = $found ?? $row;
        }
        if ($row === [] || !empty($row['is_block'])) {
            return $payload;
        }
        $row['id'] = $id;
        self::emit('calendar.cancelled', $row, ['closes_tasks' => true]);
        return $payload;
    }

    /** @return list<array<string,mixed>> */
    public static function catalogEvents(): array
    {
        $fields = [
            ['id' => 'goods', 'type' => 'number', 'op' => ['eq', 'in', 'neq'], 'options_from' => 'calendar.goods', 'label' => 'calendar.notify.field.goods'],
            ['id' => 'procedure_type', 'type' => 'number', 'op' => ['eq', 'in', 'neq'], 'options_from' => 'calendar.types', 'label' => 'calendar.notify.field.types'],
            ['id' => 'product_category', 'type' => 'number', 'op' => ['eq', 'in', 'neq'], 'options_from' => 'catalog.categories', 'label' => 'calendar.notify.field.category'],
            ['id' => 'operator_id', 'type' => 'number', 'op' => ['eq', 'neq'], 'options_from' => 'notify.staff', 'label' => 'calendar.notify.field.operator'],
            ['id' => 'weekday', 'type' => 'number', 'op' => ['eq', 'in'], 'options_from' => 'notify.weekdays', 'label' => 'calendar.notify.field.weekday'],
            ['id' => 'id_branch', 'type' => 'number', 'op' => ['eq', 'neq'], 'options_from' => 'notify.branches', 'label' => 'calendar.notify.field.branch'],
            ['id' => 'lead_hours', 'type' => 'number', 'op' => ['gt', 'gte', 'lt', 'lte'], 'label' => 'calendar.notify.field.lead_hours'],
            ['id' => 'client_confirm', 'type' => 'text', 'op' => ['eq', 'neq'], 'options' => ['confirmed' => 'notify.outcome.confirmed'], 'label' => 'calendar.notify.field.confirm'],
        ];
        $vars = ['event_id', 'client_name', 'phone', 'services', 'when', 'master', 'lead_hours', 'poll_url'];
        $base = [
            'module' => 'calendar',
            'entity' => 'event',
            'fields' => $fields,
            'vars' => $vars,
            'subjects' => ['client', 'operator'],
            'anchor' => 'dtstart',
            'outcomes' => ['confirmed', 'no_answer', 'client_cancelled'],
        ];
        return [
            $base + ['id' => 'calendar.created', 'label' => 'calendar.notify.event.created', 'default_template' => 'calendar.notify.tpl.created'],
            $base + ['id' => 'calendar.updated', 'label' => 'calendar.notify.event.updated', 'default_template' => 'calendar.notify.tpl.updated'],
            $base + ['id' => 'calendar.cancelled', 'label' => 'calendar.notify.event.cancelled', 'default_template' => 'calendar.notify.tpl.cancelled'],
            $base + ['id' => 'calendar.remind', 'label' => 'calendar.notify.event.remind', 'default_template' => 'calendar.notify.tpl.remind', 'timing' => 'before', 'role' => 'remind'],
            $base + ['id' => 'calendar.prep', 'label' => 'calendar.notify.event.prep', 'default_template' => 'calendar.notify.tpl.prep', 'timing' => 'before', 'role' => 'prep'],
            $base + ['id' => 'calendar.confirm', 'label' => 'calendar.notify.event.confirm', 'default_template' => 'calendar.notify.tpl.confirm', 'timing' => 'before', 'role' => 'confirm'],
            $base + ['id' => 'calendar.noshow', 'label' => 'calendar.notify.event.noshow', 'default_template' => 'calendar.notify.tpl.noshow', 'timing' => 'after'],
            $base + ['id' => 'calendar.aftercare', 'label' => 'calendar.notify.event.aftercare', 'default_template' => 'calendar.notify.tpl.aftercare', 'timing' => 'after', 'role' => 'aftercare'],
        ];
    }

    /**
     * @param array<string,mixed> $ev
     * @param array<string,mixed> $extra
     */
    public static function emit(string $event, array $ev, array $extra = []): void
    {
        if (!self::active()) {
            return;
        }
        EventBus::emit('notify.event', self::item($event, $ev) + $extra);
    }

    /**
     * @param array<string,mixed> $ev
     * @return array<string,mixed>
     */
    public static function item(string $event, array $ev): array
    {
        $ctx = self::context($ev);
        $clientId = (int)($ev['id_user'] ?? 0);
        // No-show and aftercare are known only when the visit is over, so they count from its end.
        $end = (int)($ev['dtend'] ?? 0);
        $after = in_array($event, ['calendar.noshow', 'calendar.aftercare'], true) && $end > 0;
        return [
            'event' => $event,
            'entity' => 'event',
            'entity_id' => (int)($ev['id'] ?? 0),
            'client_id' => $clientId,
            'anchor_ts' => $after ? $end : (int)($ev['dtstart'] ?? 0),
            'ctx' => $ctx,
            'subjects' => [
                'client' => ['client_id' => $clientId],
                'operator' => ['user_id' => (int)($ev['id_operator'] ?? 0)],
            ],
            'dedupe_suffix' => (string)(int)($ev['dtstart'] ?? 0),
        ];
    }

    /**
     * @param array<string,mixed> $ev
     * @return array<string,mixed>
     */
    public static function context(array $ev): array
    {
        $id = (int)($ev['id'] ?? 0);
        $dt = (int)($ev['dtstart'] ?? 0);
        $clientId = (int)($ev['id_user'] ?? 0);
        $clientName = trim((string)($ev['name'] ?? ''));
        $phone = preg_replace('/\D+/', '', (string)($ev['phone'] ?? '')) ?? '';
        if ($clientId > 0 && class_exists('ClientsRepository', false)) {
            $c = ClientsRepository::find($clientId);
            if ($c !== null) {
                if ($clientName === '') {
                    $clientName = trim((string)($c['name'] ?? ''));
                }
                if ($phone === '') {
                    $phone = preg_replace('/\D+/', '', (string)($c['tel'] ?? '')) ?? '';
                }
            }
        }
        $staffId = (int)($ev['id_operator'] ?? 0);
        $master = '';
        if ($staffId > 0 && class_exists('UsersRepository', false)) {
            $u = UsersRepository::find($staffId);
            $master = trim((string)($u['name'] ?? $u['login'] ?? ''));
        }
        $goods = [];
        $types = [];
        $cats = [];
        $lines = [];
        $typeNames = class_exists('ProcedureTypesRepository', false) ? ProcedureTypesRepository::names() : [];
        foreach ((array)($ev['items'] ?? []) as $it) {
            $gid = (int)($it['id_good'] ?? 0);
            if ($gid < 1) {
                continue;
            }
            $goods[] = $gid;
            $name = '';
            $tid = 0;
            $cat = 0;
            if (class_exists('ProductsRepository', false)) {
                $p = ProductsRepository::find($gid);
                if ($p !== null) {
                    $name = trim((string)($p['name'] ?? ''));
                    $tid = (int)($p['type_id'] ?? 0);
                    $cat = (int)($p['category'] ?? 0);
                }
            }
            if ($tid > 0) {
                $types[] = $tid;
            }
            if ($cat > 0) {
                $cats[] = $cat;
            }
            $lines[] = ['name' => $name !== '' ? $name : ('#' . $gid), 'type_name' => (string)($typeNames[$tid] ?? '')];
        }
        $services = class_exists('NotifyVisitCompose', false)
            ? NotifyVisitCompose::formatServices($lines)
            : implode(', ', array_column($lines, 'name'));
        $lead = $dt > 0 ? round(($dt - time()) / 3600, 2) : 0.0;
        $poll = self::pollUrl($id);
        return [
            'event_id' => $id,
            'client_name' => $clientName !== '' ? $clientName : '—',
            'phone' => $phone !== '' ? $phone : '—',
            'services' => $services !== '' ? $services : '—',
            'when' => $dt > 0 ? date('d.m.Y H:i', $dt) : '—',
            'master' => $master !== '' ? $master : '—',
            'goods' => array_values(array_unique($goods)),
            'procedure_type' => array_values(array_unique($types)),
            'product_category' => array_values(array_unique($cats)),
            'operator_id' => $staffId,
            'weekday' => $dt > 0 ? (int)date('N', $dt) : 0,
            'id_branch' => (int)($ev['id_branch'] ?? 0),
            'lead_hours' => $lead,
            'dtstart' => $dt,
            'client_confirm' => (string)($ev['client_confirm'] ?? ''),
            'poll_url' => $poll,
        ];
    }

    /** @return list<array<string,mixed>> */
    private static function scanEvents(int $from, int $to): array
    {
        if (!Database::tableExists('base_events')) {
            return [];
        }
        $sql = 'SELECT ID FROM base_events WHERE DTSTART >= ? AND DTSTART <= ? AND IFNULL(IS_BLOCK,0) = 0 AND ENABLED = 1';
        if (class_exists('CalendarMeetings', false)) {
            $sql .= CalendarMeetings::visitOnlySql();
        }
        $sql .= ' ORDER BY DTSTART ASC LIMIT 5000';
        $st = Database::pdo()->prepare($sql);
        $st->execute([$from, $to]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $ev = EventsRepository::find((int)$row['ID']);
            if ($ev !== null) {
                $out[] = $ev;
            }
        }
        return $out;
    }

    /** @param array<string,mixed> $ev */
    private static function isOver(array $ev): bool
    {
        $end = (int)($ev['dtend'] ?? 0);
        return $end > 0 && $end <= time();
    }

    private static function pollUrl(int $eventId): string
    {
        if ($eventId < 1 || !ModuleManager::isEnabled('poll_invites') || !Database::tableExists('base_poll_invites')) {
            return '';
        }
        $st = Database::pdo()->prepare(
            'SELECT CODE FROM base_poll_invites WHERE ID_EVENT = ? AND CODE <> \'\' ORDER BY ID DESC LIMIT 1'
        );
        $st->execute([$eventId]);
        $code = trim((string)$st->fetchColumn());
        if ($code === '') {
            return '';
        }
        if (class_exists('PollPublic', false)) {
            return PollPublic::url($code);
        }
        return '/q/' . rawurlencode($code);
    }

    /**
     * Visits that got a procedure. One query for the whole list: the link column has no index.
     *
     * @param list<int> $eventIds
     * @return array<int,true>
     */
    private static function withProcedure(array $eventIds): array
    {
        $eventIds = array_values(array_filter($eventIds));
        if ($eventIds === [] || !Database::tableExists('base_procedures')) {
            return [];
        }
        $st = Database::pdo()->prepare(
            'SELECT DISTINCT ID_EVENT_PARENT FROM base_procedures WHERE ENABLED = 1 AND ID_EVENT_PARENT IN ('
            . implode(',', array_fill(0, count($eventIds), '?')) . ')'
        );
        $st->execute($eventIds);
        return array_fill_keys(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []), true);
    }
}
