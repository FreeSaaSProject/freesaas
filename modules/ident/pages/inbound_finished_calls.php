<?php
declare(strict_types=1);

IdentInbound::assertKey();
IdentInbound::queryTime('dateTimeFrom');
IdentInbound::queryTime('dateTimeTo');
IdentInbound::queryInt('limit', 0, 0, 5000);
IdentInbound::queryInt('offset', 0, 0, 1000000);
IdentInbound::emitJson([]);
