<?php
declare(strict_types=1);

/**
 * POST /configurator/request — the site form: contact + chosen configuration.
 * Becomes an `intake` request (source `configurator`) → client + lead; the configuration
 * lands on the lead through `intake.request.accepted`.
 */
if (!ConfiguratorHosts::currentEnabled()) {
    AgentHttp::error('not_found', 404);

    return;
}
if (ConfiguratorHosts::handoffUrl() !== '') {
    AgentHttp::error(t('configurator.err.handoff'), 409);

    return;
}
if (!ConfiguratorApi::canRequest()) {
    AgentHttp::error(t('configurator.widget.no_request'), 503);

    return;
}
if (!ConfiguratorThrottle::allow(Auth::requestIp())) {
    AgentHttp::error(t('configurator.err.too_many'), 429);

    return;
}

$in = ConfiguratorApi::input();
// Honeypot: a filled hidden field is a bot; answer as if all went well.
if (trim((string)($in['website'] ?? '')) !== '') {
    AgentHttp::emit(['ok' => true]);

    return;
}
if (empty($in['consent'])) {
    AgentHttp::error(t('configurator.widget.err_consent'), 422);

    return;
}

$form = ConfiguratorHosts::formOptions();
$catalog = ConfiguratorCatalog::current();
$items = ConfiguratorEngine::cleanItems($catalog, $in['items'] ?? []);
$industry = ConfiguratorIndustries::clean((string)($in['industry'] ?? ''));
$name = trim((string)($in['name'] ?? ''));

try {
    $source = IntakeSourcesRepository::findByCode('configurator');
    if ($source === null) {
        $created = IntakeSourcesRepository::create(['code' => 'configurator', 'name' => t('configurator.intake.source')]);
        $source = IntakeSourcesRepository::find((int)$created['id']);
    }
} catch (Throwable $e) {
    $source = IntakeSourcesRepository::findByCode('configurator');
}
if ($source === null || (int)($source['enabled'] ?? 0) !== 1) {
    AgentHttp::error(t('configurator.widget.no_request'), 503);

    return;
}

$res = IntakeProcessor::accept($source, [
    'name' => $name,
    'phone' => trim((string)($in['phone'] ?? '')),
    'email' => trim((string)($in['email'] ?? '')),
    'comment' => trim((string)($in['comment'] ?? '')),
    'title' => t('configurator.intake.title', ['who' => $name !== '' ? $name : t('configurator.intake.anon')]),
    'source' => 'configurator',
    'page' => (string)($_SERVER['HTTP_REFERER'] ?? ''),
    'utm' => is_array($in['utm'] ?? null) ? $in['utm'] : [],
    // What the visitor agreed to; the site pack keeps its own register from here.
    'consent' => true,
    'consent_marketing' => $form['marketing'] !== null && !empty($in['consent_marketing']),
    'configurator' => [
        'industry' => $industry,
        'items' => $items,
        'other' => (string)($in['other'] ?? ''),
        'from' => ConfiguratorScope::normalize(['from' => (string)($in['from'] ?? '')])['from'],
    ],
]);

if (!$res['ok']) {
    AgentHttp::error(
        $res['status'] === 422 ? $res['error'] : t('configurator.widget.err_send'),
        $res['status'] === 422 ? 422 : 500
    );

    return;
}

// No ids back to an anonymous visitor.
AgentHttp::emit(['ok' => true]);
