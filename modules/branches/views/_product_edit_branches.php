<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $branches */
/** @var array<int,array{state:int,price_override:float|null}> $overrides */
?>
<fieldset>
  <legend><?= te('branches.product_edit.sec') ?></legend>
  <input type="hidden" name="branches_product_section" value="1">
  <p class="muted"><?= te('branches.product_edit.hint') ?></p>
  <div class="table-wrap">
    <table class="data branch-matrix-table">
      <thead>
        <tr>
          <th><?= te('branches.field.branch') ?></th>
          <th><?= te('branches.catalog.col.state') ?></th>
          <th><?= te('branches.catalog.col.override') ?></th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($branches as $b):
        $bid = (int)$b['id'];
        $ov = $overrides[$bid] ?? ['state' => -1, 'price_override' => null];
        $st = (int)$ov['state'];
        $pr = $ov['price_override'] !== null ? (string)$ov['price_override'] : '';
      ?>
        <tr>
          <td><?= e((string)$b['name']) ?></td>
          <td>
            <select name="branch_state[<?= $bid ?>]">
              <option value="-1"<?= $st === -1 ? ' selected' : '' ?>><?= te('branches.catalog.state.inherit') ?></option>
              <option value="1"<?= $st === 1 ? ' selected' : '' ?>><?= te('branches.catalog.state.on') ?></option>
              <option value="0"<?= $st === 0 ? ' selected' : '' ?>><?= te('branches.catalog.state.off') ?></option>
            </select>
          </td>
          <td>
            <input type="number" step="0.01" min="0" name="branch_price[<?= $bid ?>]" value="<?= e($pr) ?>" placeholder="—">
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</fieldset>
