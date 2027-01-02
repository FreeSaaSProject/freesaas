<?php
declare(strict_types=1);

/** EventBus subscribers of the configurator (registered in bootstrap.php). */
final class ConfiguratorHooks
{
    /**
     * `core.module.validate` — check the `configurator` block of any module.
     *
     * @param mixed $payload
     * @return mixed
     */
    public static function onModuleValidate($payload)
    {
        if (!is_array($payload) || !is_array($payload['manifest'] ?? null)) {
            return $payload;
        }
        $roleOf = static function (string $id): string {
            $meta = ModuleManager::get($id);

            return is_array($meta) ? (string)($meta['configurator']['role'] ?? '') : '';
        };
        foreach (ConfiguratorManifest::validate($payload['manifest'], $roleOf, ConfiguratorIndustries::ids()) as $e) {
            $payload['errors'][] = $e;
        }

        return $payload;
    }

    /**
     * `intake.request.accepted` — a request that carries a configuration leaves it on the lead.
     * Works for the site widget and for any outside form posting to an intake source.
     *
     * @param mixed $payload
     * @return mixed
     */
    public static function onIntakeAccepted($payload)
    {
        $dealId = is_array($payload) ? (int)($payload['deal_id'] ?? 0) : 0;
        $cfg = is_array($payload) && is_array($payload['payload']['configurator'] ?? null) ? $payload['payload']['configurator'] : null;
        if ($dealId < 1 || $cfg === null) {
            return $payload;
        }
        try {
            $res = ConfiguratorStore::save($dealId, $cfg, ConfiguratorStore::ORIGIN_SITE);
            $from = ConfiguratorScope::normalize(['from' => (string)($cfg['from'] ?? '')])['from'];
            $head = $from !== '' ? t('configurator.note.site_from', ['host' => $from]) : t('configurator.note.site');
            self::note($dealId, $head, $res['changes'], 0);
        } catch (Throwable $e) {
            error_log('configurator: lead configuration not saved: ' . $e->getMessage());
        }

        return $payload;
    }

    /**
     * `crm.deal.sections` — the scope panel on the lead / deal card.
     *
     * @param mixed $payload
     * @return mixed
     */
    public static function onDealSections($payload)
    {
        $dealId = is_array($payload) ? (int)($payload['deal_id'] ?? 0) : 0;
        if ($dealId < 1 || !Auth::can('configurator.view') || !ConfiguratorStore::ready()) {
            return $payload;
        }
        $scope = ConfiguratorApi::deal($dealId);
        unset($scope['deal_id']);
        $json = is_array($payload['json'] ?? null) ? $payload['json'] : [];
        $json['configurator'] = $scope;
        $payload['json'] = $json;
        if (AgentHttp::wantsJson()) {
            return $payload;
        }
        $data = ConfiguratorStore::get($dealId);
        $catalog = ConfiguratorCatalog::current();
        $resolved = $data !== null ? ConfiguratorEngine::resolve($catalog, $data['items'], $data['industry']) : null;
        $plan = $resolved !== null ? ConfiguratorPlan::build($catalog, $resolved) : null;
        $link = (string)$scope['link'];
        $share = ConfiguratorShare::forDeal($dealId, $link);
        $isLead = (string)($payload['deal']['pipeline_kind'] ?? '') === 'lead';
        ob_start();
        require dirname(__DIR__) . '/views/_deal_panel.php';
        $payload['html'] = (string)($payload['html'] ?? '') . (string)ob_get_clean();

        return $payload;
    }

    /**
     * `sites.host_edit.sections` — the widget switch of a storefront host.
     *
     * @param mixed $payload
     * @return mixed
     */
    public static function onHostEditSections($payload)
    {
        if (!is_array($payload) || !empty($payload['is_new']) || !ConfiguratorSchema::hostReady()) {
            return $payload;
        }
        $hostId = (int)($payload['row']['id'] ?? 0);
        $on = ConfiguratorHosts::flag($hostId);
        $canEdit = !empty($payload['can_edit']);
        ob_start();
        require dirname(__DIR__) . '/views/_host_edit.php';
        $payload['html'] = (string)($payload['html'] ?? '') . (string)ob_get_clean();
        $fields = is_array($payload['fields'] ?? null) ? $payload['fields'] : [];
        $fields['configurator'] = ['type' => 'bool', 'value' => $on, 'label' => t('configurator.host.field')];
        $payload['fields'] = $fields;

        return $payload;
    }

    /**
     * `sites.host_edit.save` — the hosts repository keeps a fixed column list, so the flag is
     * written here (existing hosts only; a new host gets it on the next save).
     *
     * @param mixed $payload
     * @return mixed
     */
    public static function onHostEditSave($payload)
    {
        $hostId = is_array($payload) ? (int)($payload['id'] ?? 0) : 0;
        if ($hostId < 1 || !empty($payload['is_new'])) {
            return $payload;
        }
        $post = is_array($payload['post'] ?? null) ? $payload['post'] : [];
        // JSON callers that do not mention the field leave it as is.
        if (AgentHttp::wantsJson() && !array_key_exists('configurator', $post)) {
            return $payload;
        }
        ConfiguratorHosts::set($hostId, !empty($post['configurator']));

        return $payload;
    }

    /** @param list<string> $changes */
    public static function note(int $dealId, string $head, array $changes, int $userId): void
    {
        if ($changes === [] || !class_exists('CrmNotesRepository', false) || !CrmNotesRepository::tableReady()) {
            return;
        }
        $body = $head . "\n" . implode("\n", array_slice($changes, 0, 60));
        try {
            CrmNotesRepository::create('deal', $dealId, $body, $userId);
        } catch (Throwable $e) {
            error_log('configurator: note not added: ' . $e->getMessage());
        }
    }
}
