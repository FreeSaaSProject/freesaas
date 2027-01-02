<?php
declare(strict_types=1);

IdentInbound::assertKey();
$from = IdentInbound::queryTime('dateTimeFrom');
$to = IdentInbound::queryTime('dateTimeTo');
$limit = IdentInbound::queryInt('limit', 0, 0, 5000);
$offset = IdentInbound::queryInt('offset', 0, 0, 1000000);
IdentInbound::emitJson(IdentTickets::list($from, $to, $limit, $offset));
