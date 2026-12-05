<?php
declare(strict_types=1);

$id = (int)Router::param('id');
$ym = isset($_GET['ym']) && preg_match('/^\d{4}-\d{2}$/', (string)$_GET['ym'])
    ? (string)$_GET['ym']
    : date('Y-m');

$service = AbcdEngine::service($id, $ym);
if ($service === null) {
    if (AgentHttp::wantsJson()) {
        AgentHttp::error(t('abcd.service.not_found'), 404);
        return;
    }
    http_response_code(404);
    View::render('error', [
        'title' => t('abcd.service.not_found'),
        'message' => t('abcd.service.not_found'),
    ]);
    return;
}

if (AgentHttp::wantsJson()) {
    AgentHttp::emit(['ok' => true] + $service);
    return;
}

$ymTs = (int)strtotime($ym . '-01 12:00:00');
$base = '/abcd/services/' . $id . '?ym=';
View::render('service', [
    'title' => t('abcd.service.title') . ': ' . (string)$service['name'],
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('abcd.menu.matrix'), 'href' => '/abcd?ym=' . rawurlencode($ym)],
        ['label' => (string)$service['name'], 'current' => true],
    ]),
    'periodYm' => $ym,
    // Not `data`: View::capture extract(..., EXTR_SKIP) keeps the payload param named $data.
    'service' => $service,
    'urlPrev' => $base . date('Y-m', (int)strtotime('-1 month', $ymTs)),
    'urlNext' => $base . date('Y-m', (int)strtotime('+1 month', $ymTs)),
    'urlMatrix' => '/abcd?ym=' . rawurlencode($ym),
], 'layout', 'abcd');
