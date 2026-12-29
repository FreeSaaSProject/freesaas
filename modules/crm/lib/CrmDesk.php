<?php
declare(strict_types=1);

/**
 * Opt-in sales-desk feature flags (cfg/modules/crm.ini).
 * When desk_enabled=0, nested desk flags read as off — spa/retail stays slim.
 * Independent flags: deal_products, robots, contact_center.
 * Documents on the deal card come from the docs module (EventBus), not a CRM placeholder.
 * default_view (list|kanban) applies whenever /crm/deals has no view= query.
 */
final class CrmDesk
{
    /** Desk-dependent keys (require desk_enabled). */
    public const DESK_KEYS = [
        'activities',
        'utm_filters',
        'channel_strip',
        'inline_create',
        'bulk_assign',
    ];

    /** Flags independent of desk_enabled. */
    public const INDEPENDENT_KEYS = [
        'deal_products',
        'robots',
        'contact_center',
    ];

    public static function enabled(): bool
    {
        return self::flag('desk_enabled', false);
    }

    public static function activities(): bool
    {
        return self::enabled() && self::flag('activities', false);
    }

    public static function utmFilters(): bool
    {
        return self::enabled() && self::flag('utm_filters', false);
    }

    public static function channelStrip(): bool
    {
        return self::enabled() && self::flag('channel_strip', false);
    }

    public static function inlineCreate(): bool
    {
        return self::enabled() && self::flag('inline_create', false);
    }

    public static function bulkAssign(): bool
    {
        return self::enabled() && self::flag('bulk_assign', false);
    }

    public static function dealProducts(): bool
    {
        return self::flag('deal_products', false);
    }

    public static function robots(): bool
    {
        return self::flag('robots', false);
    }

    public static function contactCenter(): bool
    {
        return self::flag('contact_center', false);
    }

    /** Default /crm/deals layout when view= is omitted: list|kanban. */
    public static function defaultView(): string
    {
        $raw = strtolower(trim((string)Config::get('crm', 'default_view', 'list')));

        return $raw === 'kanban' ? 'kanban' : 'list';
    }

    public static function setDefaultView(string $view): void
    {
        $v = strtolower(trim($view)) === 'kanban' ? 'kanban' : 'list';
        Config::set('crm', 'default_view', $v);
    }

    public static function kanbanHideEmpty(): bool
    {
        return self::flag('kanban_hide_empty', false);
    }

    public static function setKanbanHideEmpty(bool $on): void
    {
        Config::set('crm', 'kanban_hide_empty', $on ? '1' : '0');
    }

    /** @return list<int> */
    public static function kanbanHideStageIds(): array
    {
        return CrmUi::parseIdList(Config::get('crm', 'kanban_hide_stages', ''));
    }

    /** @param list<int>|mixed $ids */
    public static function setKanbanHideStageIds($ids): void
    {
        $clean = self::existingEnabledStageIds(CrmUi::parseIdList($ids));
        Config::set('crm', 'kanban_hide_stages', $clean === [] ? '' : implode(',', $clean));
    }

    /** @return list<int> stages excluded from the «no activities» counter, filter and badge */
    public static function noActSkipStageIds(): array
    {
        return CrmUi::parseIdList(Config::get('crm', 'no_act_skip_stages', ''));
    }

    public static function skipNoActForStage(int $stageId): bool
    {
        return $stageId > 0 && in_array($stageId, self::noActSkipStageIds(), true);
    }

    /** @param list<int>|mixed $ids */
    public static function setNoActSkipStageIds($ids): void
    {
        $clean = self::existingEnabledStageIds(CrmUi::parseIdList($ids));
        Config::set('crm', 'no_act_skip_stages', $clean === [] ? '' : implode(',', $clean));
    }

    public static function setFlag(string $key, bool $on): void
    {
        $allowed = array_merge(['desk_enabled'], self::DESK_KEYS, self::INDEPENDENT_KEYS);
        if (!in_array($key, $allowed, true)) {
            throw new InvalidArgumentException('Invalid CRM desk flag');
        }
        Config::set('crm', $key, $on ? '1' : '0');
    }

    /**
     * Snapshot for settings UI / agent.
     *
     * @return array{flags: array<string,bool>, default_view: string, kanban_hide_empty: bool, kanban_hide_stages: list<int>, no_act_skip_stages: list<int>}
     */
    public static function settingsSnapshot(): array
    {
        return [
            'flags' => self::allFlags(),
            'default_view' => self::defaultView(),
            'kanban_hide_empty' => self::kanbanHideEmpty(),
            'kanban_hide_stages' => self::kanbanHideStageIds(),
            'no_act_skip_stages' => self::noActSkipStageIds(),
        ];
    }

    /**
     * @return array<string,bool>
     */
    public static function allFlags(): array
    {
        $out = ['desk_enabled' => self::enabled()];
        foreach (self::DESK_KEYS as $k) {
            $out[$k] = self::flag($k, false);
        }
        foreach (self::INDEPENDENT_KEYS as $k) {
            $out[$k] = self::flag($k, false);
        }

        return $out;
    }

    /**
     * Save from POST. Hidden crm_flags_form=1 marks intentional submit.
     *
     * @param array<string,mixed> $post
     */
    public static function saveFromPost(array $post): void
    {
        self::setFlag('desk_enabled', !empty($post['desk_enabled']));
        foreach (self::DESK_KEYS as $k) {
            self::setFlag($k, !empty($post[$k]));
        }
        foreach (self::INDEPENDENT_KEYS as $k) {
            self::setFlag($k, !empty($post[$k]));
        }
        self::setDefaultView((string)($post['default_view'] ?? 'list'));
        if (!empty($post['kanban_settings_form'])) {
            self::setKanbanHideEmpty(!empty($post['kanban_hide_empty']));
            $shown = CrmUi::parseIdList($post['show_stages'] ?? []);
            $hide = array_values(array_diff(self::enabledKanbanStageIds(), $shown));
            self::setKanbanHideStageIds($hide);
        } else {
            if (array_key_exists('kanban_hide_empty', $post)) {
                $raw = strtolower(trim((string)$post['kanban_hide_empty']));
                self::setKanbanHideEmpty(in_array($raw, ['1', 'true', 'yes', 'on'], true));
            }
            if (array_key_exists('kanban_hide_stages', $post)) {
                self::setKanbanHideStageIds($post['kanban_hide_stages']);
            }
        }
        if (!empty($post['no_act_settings_form'])) {
            self::setNoActSkipStageIds($post['no_act_skip_stages'] ?? []);
        } elseif (array_key_exists('no_act_skip_stages', $post)) {
            self::setNoActSkipStageIds($post['no_act_skip_stages']);
        }
    }

    /** @return list<int> enabled stages of every pipeline */
    public static function enabledKanbanStageIds(): array
    {
        $ids = [];
        if (!class_exists('CrmPipelinesRepository') || !CrmPipelinesRepository::tableReady()) {
            return [];
        }
        foreach (CrmPipelinesRepository::listPipelines(false) as $pipe) {
            foreach (CrmPipelinesRepository::listStages((int)$pipe['id'], true) as $stage) {
                $ids[] = (int)$stage['id'];
            }
        }

        return $ids;
    }

    /**
     * @param list<int> $ids
     * @return list<int>
     */
    private static function existingEnabledStageIds(array $ids): array
    {
        $allowed = array_fill_keys(self::enabledKanbanStageIds(), true);
        $out = [];
        foreach ($ids as $id) {
            if (isset($allowed[$id])) {
                $out[] = $id;
            }
        }

        return $out;
    }

    private static function flag(string $key, bool $default): bool
    {
        $raw = Config::get('crm', $key, $default ? '1' : '0');
        if ($raw === null || $raw === '') {
            return $default;
        }
        $v = strtolower(trim((string)$raw));

        return in_array($v, ['1', 'true', 'yes', 'on'], true);
    }
}
