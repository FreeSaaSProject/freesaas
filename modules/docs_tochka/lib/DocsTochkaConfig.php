<?php
declare(strict_types=1);

/** cfg/modules/docs_tochka.ini helpers. */
final class DocsTochkaConfig
{
    public static function customerCode(): string
    {
        return trim((string)Config::get('docs_tochka', 'customer_code', ''));
    }

    public static function accountId(): string
    {
        return trim((string)Config::get('docs_tochka', 'account_id', ''));
    }

    public static function invoiceJwt(): string
    {
        return trim((string)Config::get('docs_tochka', 'invoice_jwt', ''));
    }

    public static function connectionId(): int
    {
        return max(0, (int)Config::get('docs_tochka', 'connection_id', '0'));
    }

    /** @param array<string,mixed> $values */
    public static function save(array $values): void
    {
        if (array_key_exists('customer_code', $values)) {
            Config::set('docs_tochka', 'customer_code', trim((string)$values['customer_code']));
        }
        if (array_key_exists('account_id', $values)) {
            Config::set('docs_tochka', 'account_id', trim((string)$values['account_id']));
        }
        if (array_key_exists('connection_id', $values)) {
            Config::set('docs_tochka', 'connection_id', (string)max(0, (int)$values['connection_id']));
        }
        if (!empty($values['invoice_jwt_clear'])) {
            Config::set('docs_tochka', 'invoice_jwt', '');
        } elseif (array_key_exists('invoice_jwt', $values)) {
            $jwt = trim((string)$values['invoice_jwt']);
            if ($jwt !== '') {
                Config::set('docs_tochka', 'invoice_jwt', $jwt);
            }
        }
    }

    /** @return array{customer_code:string,account_id:string,connection_id:int,invoice_jwt_set:bool} */
    public static function public(): array
    {
        return [
            'customer_code' => self::customerCode(),
            'account_id' => self::accountId(),
            'connection_id' => self::connectionId(),
            'invoice_jwt_set' => self::invoiceJwt() !== '',
        ];
    }
}
