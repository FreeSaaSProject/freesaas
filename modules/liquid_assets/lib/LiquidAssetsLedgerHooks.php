<?php
declare(strict_types=1);

/**
 * Deposit tag editor on the ledger DPS form for «…ДЕПО» accounts (writes [депо:…] into DESCR).
 */
final class LiquidAssetsLedgerHooks
{
    private const PREV_MOVES_PER_ACCOUNT = 8;
    private const PREV_TAGS_PER_ACCOUNT = 3;

    public static function register(): void
    {
        EventBus::on('ledger.moves.form.fields', [self::class, 'onFormFields']);
    }

    /** @param mixed $payload @return mixed */
    public static function onFormFields($payload)
    {
        if (!is_array($payload)) {
            return $payload;
        }
        $depoIds = self::depoAccountIds();
        if ($depoIds === []) {
            return $payload;
        }
        $row = is_array($payload['row'] ?? null) ? $payload['row'] : [];
        $isNew = (int)($payload['id'] ?? 0) < 1;
        $accountId = (int)($row['account_id'] ?? 0);
        $show = in_array($accountId, $depoIds, true);
        $tags = DepoTagParser::parse((string)($row['descr'] ?? ''));
        $cur = $tags[0] ?? null;
        $prev = $isNew ? self::prevTagsByAccount($depoIds) : [];

        Assets::need('liquid_assets');
        $num = static function (float $v, int $dec = 2): string {
            if (abs($v) < 0.00001) {
                return '';
            }
            $s = number_format($v, $dec, '.', '');
            return strpos($s, '.') !== false ? rtrim(rtrim($s, '0'), '.') : $s;
        };
        $vals = [
            'open_summ' => $cur ? $num((float)$cur['open_summ']) : '',
            'income' => $cur ? $num((float)$cur['income']) : '',
            'rate' => $cur ? $num((float)$cur['rate'], 4) : '',
            'open' => $cur ? (string)$cur['open'] : '',
            'close' => $cur ? (string)$cur['close'] : '',
        ];
        $fields = [
            'open_summ' => ['money' => true, 'ph' => '2000000'],
            'income' => ['money' => true, 'ph' => '150000'],
            'rate' => ['money' => true, 'ph' => '13.0'],
            'open' => ['money' => false, 'ph' => '01.09.2025'],
            'close' => ['money' => false, 'ph' => '01.09.2026'],
        ];
        ob_start();
        ?>
<details class="la-depo-editor" data-la-depo
         data-la-depo-accounts="<?= e(implode(',', $depoIds)) ?>"<?= $show ? '' : ' hidden' ?><?= $cur !== null ? ' open' : '' ?>>
  <summary><?= te('liquid_assets.depo.legend') ?></summary>
  <p class="muted"><?= te('liquid_assets.depo.hint') ?></p>
  <div class="la-depo-grid">
    <?php foreach ($fields as $key => $f): ?>
      <label><?= te('liquid_assets.depo.field.' . $key) ?>
        <input type="text" data-la-depo-field="<?= e($key) ?>" value="<?= e($vals[$key]) ?>"
               placeholder="<?= e($f['ph']) ?>" autocomplete="off"<?= $f['money'] ? ' inputmode="decimal" data-money-input' : '' ?>>
      </label>
    <?php endforeach; ?>
  </div>
  <div class="la-depo-actions">
    <button type="button" class="btn-secondary" data-la-depo-insert><?= te('liquid_assets.depo.insert') ?></button>
    <button type="button" class="btn-secondary" data-la-depo-clear><?= te('liquid_assets.depo.clear') ?></button>
  </div>
  <?php if ($prev !== []): ?>
    <?php foreach ($prev as $accId => $rawTags): ?>
      <div class="la-depo-prev" data-la-depo-prev-account="<?= (int)$accId ?>"<?= $accId === $accountId ? '' : ' hidden' ?>>
        <span class="muted"><?= te('liquid_assets.depo.prev_hint') ?></span>
        <?php foreach ($rawTags as $raw): ?>
          <button type="button" class="btn-secondary" data-la-depo-tag="<?= e($raw) ?>"><?= te('liquid_assets.depo.apply_prev') ?> <?= e($raw) ?></button>
        <?php endforeach; ?>
      </div>
    <?php endforeach; ?>
  <?php endif; ?>
</details>
        <?php
        $payload['html'][] = (string)ob_get_clean();
        return $payload;
    }

    /** @return list<int> */
    private static function depoAccountIds(): array
    {
        $ids = [];
        foreach (LiquidAssetsReport::accountNames() as $aid => $name) {
            if (LiquidAssetsReport::isDepoAccountName($name)) {
                $ids[] = (int)$aid;
            }
        }
        return $ids;
    }

    /**
     * Most frequent [депо:…] tags in the latest moves of each deposit account.
     * @param list<int> $depoIds
     * @return array<int,list<string>> account id => raw tags
     */
    private static function prevTagsByAccount(array $depoIds): array
    {
        if ($depoIds === [] || !Database::tableExists('base_account_moves')) {
            return [];
        }
        $in = implode(',', array_fill(0, count($depoIds), '?'));
        $st = Database::pdo()->prepare(
            "SELECT ID_ACCOUNT, DESCR FROM base_account_moves
             WHERE IFNULL(DELETED, 0) = 0 AND ID_ACCOUNT IN ($in) AND DESCR LIKE ?
             ORDER BY DT DESC, ID DESC LIMIT 500"
        );
        $st->execute(array_merge($depoIds, ['%[депо:%']));
        $seen = [];
        $counts = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $acc = (int)$r['ID_ACCOUNT'];
            $seen[$acc] = ($seen[$acc] ?? 0) + 1;
            if ($seen[$acc] > self::PREV_MOVES_PER_ACCOUNT) {
                continue;
            }
            if (!preg_match_all('/\[депо:[^\]]+\]/u', (string)$r['DESCR'], $m)) {
                continue;
            }
            foreach ($m[0] as $raw) {
                $counts[$acc][$raw] = ($counts[$acc][$raw] ?? 0) + 1;
            }
        }
        $out = [];
        foreach ($counts as $acc => $byTag) {
            arsort($byTag);
            $out[$acc] = array_slice(array_keys($byTag), 0, self::PREV_TAGS_PER_ACCOUNT);
        }
        return $out;
    }
}
