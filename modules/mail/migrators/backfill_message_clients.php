<?php
declare(strict_types=1);

/**
 * Link existing IMAP messages to clients by FROM email (exact match only).
 *
 * @return array{ok:bool,scanned:int,linked:int,ambiguous:int,none:int,message:string}
 */
return static function (): array {
    if (!class_exists('MailMessagesRepository', false)) {
        return ['ok' => false, 'scanned' => 0, 'linked' => 0, 'ambiguous' => 0, 'none' => 0, 'message' => 'mail not loaded'];
    }
    $r = MailMessagesRepository::backfillClientIds(2000);
    $r['ok'] = true;
    $r['message'] = 'linked=' . (int)$r['linked'] . ' ambiguous=' . (int)$r['ambiguous'] . ' none=' . (int)$r['none'];
    return $r;
};
