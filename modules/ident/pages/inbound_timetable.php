<?php
declare(strict_types=1);

IdentInbound::assertKey();
$body = IdentInbound::readBody();
$normalized = IdentInbound::normalizeTimetable($body);
if ($normalized === null) {
    IdentInbound::fail(400, 'Doctors, Branches and Intervals are required');
}
IdentTimetableRepository::store($normalized);
IdentSyncStateRepository::mark('post_timetable', true, '', [
    'doctors' => count($normalized['Doctors']),
    'branches' => count($normalized['Branches']),
    'intervals' => count($normalized['Intervals']),
]);
http_response_code(200);
header('Content-Type: text/plain; charset=utf-8');
echo 'ok';
exit;
