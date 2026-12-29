<?php
declare(strict_types=1);
/** @var list<array<string,string>> $accounts */
/** @var string $suggested */
/** @var string $selectName */
?>
<label><?= te('docs_tochka.wizard.account.label') ?>
  <select name="<?= e($selectName) ?>"<?= $selectName === 'account_id' ? ' required' : '' ?>>
    <option value=""><?= te('docs_tochka.wizard.account.choose') ?></option>
    <?php foreach ($accounts as $a): ?>
      <option value="<?= e($a['account_id']) ?>"<?= $a['account_id'] === $suggested ? ' selected' : '' ?>><?= e(DocsTochkaSetup::accountLabel($a)) ?></option>
    <?php endforeach; ?>
  </select>
</label>
