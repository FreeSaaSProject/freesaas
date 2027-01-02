<?php
declare(strict_types=1);

/** JSON the widget script and agents read: catalog for a customer + the state of one deal. */
final class ConfiguratorApi
{
    /** Keys of `configurator.widget.*` shipped to the browser. */
    private const WIDGET_KEYS = [
        'step_industry', 'step_features', 'step_options', 'step_integrations', 'step_result',
        'industry_lede', 'industry_free', 'features_lede', 'options_lede', 'options_empty',
        'integrations_lede', 'integrations_empty', 'result_lede', 'result_empty',
        'back', 'next', 'included_by', 'auto', 'count', 'reset', 'reset_confirm', 'for_parent',
        'other_label', 'other_hint', 'name', 'phone', 'email', 'comment', 'optional',
        'send', 'save', 'sent_title', 'sent_text', 'saved', 'err_contact', 'err_consent', 'err_send',
        'no_request', 'handoff', 'handoff_lede', 'handoff_dropped',
    ];

    /**
     * @param array<string,mixed>|null $state stored configuration of a deal (client / manager mode)
     * @return array<string,mixed>
     */
    public static function widget(string $mode, ?array $state = null): array
    {
        $catalog = ConfiguratorCatalog::current();
        $items = ConfiguratorCatalog::publicItems($catalog);
        $areas = [];
        foreach (ConfiguratorManifest::AREAS as $id) {
            $areas[] = ['id' => $id, 'label' => t('configurator.area.' . $id)];
        }
        $groups = [];
        foreach (ConfiguratorManifest::GROUPS as $id) {
            $groups[] = ['id' => $id, 'label' => t('configurator.group.' . $id)];
        }
        $queues = [];
        foreach (ConfiguratorEngine::QUEUES as $id) {
            $queues[] = [
                'id' => $id,
                'label' => t('configurator.queue.' . $id),
                'short' => t('configurator.queue_short.' . $id),
            ];
        }
        $i18n = [];
        foreach (self::WIDGET_KEYS as $k) {
            $i18n[$k] = t('configurator.widget.' . $k);
        }

        // Only the site form asks for consent; the client link and the manager screen do not.
        $form = $mode === 'site' && ConfiguratorHosts::currentEnabled() ? ConfiguratorHosts::formOptions() : null;

        return [
            'ok' => true,
            'mode' => $mode,
            'items' => $items,
            'industries' => ConfiguratorIndustries::all(),
            'areas' => $areas,
            'groups' => $groups,
            'queues' => $queues,
            'i18n' => $i18n,
            'form' => $form,
            // A site that hands the scope to an integrator shows the button and takes no contacts.
            'handoff' => $mode === 'site' ? ConfiguratorHosts::handoffUrl() : '',
            // The staff preview on the admin host shows the steps but takes no requests.
            'can_request' => self::canRequest() && ConfiguratorHosts::currentEnabled() && ConfiguratorHosts::handoffUrl() === '',
            'csrf' => Csrf::token(),
            'state' => $state === null ? null : [
                'industry' => (string)$state['industry'],
                'items' => (object)$state['items'],
                'other' => (string)$state['other'],
                'origin' => (string)$state['origin'],
                'updated_at' => (int)$state['updated_at'],
            ],
        ];
    }

    /**
     * What an integrator (or an agent) needs about one deal.
     *
     * @return array<string,mixed>
     */
    public static function deal(int $dealId): array
    {
        $catalog = ConfiguratorCatalog::current();
        $state = ConfiguratorStore::get($dealId);
        $resolved = ConfiguratorEngine::resolve($catalog, $state['items'] ?? [], (string)($state['industry'] ?? ''));
        $titles = [];
        foreach ($resolved['items'] as $id => $_) {
            $titles[$id] = (string)$catalog['modules'][$id]['title'];
        }
        $open = [];
        foreach ($resolved['open']['options'] as $parent => $ids) {
            foreach ($ids as $id) {
                $open[] = ['id' => $id, 'title' => (string)$catalog['modules'][$id]['title'], 'of' => $parent];
            }
        }
        foreach ($resolved['open']['integrations'] as $id) {
            $open[] = ['id' => $id, 'title' => (string)$catalog['modules'][$id]['title'], 'of' => ''];
        }

        return [
            'deal_id' => $dealId,
            'configured' => $state !== null,
            'industry' => (string)($state['industry'] ?? ''),
            'origin' => (string)($state['origin'] ?? ''),
            'other' => (string)($state['other'] ?? ''),
            'updated_at' => (int)($state['updated_at'] ?? 0),
            'matrix' => $resolved['queues'],
            'titles' => $titles,
            'not_asked' => $open,
            'plan' => ConfiguratorPlan::build($catalog, $resolved),
            'link' => ConfiguratorLink::url($dealId),
        ];
    }

    public static function canRequest(): bool
    {
        return ModuleManager::isEnabled('intake')
            && class_exists('IntakeProcessor', false)
            && class_exists('IntakeSourcesRepository', false)
            && IntakeSourcesRepository::ready();
    }

    /** Decoded JSON body, or the form fields for a plain POST. @return array<string,mixed> */
    public static function input(): array
    {
        $ct = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? ''));
        if (strpos($ct, 'application/json') !== false && function_exists('request_raw_body')) {
            $raw = request_raw_body();
            if (strlen($raw) > 131072) {
                return [];
            }
            $data = json_decode($raw, true);

            return is_array($data) ? $data : [];
        }
        $post = is_array($_POST) ? $_POST : [];
        if (isset($post['items']) && is_string($post['items'])) {
            $items = json_decode($post['items'], true);
            $post['items'] = is_array($items) ? $items : [];
        }

        return $post;
    }
}
