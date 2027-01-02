#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Receipt drafted by the assistant: price from the sum of a line, checks before Confirm, the same invoice twice.
 * The one act it writes is deleted by its id: older databases keep acts in MyISAM, where a rollback does nothing.
 */
require_once dirname(__DIR__) . '/app/bootstrap.php';

if (!ModuleManager::isEnabled('stickers') || !ModuleManager::isEnabled('catalog') || !Database::tableExists('base_acts2_in')) {
    echo "SKIP stickers or catalog disabled\n";
    exit(0);
}
$failed = 0;
$ok = static function (bool $c, string $m) use (&$failed): void {
    echo ($c ? 'OK   ' : 'FAIL ') . $m . "\n";
    $failed += $c ? 0 : 1;
};
$pdo = Database::pdo();
$good = $pdo->query('SELECT id, name FROM base_products ORDER BY is_material DESC, id LIMIT 1')->fetch(PDO::FETCH_ASSOC);
if (!is_array($good)) {
    echo "SKIP no products\n";
    exit(0);
}
$op = 'stickers.receipts.create';
$check = static fn(array $args): array => StickersReceiptHooks::onPreflight(['op_id' => $op, 'args' => $args, 'blockers' => [], 'replan' => false]);
$shown = static fn(array $args): string => implode("\n", StickersReceiptHooks::onPreview(['op_id' => $op, 'args' => $args, 'lines' => []])['lines']);
$line = static fn(array $x): array => $x + ['id_good' => (int)$good['id'], 'qty' => 3];
$no = 'ZZ-' . bin2hex(random_bytes(3)) . '/7';

$rows = Acts2InRepository::linesFromPost(['lines' => json_encode([$line(['sum' => '1 000,00'])])]);
$ok(abs((float)$rows[0]['price'] * 3 - 1000) < 0.001, 'price per piece is worked out from the sum of the line');
$ok($check(['descr' => 'x', 'doc_total' => 1000, 'lines' => [$line(['sum' => 1000])]])['blockers'] === [], 'a draft that adds up passes');
$ok($check(['descr' => 'x', 'doc_total' => 1000, 'lines' => [$line(['price' => 333.33])]])['blockers'] === [], 'a rounded price is not a mismatch');
$bad = $check(['descr' => 'x', 'doc_total' => 1100, 'lines' => [$line(['sum' => 1000])]]);
$ok(count($bad['blockers']) === 1 && $bad['replan'] === true, 'a total that does not match the paper returns the draft');
$ok(count($check(['descr' => 'x', 'lines' => [['good_q' => $no, 'qty' => 1, 'sum' => 5]]])['blockers']) === 1, 'an unknown product returns the draft');
$ok(count($check(['descr' => 'x', 'lines' => [['id_good' => 2000000000, 'qty' => 1, 'sum' => 5]]])['blockers']) === 1, 'and so does an id that does not exist');
$ok(count($check(['descr' => 'x', 'lines' => [$line(['sum' => 5, 'qty' => 1.5])]])['blockers']) === 1, 'a fraction of a pack returns the draft');
$ok(StickersReceiptHooks::onPreflight(['op_id' => 'other.op', 'args' => []]) === ['op_id' => 'other.op', 'args' => []], 'other writes are not touched');
$ok(Acts2InRepository::descrWithNumber(['descr' => 'Soap', 'doc_no' => $no]) === 'Soap № ' . $no && Acts2InRepository::descrWithNumber(['descr' => 'Soap ' . $no, 'doc_no' => $no]) === 'Soap ' . $no, 'the number of the invoice is kept in the description once');
$text = $shown(['descr' => 'x', 'lines' => [$line(['sum' => 1000]), $line(['sum' => 500, 'qty_qtyu_rate' => 12])]]);
$ok(strpos($text, (string)$good['name']) !== false && strpos($text, '1500') !== false && strpos($text, '12') !== false, 'the card shows the product of the catalog, the total and the pack');

$id = 0;
try {
    $before = $shown(['descr' => 'x', 'doc_no' => $no, 'id_supplier' => 0, 'lines' => [$line(['sum' => 987654.32])]]);
    $id = Acts2InRepository::create(['id_supplier' => 0, 'id_stock' => 1, 'descr' => 'Soap № ' . $no, 'is_sticked' => 0, 'is_signed' => 0], 1);
    $args = ['descr' => 'x', 'doc_no' => $no, 'lines' => [$line(['sum' => 987654.32])]];
    $ok(strpos($before, '⚠') === false && strpos($shown($args), '#' . $id) !== false, 'the same number is shown as already received');
    $ok(strpos($shown(['doc_no' => substr($no, 0, -1)] + $args), '#' . $id) === false, 'a part of a number is not the number');
    $pdo->prepare('UPDATE base_acts2_in SET SUMM = ? WHERE ID = ?')->execute([987654.32, $id]);
    $ok(strpos($shown(['doc_no' => ''] + $args), '#' . $id) !== false, 'the same supplier and total are shown too');
    $ok(strpos($shown(['doc_no' => '', 'id_supplier' => 999999] + $args), '#' . $id) === false, 'another supplier with that total is not');
    $partial = Acts2InRepository::dataFromPost(['id_supplier' => 15], Acts2InRepository::find($id) ?: []);
    $ok((int)$partial['id_supplier'] === 15 && (string)$partial['descr'] === 'Soap № ' . $no && (int)$partial['id_stock'] === 1, 'a partial header update keeps descr and warehouse');
    $supplierId = Database::tableExists('base_suppliers')
        ? (int)$pdo->query('SELECT ID FROM base_suppliers ORDER BY ID LIMIT 1')->fetchColumn()
        : 0;
    if ($supplierId > 0) {
        $partial['id_supplier'] = $supplierId;
        Acts2InRepository::update($id, $partial, 1);
        $saved = Acts2InRepository::find($id);
        $ok(is_array($saved) && (int)$saved['id_supplier'] === $supplierId, 'supplier can be attached to an existing receipt');
        $stickerSupplier = Database::tableExists('base_good_sticker_ins')
            ? $pdo->prepare('SELECT ID_SUPPLIER FROM base_good_sticker_ins WHERE ID_ACT = ? LIMIT 1')
            : null;
        if ($stickerSupplier) {
            $stickerSupplier->execute([$id]);
            $sid = $stickerSupplier->fetchColumn();
            $ok($sid === false || (int)$sid === $supplierId, 'stickers of the act get the same supplier');
        }
    }
    $pdo->prepare('UPDATE base_acts2_in SET IS_SIGNED = 1 WHERE ID = ?')->execute([$id]);
    $signedBlocked = false;
    try {
        Acts2InRepository::update($id, $partial, 1);
    } catch (InvalidArgumentException $e) {
        $signedBlocked = I18n::isText($e->getMessage(), 'stickers.err.act_signed_locked');
    }
    $ok($signedBlocked, 'a signed receipt stays locked');
} finally {
    if ($id > 0) {
        $pdo->prepare('DELETE FROM base_acts2_in WHERE ID = ? AND DESCR = ?')->execute([$id, 'Soap № ' . $no]);
    }
}
echo $failed === 0 ? "check-stickers-receipt: ok\n" : "check-stickers-receipt: {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
