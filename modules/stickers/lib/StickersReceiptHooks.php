<?php
declare(strict_types=1);

/**
 * A receipt drafted by the assistant (also from a photo of an invoice): what the person sees before Confirm and what stops
 * a wrong draft. Nothing is guessed: goods that are not found, broken pieces and a total that does not match the paper
 * return the draft to the model; a receipt that looks already entered is shown to the person as a warning.
 */
final class StickersReceiptHooks
{
    private const OP = 'stickers.receipts.create';
    /** The same supplier and the same total within this many days look like the same invoice. */
    private const SAME_DAYS = 30;
    /** An invoice number is looked for this far back. */
    private const NUMBER_DAYS = 400;

    /** `assistant.write.preview` @param array<string,mixed> $payload @return array<string,mixed> */
    public static function onPreview(array $payload): array
    {
        $args = is_array($payload['args'] ?? null) ? $payload['args'] : [];
        $lines = is_array($payload['lines'] ?? null) ? $payload['lines'] : [];
        $stockId = (int)($args['id_stock'] ?? 0);
        if ($stockId < 1 && class_exists('StocksRepository', false)) {
            $stockId = (int)(StocksRepository::defaultForStaff() ?? 0);
        }
        $supplierId = (int)($args['id_supplier'] ?? 0);
        $stock = class_exists('StocksRepository', false) ? (string)(StocksRepository::names()[$stockId] ?? '') : '';
        $supplier = $supplierId > 0 && class_exists('SuppliersRepository', false) ? (string)(SuppliersRepository::names(true)[$supplierId] ?? '') : '';
        $descr = Acts2InRepository::descrWithNumber($args);
        $lines[] = t('stickers.assistant.preview.receipt_header', [
            'stock' => $stock !== '' ? $stock : ('#' . $stockId),
            'supplier' => $supplier !== '' ? $supplier : ($supplierId > 0 ? '#' . $supplierId : '—'),
            'descr' => $descr !== '' ? $descr : '—',
        ]);
        $rows = self::rows($args);
        foreach ($rows as $r) {
            $lines[] = t('stickers.assistant.preview.receipt_line', [
                'n' => $r['n'], 'good' => $r['name'] !== '' ? $r['name'] : ($r['asked'] !== '' ? $r['asked'] : '?'),
                'qty' => self::num($r['qty']), 'price' => self::num($r['price']), 'sum' => self::num($r['price'] * $r['qty']),
            ]) . ($r['rate'] !== 1.0 ? ' · ' . t('stickers.assistant.preview.receipt_rate', ['rate' => self::num($r['rate'])]) : '');
        }
        $lines[] = $rows === []
            ? t('stickers.assistant.preview.receipt_no_lines')
            : t('stickers.assistant.preview.receipt_total', ['sum' => self::num(self::sum($rows))]);
        foreach (self::similar($args, self::sum($rows)) as $act) {
            $lines[] = '⚠ ' . t('stickers.assistant.preview.receipt_similar', ['id' => $act['id'], 'date' => date('d.m.Y', $act['dt']), 'descr' => $act['descr'], 'sum' => self::num($act['sum'])]);
        }

        return ['lines' => $lines, 'handled' => true] + $payload;
    }

    /** `assistant.write.preflight` @param array<string,mixed> $payload @return array<string,mixed> */
    public static function onPreflight(array $payload): array
    {
        if (($payload['op_id'] ?? '') !== self::OP) {
            return $payload;
        }
        $args = is_array($payload['args'] ?? null) ? $payload['args'] : [];
        $rows = self::rows($args);
        $bad = [];
        foreach ($rows as $r) {
            if ($r['id'] < 1) {
                $bad[] = t('stickers.assistant.block.good', ['n' => $r['n'], 'good' => $r['asked'] !== '' ? $r['asked'] : '?']);
            }
            if ($r['qty'] < 1 || floor($r['qty']) !== $r['qty']) {
                $bad[] = t('stickers.assistant.block.qty', ['n' => $r['n'], 'qty' => self::num($r['qty'])]);
            }
        }
        $paper = self::float($args['doc_total'] ?? 0);
        $sum = self::sum($rows);
        // Prices per piece are rounded: half a kopeck for every piece may be lost.
        if ($paper > 0 && $rows !== [] && abs($sum - $paper) > 0.01 + 0.005 * array_sum(array_column($rows, 'qty'))) {
            $bad[] = t('stickers.assistant.block.total', ['sum' => self::num($sum), 'paper' => self::num($paper), 'diff' => self::num($sum - $paper)]);
        }
        foreach ($bad as $message) {
            $payload['blockers'][] = ['code' => 'receipt', 'message' => $message];
            $payload['replan'] = true;
        }

        return $payload;
    }

    /** @param array<string,mixed> $args @return list<array{n:int,id:int,name:string,asked:string,qty:float,price:float,rate:float}> */
    private static function rows(array $args): array
    {
        $out = [];
        foreach (Acts2InRepository::linesFromPost($args) as $i => $line) {
            $asked = trim((string)($line['good_q'] ?? ''));
            $id = (int)($line['id_good'] ?? 0);
            $name = '';
            if ($id > 0 && class_exists('ProductsRepository', false)) {
                $good = ProductsRepository::find($id);
                $name = is_array($good) ? (string)($good['name'] ?? '') : '';
                $asked = $asked !== '' ? $asked : '#' . $id;
                $id = $name !== '' ? $id : 0;
            } elseif ($asked !== '') {
                $hit = StickerInsRepository::resolveGoodQuery($asked);
                $id = (int)($hit['id'] ?? 0);
                $name = (string)($hit['name'] ?? '');
            }
            $rate = self::float($line['qty_qtyu_rate'] ?? 1);
            $out[] = ['n' => $i + 1, 'id' => $id, 'name' => $name, 'asked' => $asked, 'qty' => self::float($line['qty'] ?? 1), 'price' => self::float($line['price'] ?? 0), 'rate' => $rate > 0 ? $rate : 1.0];
        }

        return $out;
    }

    /** @param list<array<string,mixed>> $rows */
    private static function sum(array $rows): float
    {
        return round(array_sum(array_map(static fn(array $r): float => $r['price'] * $r['qty'], $rows)), 2);
    }

    /** Acts that may be the same invoice: its number in the description, or the same supplier and total. @param array<string,mixed> $args @return list<array{id:int,descr:string,sum:float,dt:int}> */
    private static function similar(array $args, float $sum): array
    {
        $number = trim((string)($args['doc_no'] ?? ''));
        $supplier = (int)($args['id_supplier'] ?? 0);
        if (!Database::tableExists('base_acts2_in')) {
            return [];
        }
        $st = Database::pdo()->prepare('SELECT ID, DESCR, SUMM, DT_CREATE, ID_SUPPLIER FROM base_acts2_in WHERE DT_CREATE > ? AND ((? <> \'\' AND DESCR LIKE ?) OR (? > 0 AND DT_CREATE > ? AND ABS(SUMM - ?) < 1 AND ID_SUPPLIER = ?)) ORDER BY ID DESC LIMIT 20');
        $st->execute([time() - self::NUMBER_DAYS * 86400, $number, '%' . addcslashes($number, '%_\\') . '%', $sum, time() - self::SAME_DAYS * 86400, $sum, $supplier]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $sameSum = abs((float)$r['SUMM'] - $sum) < 1 && (int)$r['ID_SUPPLIER'] === $supplier && (int)$r['DT_CREATE'] > time() - self::SAME_DAYS * 86400;
            // «12» must not be found inside «2126».
            $sameNumber = $number !== '' && preg_match('/(?<![\p{L}\d])' . preg_quote($number, '/') . '(?![\p{L}\d])/iu', (string)$r['DESCR']) === 1
                && ($supplier < 1 || (int)$r['ID_SUPPLIER'] < 1 || (int)$r['ID_SUPPLIER'] === $supplier);
            if ($sameSum || $sameNumber) {
                $out[] = ['id' => (int)$r['ID'], 'descr' => (string)$r['DESCR'], 'sum' => (float)$r['SUMM'], 'dt' => (int)$r['DT_CREATE']];
            }
        }

        return array_slice($out, 0, 3);
    }

    /** @param mixed $v */
    private static function float($v): float
    {
        return is_scalar($v) ? (float)str_replace([' ', "\u{a0}", ','], ['', '', '.'], (string)$v) : 0.0;
    }

    private static function num(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.') ?: '0';
    }
}
