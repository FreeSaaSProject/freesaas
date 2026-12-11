<?php
declare(strict_types=1);

$branchId = max(0, (int)($_GET['branch_id'] ?? 0));
$csv = YandexYmlExporter::buildCsv($branchId);
YandexMapsRepository::log('export_csv', true, 'Exported CSV for branch #' . $branchId);

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="yandex-maps-price-' . date('Ymd') . '.csv"');
echo $csv;
exit;
