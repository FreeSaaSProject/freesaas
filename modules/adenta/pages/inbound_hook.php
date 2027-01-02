<?php
declare(strict_types=1);

AdentaInbound::assertKey();
$event = AdentaInbound::readEvent();
AdentaJournalRepository::applyEvent($event);
AdentaSyncStateRepository::mark('hook', true, '', [
    'journal' => (string)($event['journal'] ?? ''),
    'action' => (int)($event['action'] ?? 0),
    'id' => (string)($event['id'] ?? ''),
]);
AdentaInbound::ok();
