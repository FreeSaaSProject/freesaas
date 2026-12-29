<?php
declare(strict_types=1);

/**
 * GET|POST /configurator/deals/{id} — scope of a lead / deal for the manager:
 * the same widget to correct the picks, the queue matrix, the rollout plan and the
 * personal link for the client.
 */
$dealId = (int)(Router::param('id') ?? 0);
$wantsJson = AgentHttp::wantsJson();
$deal = class_exists('CrmDealsRepository', false) ? CrmDealsRepository::find($dealId) : null;

if ($deal === null || !Auth::can('crm.view') || !ConfiguratorStore::ready()) {
    if ($wantsJson) {
        AgentHttp::error(t('configurator.err.deal_not_found'), 404);

        return;
    }
    http_response_code(404);
    View::render('error', [
        'title' => t('core.common.not_found'),
        'message' => t('configurator.err.deal_not_found'),
    ]);

    return;
}

$message = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!Auth::can('configurator.edit')) {
        AgentHttp::error(t('configurator.err.forbidden'), 403);

        return;
    }
    $in = ConfiguratorApi::input();
    $action = (string)($in['action'] ?? 'save');
    try {
        if ($action === 'rotate_link') {
            ConfiguratorStore::rotate($dealId);
            $message = t('configurator.link.rotated');
        } elseif ($action === 'save') {
            $res = ConfiguratorStore::save($dealId, $in, ConfiguratorStore::ORIGIN_MANAGER, Auth::userId());
            ConfiguratorHooks::note($dealId, t('configurator.note.manager'), $res['changes'], Auth::userId());
            $message = t('core.common.saved');
        } else {
            throw new InvalidArgumentException('Unknown action: ' . $action);
        }
    } catch (Throwable $e) {
        AgentHttp::rethrowIfCapture($e);
        if ($wantsJson) {
            AgentHttp::error($e->getMessage(), 400);

            return;
        }
        $message = $e->getMessage();
    }
    if ($wantsJson) {
        AgentHttp::emit(['ok' => true, 'message' => $message] + ConfiguratorApi::deal($dealId));

        return;
    }
    redirect('/configurator/deals/' . $dealId);

    return;
}

$info = ConfiguratorApi::deal($dealId);
if ($wantsJson) {
    $state = ConfiguratorStore::get($dealId) ?? ConfiguratorStore::normalize(['origin' => ConfiguratorStore::ORIGIN_MANAGER]);
    AgentHttp::emit(ConfiguratorApi::widget('manager', $state) + $info);

    return;
}

$isLead = (string)($deal['pipeline_kind'] ?? '') === 'lead';
View::render('deal', [
    'title' => t('configurator.deal.title', ['title' => (string)$deal['title']]),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t($isLead ? 'configurator.deal.crumb_lead' : 'configurator.deal.crumb_deal', ['id' => $dealId]), 'href' => '/crm/deals/' . $dealId],
        ['label' => t('configurator.deal.crumb'), 'current' => true],
    ]),
    'deal' => $deal,
    'is_lead' => $isLead,
    'info' => $info,
    'can_edit' => Auth::can('configurator.edit'),
    'slot' => ConfiguratorWidget::slot(ConfiguratorWidget::managerAttrs($dealId)),
    'share' => ConfiguratorShare::forDeal($dealId, (string)$info['link']),
], 'layout', 'configurator');
