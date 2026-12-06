<?php
declare(strict_types=1);

/**
 * Bank settlement CSV (Дата проводки;…;Направление;Сумма…) → normalized txs.
 */
final class BankCsvStatementParser
{
    public static function sniff(string $raw): bool
    {
        $raw = self::stripBom($raw);
        if (trim($raw) === '') {
            return false;
        }
        $head = mb_substr($raw, 0, 800);
        return mb_stripos($head, 'Дата проводки') !== false
            && mb_stripos($head, 'Направление') !== false
            && mb_stripos($head, 'Сумма операции') !== false;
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
    public static function parse(string $csv): array
    {
        $csv = self::stripBom($csv);
        if (trim($csv) === '') {
            throw new InvalidArgumentException(t('banks.import.err.empty'));
        }
        if (!self::sniff($csv)) {
            throw new InvalidArgumentException(t('banks.import.err.format'));
        }

        $lines = preg_split('/\R/u', $csv) ?: [];
        $headerIdx = -1;
        $colMap = [];
        foreach ($lines as $i => $line) {
            $line = trim((string)$line);
            if ($line === '') {
                continue;
            }
            $cells = self::csvRow($line);
            $joined = self::normHeader(implode(';', $cells));
            if (mb_strpos($joined, 'датапроводки') !== false
                && mb_strpos($joined, 'направление') !== false
            ) {
                $headerIdx = $i;
                $colMap = self::mapColumns($cells);
                break;
            }
        }
        if ($headerIdx < 0 || $colMap === [] || !isset($colMap['direction'], $colMap['amount'])) {
            throw new InvalidArgumentException(t('banks.import.err.format'));
        }

        $ourAccount = '';
        $closingBalance = null;
        $openingBalance = null;
        $periodFrom = '';
        $periodTo = '';
        $txs = [];

        for ($i = $headerIdx + 1, $n = count($lines); $i < $n; $i++) {
            $line = trim((string)$lines[$i]);
            if ($line === '') {
                continue;
            }
            $cells = self::csvRow($line);
            $tx = self::normalizeRow($cells, $colMap);
            if ($tx === null) {
                continue;
            }
            $txs[] = $tx;
            if ($ourAccount === '') {
                $dir = (int)$tx['direction'];
                if ($dir < 0) {
                    $ourAccount = preg_replace('/\D+/', '', (string)($cells[$colMap['payer_acct'] ?? -1] ?? '')) ?? '';
                } else {
                    $ourAccount = preg_replace('/\D+/', '', (string)($cells[$colMap['payee_acct'] ?? -1] ?? '')) ?? '';
                }
            }
            if ($openingBalance === null && isset($colMap['bal_in'])) {
                $openingBalance = self::parseMoney((string)($cells[$colMap['bal_in']] ?? ''));
            }
            if (isset($colMap['bal_out'])) {
                $closingBalance = self::parseMoney((string)($cells[$colMap['bal_out']] ?? ''));
            }
            $d = date('d.m.Y', (int)$tx['dt']);
            if ($periodFrom === '' || strcmp($d, $periodFrom) < 0) {
                $periodFrom = $d;
            }
            if ($periodTo === '' || strcmp($d, $periodTo) > 0) {
                $periodTo = $d;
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
     * @param list<string> $cells
     * @return array<string,int>
     */
    private static function mapColumns(array $cells): array
    {
        $map = [];
        foreach ($cells as $idx => $label) {
            $h = self::normHeader((string)$label);
            if ($h === 'датапроводки' || $h === 'датадокумента') {
                if (!isset($map['date'])) {
                    $map['date'] = $idx;
                }
                if ($h === 'датапроводки') {
                    $map['date'] = $idx;
                }
            } elseif ($h === 'номедокумента' || $h === 'номердокумента') {
                $map['number'] = $idx;
            } elseif ($h === 'направление') {
                $map['direction'] = $idx;
            } elseif ($h === 'суммаоперации' || $h === 'суммаоперацииврублях') {
                if (!isset($map['amount'])) {
                    $map['amount'] = $idx;
                }
                if ($h === 'суммаоперацииврублях') {
                    $map['amount'] = $idx;
                }
            } elseif ($h === 'входящийостаток') {
                $map['bal_in'] = $idx;
            } elseif ($h === 'исходящийостаток') {
                $map['bal_out'] = $idx;
            } elseif ($h === 'назначениеплатежа') {
                $map['purpose'] = $idx;
            } elseif ($h === 'наименованиеплательщика') {
                $map['payer_name'] = $idx;
            } elseif ($h === 'счетплательщика') {
                $map['payer_acct'] = $idx;
            } elseif ($h === 'иннплательщика') {
                $map['payer_inn'] = $idx;
            } elseif ($h === 'наименованиеполучателя') {
                $map['payee_name'] = $idx;
            } elseif ($h === 'счетполучателя') {
                $map['payee_acct'] = $idx;
            } elseif ($h === 'иннполучателя') {
                $map['payee_inn'] = $idx;
            }
        }
        return $map;
    }

    /**
     * @param list<string|null> $cells
     * @param array<string,int> $colMap
     * @return array{external_id:string,direction:int,amount:float,dt:int,purpose:string,counterparty_name:string,counterparty_inn:string,counterparty_account:string,raw:array}|null
     */
    private static function normalizeRow(array $cells, array $colMap): ?array
    {
        $dirRaw = mb_strtolower(trim((string)($cells[$colMap['direction']] ?? '')));
        if ($dirRaw === '') {
            return null;
        }
        $direction = 0;
        if (mb_strpos($dirRaw, 'исход') !== false) {
            $direction = -1;
        } elseif (mb_strpos($dirRaw, 'вход') !== false) {
            $direction = 1;
        } else {
            return null;
        }
        $amount = self::parseMoney((string)($cells[$colMap['amount']] ?? ''));
        if ($amount <= 0) {
            return null;
        }
        $dt = self::parseDate((string)($cells[$colMap['date'] ?? -1] ?? ''));
        if ($dt <= 0) {
            $dt = time();
        }
        $purpose = trim((string)($cells[$colMap['purpose'] ?? -1] ?? ''));
        $number = trim((string)($cells[$colMap['number'] ?? -1] ?? ''));

        if ($direction < 0) {
            $cpName = trim((string)($cells[$colMap['payee_name'] ?? -1] ?? ''));
            $cpInn = preg_replace('/\D+/', '', (string)($cells[$colMap['payee_inn'] ?? -1] ?? '')) ?? '';
            $cpAcct = preg_replace('/\D+/', '', (string)($cells[$colMap['payee_acct'] ?? -1] ?? '')) ?? '';
        } else {
            $cpName = trim((string)($cells[$colMap['payer_name'] ?? -1] ?? ''));
            $cpInn = preg_replace('/\D+/', '', (string)($cells[$colMap['payer_inn'] ?? -1] ?? '')) ?? '';
            $cpAcct = preg_replace('/\D+/', '', (string)($cells[$colMap['payer_acct'] ?? -1] ?? '')) ?? '';
        }

        $fpPurpose = ($number !== '' ? ('#' . $number . '|') : '') . $purpose . '|' . $cpAcct;
        $parts = [
            'direction' => $direction,
            'amount' => round($amount, 2),
            'dt' => $dt,
            'purpose' => $fpPurpose,
            'counterparty_inn' => $cpInn,
            'counterparty_name' => $cpName,
        ];

        return [
            'external_id' => 'tch:' . BankTxMapRepository::fingerprint($parts),
            'direction' => $direction,
            'amount' => round($amount, 2),
            'dt' => $dt,
            'purpose' => $purpose,
            'counterparty_name' => $cpName,
            'counterparty_inn' => $cpInn,
            'counterparty_account' => $cpAcct,
            'raw' => ['cells' => $cells, 'number' => $number],
        ];
    }

    private static function parseMoney(string $raw): float
    {
        $s = trim(str_replace(["\xC2\xA0", ' ', "'"], '', $raw));
        if ($s === '') {
            return 0.0;
        }
        $s = str_replace(',', '.', $s);
        return is_numeric($s) ? abs((float)$s) : 0.0;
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

    private static function normHeader(string $s): string
    {
        $s = mb_strtolower(trim($s));
        return str_replace(["\xC2\xA0", ' ', '"', "'", '.'], '', $s);
    }

    private static function stripBom(string $s): string
    {
        if (strncmp($s, "\xEF\xBB\xBF", 3) === 0) {
            return substr($s, 3);
        }
        return $s;
    }

    /** @return list<string|null> */
    private static function csvRow(string $line): array
    {
        return str_getcsv($line, ';', '"', '');
    }
}
