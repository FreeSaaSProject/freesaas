<?php
declare(strict_types=1);

/** POST /bi/chart — one quick chart, JSON only. Nothing is stored. */

$in = $_POST;
$raw = request_raw_body();
if ($raw !== '') {
    $decoded = json_decode($raw, true);
    if (is_array($decoded)) {
        $in = $decoded + $in;
    }
}
foreach (['labels', 'series', 'where'] as $k) {
    // Some models send nested arguments as a JSON string.
    if (isset($in[$k]) && is_string($in[$k])) {
        $in[$k] = json_decode($in[$k], true);
    }
}

// Datasets have no per-row access rules, so reading them stays with report managers.
if (trim((string)($in['dataset'] ?? '')) !== '' && !Auth::can('bi.manage')) {
    AgentHttp::error(t('bi.share.forbidden'), 403);
}

try {
    $chart = BiChart::build($in);
} catch (InvalidArgumentException $e) {
    AgentHttp::error($e->getMessage(), 422);
}

$out = ['ok' => true] + $chart['data'];
if ($chart['section'] !== []) {
    $out['ui_block'] = [
        'kind' => BiChart::BLOCK,
        'data' => $chart['section'],
        'args' => array_intersect_key($in, array_flip(['title', 'chart_type', 'dataset', 'x', 'value', 'agg', 'split', 'where', 'date_from', 'date_to', 'limit', 'units', 'stacked', 'horizontal', 'labels', 'series', 'source', 'source_url'])),
    ];
}
AgentHttp::emit($out);
