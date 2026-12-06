<?php
declare(strict_types=1);

/**
 * 1CClientBankExchange (.txt) → normalized bank txs.
 * Supports UTF-8 and Windows-1251 (Кодировка=Windows).
 */
final class Bank1cParser
{
    public static function sniff(string $raw): bool
    {
        $text = self::toUtf8($raw);
        return strncmp(ltrim($text), '1CClientBankExchange', 20) === 0
            || mb_stripos($text, '1CClientBankExchange') !== false;
    }

    /**
     * @return array{
     *   account_number:string,
     *   closing_balance:?float,
     *   opening_balance:?float,
     *   period_from:string,
     *   period_to:string,
     *   txs:list<array{external_id:string,direction:int,amount:float,dt:int,purpose:string,counterparty_name:string,counterparty_inn:string,counterparty_account:string,raw:array}>
     * }
     */
    public static function parse(string $raw): array
    {
        $text = self::toUtf8($raw);
        if (trim($text) === '') {
            throw new InvalidArgumentException(t('banks.import.err.empty'));
        }
        if (!self::sniff($text)) {
            throw new InvalidArgumentException(t('banks.import.err.format'));
        }

        $lines = preg_split('/\R/u', $text) ?: [];
        $ourAccount = '';
        $closingBalance = null;
        $openingBalance = null;
        $periodFrom = '';
        $periodTo = '';
        $inAccount = false;
        $inDoc = false;
        /** @var array<string,string> $doc */
        $doc = [];
        $txs = [];

        foreach ($lines as $line) {
            $line = rtrim((string)$line, "\r\n");
            if ($line === '') {
                continue;
            }
            if (strncmp($line, 'СекцияРасчСчет', 14) === 0) {
                $inAccount = true;
                continue;
            }
            if ($line === 'КонецРасчСчет') {
                $inAccount = false;
                continue;
            }
            if (strncmp($line, 'СекцияДокумент=', 15) === 0 || $line === 'СекцияДокумент') {
                $inDoc = true;
                $doc = ['__type' => substr($line, 15) ?: ''];
                continue;
            }
            if ($line === 'КонецДокумента') {
                if ($inDoc && $doc !== []) {
                    $tx = self::docToTx($doc, $ourAccount);
                    if ($tx !== null) {
                        $txs[] = $tx;
                    }
                }
                $inDoc = false;
                $doc = [];
                continue;
            }
            $eq = strpos($line, '=');
            if ($eq === false) {
                continue;
            }
            $key = substr($line, 0, $eq);
            $val = substr($line, $eq + 1);
            if ($inDoc) {
                $doc[$key] = $val;
                continue;
            }
            if ($inAccount) {
                if ($key === 'РасчСчет' && $ourAccount === '') {
                    $ourAccount = preg_replace('/\D+/', '', $val) ?? '';
                } elseif ($key === 'НачальныйОстаток') {
                    $openingBalance = self::parseMoney($val);
                } elseif ($key === 'КонечныйОстаток') {
                    $closingBalance = self::parseMoney($val);
                } elseif ($key === 'ДатаНачала' && $periodFrom === '') {
                    $periodFrom = trim($val);
                } elseif ($key === 'ДатаКонца' && $periodTo === '') {
                    $periodTo = trim($val);
                }
                continue;
            }
            // Header before sections
            if ($key === 'РасчСчет' && $ourAccount === '') {
                $ourAccount = preg_replace('/\D+/', '', $val) ?? '';
            } elseif ($key === 'ДатаНачала' && $periodFrom === '') {
                $periodFrom = trim($val);
            } elseif ($key === 'ДатаКонца' && $periodTo === '') {
                $periodTo = trim($val);
            }
        }

        if ($txs === []) {
            throw new InvalidArgumentException(t('banks.import.err.no_rows'));
        }

        return [
            'account_number' => $ourAccount,
            'closing_balance' => $closingBalance,
            'opening_balance' => $openingBalance,
            'period_from' => $periodFrom,
            'period_to' => $periodTo,
            'txs' => $txs,
        ];
    }

    /**
     * @param array<string,string> $doc
     * @return array{external_id:string,direction:int,amount:float,dt:int,purpose:string,counterparty_name:string,counterparty_inn:string,counterparty_account:string,raw:array}|null
     */
    private static function docToTx(array $doc, string $ourAccount): ?array
    {
        $amount = self::parseMoney((string)($doc['Сумма'] ?? ''));
        if ($amount <= 0) {
            return null;
        }
        $payer = preg_replace('/\D+/', '', (string)($doc['ПлательщикСчет'] ?? $doc['ПлательщикРасчСчет'] ?? '')) ?? '';
        $payee = preg_replace('/\D+/', '', (string)($doc['ПолучательСчет'] ?? $doc['ПолучательРасчСчет'] ?? '')) ?? '';
        $our = preg_replace('/\D+/', '', $ourAccount) ?? '';

        $direction = 0;
        if ($our !== '' && $payer === $our) {
            $direction = -1;
        } elseif ($our !== '' && $payee === $our) {
            $direction = 1;
        } elseif (trim((string)($doc['ДатаСписано'] ?? '')) !== '') {
            $direction = -1;
        } elseif (trim((string)($doc['ДатаПоступило'] ?? '')) !== '') {
            $direction = 1;
        } else {
            return null;
        }

        $dateRaw = $direction < 0
            ? trim((string)($doc['ДатаСписано'] ?? $doc['Дата'] ?? ''))
            : trim((string)($doc['ДатаПоступило'] ?? $doc['Дата'] ?? ''));
        $dt = self::parseDate($dateRaw);
        if ($dt <= 0) {
            $dt = self::parseDate(trim((string)($doc['Дата'] ?? '')));
        }
        if ($dt <= 0) {
            $dt = time();
        }

        if ($direction < 0) {
            $cpName = trim((string)($doc['Получатель1'] ?? $doc['Получатель'] ?? ''));
            $cpInn = preg_replace('/\D+/', '', (string)($doc['ПолучательИНН'] ?? '')) ?? '';
            $cpAcct = $payee;
        } else {
            $cpName = trim((string)($doc['Плательщик1'] ?? $doc['Плательщик'] ?? ''));
            $cpInn = preg_replace('/\D+/', '', (string)($doc['ПлательщикИНН'] ?? '')) ?? '';
            $cpAcct = $payer;
        }

        $purpose = trim((string)($doc['НазначениеПлатежа'] ?? ''));
        $number = trim((string)($doc['Номер'] ?? ''));
        // Include doc number in fingerprint purpose (map hash has no dedicated number field).
        $fpPurpose = ($number !== '' ? ('#' . $number . '|') : '') . $purpose . '|' . $cpAcct;
        $parts = [
            'direction' => $direction,
            'amount' => round($amount, 2),
            'dt' => $dt,
            'purpose' => $fpPurpose,
            'counterparty_inn' => $cpInn,
            'counterparty_name' => $cpName,
        ];
        $externalId = '1c:' . BankTxMapRepository::fingerprint($parts);

        return [
            'external_id' => $externalId,
            'direction' => $direction,
            'amount' => round($amount, 2),
            'dt' => $dt,
            'purpose' => $purpose,
            'counterparty_name' => $cpName,
            'counterparty_inn' => $cpInn,
            'counterparty_account' => $cpAcct,
            'raw' => $doc,
        ];
    }

    private static function toUtf8(string $raw): string
    {
        if (strncmp($raw, "\xEF\xBB\xBF", 3) === 0) {
            $raw = substr($raw, 3);
        }
        // Already UTF-8 with recognizable 1C section markers.
        if (strpos($raw, 'СекцияДокумент') !== false || strpos($raw, 'КонецДокумента') !== false) {
            return $raw;
        }
        if (function_exists('iconv')) {
            $converted = @iconv('CP1251', 'UTF-8//IGNORE', $raw);
            if (is_string($converted) && $converted !== ''
                && (strpos($converted, 'СекцияДокумент') !== false
                    || strpos($converted, '1CClientBankExchange') !== false)
            ) {
                return $converted;
            }
        }
        if (function_exists('mb_convert_encoding')) {
            $converted = @mb_convert_encoding($raw, 'UTF-8', 'Windows-1251');
            if (is_string($converted) && $converted !== ''
                && strpos($converted, 'СекцияДокумент') !== false
            ) {
                return $converted;
            }
        }
        return $raw;
    }

    private static function parseMoney(string $raw): float
    {
        $s = trim(str_replace(["\xC2\xA0", ' ', "'"], '', $raw));
        if ($s === '') {
            return 0.0;
        }
        $s = str_replace(',', '.', $s);
        return is_numeric($s) ? (float)$s : 0.0;
    }

    private static function parseDate(string $raw): int
    {
        $raw = trim($raw);
        if ($raw === '') {
            return 0;
        }
        if (preg_match('/^(\d{2})\.(\d{2})\.(\d{4})$/', $raw, $m)) {
            $ts = strtotime(sprintf('%04d-%02d-%02d 12:00:00', (int)$m[3], (int)$m[2], (int)$m[1]));
            return $ts !== false ? $ts : 0;
        }
        return 0;
    }
}
