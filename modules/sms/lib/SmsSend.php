<?php
declare(strict_types=1);

final class SmsSend
{
    /** @param array<string,mixed> $opts phone, text, client_id?, dtsend?, dedupe_key? */
    public static function enqueue(array $opts): int
    {
        return SmsSendsRepository::enqueue($opts);
    }
}
