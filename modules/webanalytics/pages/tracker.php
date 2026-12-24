<?php
declare(strict_types=1);

$path = base_path('modules/webanalytics/assets/js/tracker.js');
if (!is_file($path)) {
    http_response_code(404);
    exit;
}
header('Content-Type: application/javascript; charset=utf-8');
header('Cache-Control: public, max-age=3600');
header('X-Content-Type-Options: nosniff');
readfile($path);
exit;
