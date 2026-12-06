<?php
declare(strict_types=1);

$id = (int)Router::param('id');
$ym = isset($_GET['ym']) && preg_match('/^\d{4}-\d{2}$/', (string)$_GET['ym'])
    ? (string)$_GET['ym']
    : date('Y-m');

$opts = [
    'mat_alloc' => (string)($_GET['mat_alloc'] ?? AbcdServiceCalc::MAT_ROLL12),
    'rate_mode' => (string)($_GET['rate_mode'] ?? 'avg'),
];
if (array_key_exists('fee_id', $_GET)) {
    $opts['fee_id'] = (int)$_GET['fee_id'];
}

$service = AbcdEngine::service($id, $ym, $opts);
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

$qs = static function (array $extra = []) use ($ym, $service): string {
    $q = [
        'ym' => $ym,
        'mat_alloc' => (string)($service['mat_alloc'] ?? AbcdServiceCalc::MAT_ROLL12),
        'fee_id' => (int)($service['fee_id'] ?? 0),
        'rate_mode' => (string)($service['rate_mode'] ?? 'avg'),
    ];
    foreach ($extra as $k => $v) {
        $q[$k] = $v;
    }
    return http_build_query($q);
};

$basePath = '/abcd/services/' . $id;
$ymTs = (int)strtotime($ym . '-01 12:00:00');
View::render('service', [
    'title' => t('abcd.service.title') . ': ' . (string)$service['name'],
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('abcd.menu.matrix'), 'href' => '/abcd?ym=' . rawurlencode($ym)],
        ['label' => (string)$service['name'], 'current' => true],
    ]),
    'periodYm' => $ym,
    'service' => $service,
    'urlPrev' => $basePath . '?' . $qs(['ym' => date('Y-m', (int)strtotime('-1 month', $ymTs))]),
    'urlNext' => $basePath . '?' . $qs(['ym' => date('Y-m', (int)strtotime('+1 month', $ymTs))]),
    'urlMatrix' => '/abcd?ym=' . rawurlencode($ym),
    'formAction' => $basePath,
], 'layout', 'abcd');
