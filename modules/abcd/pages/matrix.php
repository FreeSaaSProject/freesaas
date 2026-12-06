<?php
declare(strict_types=1);

$ym = isset($_GET['ym']) && preg_match('/^\d{4}-\d{2}$/', (string)$_GET['ym'])
    ? (string)$_GET['ym']
    : date('Y-m');

$pickId = (int)($_GET['service_id'] ?? 0);
if ($pickId > 0 && !AgentHttp::wantsJson()) {
    redirect('/abcd/services/' . $pickId . '?ym=' . rawurlencode($ym));
}

$matrix = AbcdEngine::matrix($ym);

if (AgentHttp::wantsJson()) {
    AgentHttp::emit([
        'ok' => true,
        'ym' => $matrix['ym'],
        'from' => $matrix['from'],
        'to' => $matrix['to'],
        'total_revenue' => $matrix['total_revenue'],
        'total_count' => $matrix['total_count'],
        'liquidity_cutoff' => $matrix['liquidity_cutoff'],
        'margin_cutoff' => $matrix['margin_cutoff'],
        'liquidity_threshold' => $matrix['liquidity_threshold'],
        'margin_threshold' => $matrix['margin_threshold'],
        'incomplete' => $matrix['incomplete'],
        'shared_materials_monthly' => $matrix['shared_materials_monthly'] ?? 0,
        'services' => $matrix['services'],
        'by_class' => $matrix['by_class'],
    ]);
    return;
}

$serviceOptions = class_exists('ProductsRepository', false)
    ? ProductsRepository::serviceNames()
    : [];

$ymTs = (int)strtotime($ym . '-01 12:00:00');
View::render('matrix', [
    'title' => t('abcd.matrix.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('abcd.menu.matrix'), 'current' => true],
    ]),
    'periodYm' => $ym,
    // Not `data`: View::capture extract(..., EXTR_SKIP) keeps the payload param named $data.
    'matrix' => $matrix,
    'serviceOptions' => $serviceOptions,
    'canManage' => Auth::can('abcd.manage') && Auth::capability('SUPERADMIN_ACCESS'),
    'urlPrev' => '/abcd?ym=' . date('Y-m', (int)strtotime('-1 month', $ymTs)),
    'urlNext' => '/abcd?ym=' . date('Y-m', (int)strtotime('+1 month', $ymTs)),
], 'layout', 'abcd');
