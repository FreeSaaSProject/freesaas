<?php
declare(strict_types=1);

$expectedToken = YandexMapsConfig::feedToken();
if ($expectedToken !== '') {
    $given = trim((string)($_GET['token'] ?? ''));
    if (!hash_equals($expectedToken, $given)) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Forbidden';
        exit;
    }
}

$branchId = max(0, (int)($_GET['branch_id'] ?? 0));
$xml = YandexYmlExporter::buildYml($branchId);
YandexMapsRepository::log('feed_yml', true, 'Generated YML for branch #' . $branchId);

header('Content-Type: application/xml; charset=utf-8');
echo $xml;
exit;
