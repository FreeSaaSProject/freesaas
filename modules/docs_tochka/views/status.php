<?php
declare(strict_types=1);
/** @var array<string,mixed> $payload */
/** @var list<array<string,mixed>> $journal */
/** @var bool $canManage */
/** @var array{type:string,message:string}|null $flash */
$ok = !empty($payload['ok']);
$cfg = $payload['settings'];
$jwtSet = !empty($cfg['invoice_jwt_set']);
$accounts = $payload['accounts'];
$suggested = (string)$payload['suggested_account_id'];
$selected = $payload['selected_account'];
$docs = $payload['documents'];
$setupForm = static function (string $action, string $label, string $class = 'btn-secondary'): string {
    return '<form method="post" action="/docs-tochka/setup" class="docs-tochka-inline">'
        . '<input type="hidden" name="action" value="' . e($action) . '">'
        . '<button type="submit" class="' . e($class) . '">' . e($label) . '</button></form>';
};
?>
<section class="page-head">
  <div class="page-head-row">
    <div>
      <h1><?= te('docs_tochka.menu.status') ?></h1>
      <p class="muted"><?= te('docs_tochka.wizard.intro') ?></p>
    </div>
    <?php if ($canManage): ?>
      <div class="page-actions">
        <?= $setupForm('recheck', t('docs_tochka.wizard.recheck')) ?>
        <a class="btn-secondary" href="/docs-tochka/settings"><?= te('docs_tochka.menu.settings') ?></a>
      </div>
    <?php endif; ?>
  </div>
</section>

<?php if ($flash): ?>
  <div class="flash <?= ($flash['type'] ?? '') === 'ok' ? 'flash-ok' : 'flash-warn' ?>"><?= e((string)$flash['message']) ?></div>
<?php endif; ?>

<?php if ($ok): ?>
  <div class="flash flash-ok"><?= te('docs_tochka.status.ready') ?></div>
<?php else: ?>
  <div class="flash flash-warn">
    <?= te('docs_tochka.status.not_ready') ?>
    <?php if (!$canManage): ?> <?= te('docs_tochka.wizard.manager_only') ?><?php endif; ?>
  </div>
<?php endif; ?>
<?php if (empty($payload['table_ready'])): ?>
  <div class="flash flash-warn"><?= te('docs_tochka.status.issue_table') ?></div>
<?php endif; ?>

<ol class="docs-tochka-steps">
  <?php foreach ($payload['steps'] as $i => $step):
      $id = (string)$step['id'];
      $st = (string)$step['status'];
      $note = (string)$step['note'];
  ?>
  <li class="docs-tochka-step is-<?= e($st) ?>">
    <span class="docs-tochka-mark" aria-hidden="true"><?= $st === 'done' ? '✓' : (int)$i + 1 ?></span>
    <div class="docs-tochka-body">
      <h2><?= e((string)$step['title']) ?>
        <span class="pill<?= $st === 'done' ? ' ok' : '' ?>"><?= te('docs_tochka.wizard.state.' . $st) ?></span>
      </h2>

      <?php if ($id === 'connection'): ?>
        <?php if ($st === 'done'): ?>
          <p><?= $jwtSet ? te('docs_tochka.wizard.connection.jwt') : te('docs_tochka.wizard.connection.done', ['label' => (string)$payload['connection_label']]) ?></p>
          <?php if ($jwtSet && $canManage): ?>
            <div class="page-actions"><?= $setupForm('clear_jwt', t('docs_tochka.wizard.jwt.clear')) ?></div>
          <?php endif; ?>
        <?php else: ?>
          <p><?= te('docs_tochka.wizard.connection.todo') ?></p>
          <?php if ((int)$payload['connection_id'] > 0 && $note !== ''): ?><p class="muted"><?= e($note) ?></p><?php endif; ?>
          <?php if ($canManage): ?>
            <div class="page-actions">
              <?php if (!empty($payload['can_reauth'])): ?>
                <?= $setupForm('grant', t('docs_tochka.wizard.connection.reauth'), 'btn-primary') ?>
                <a class="btn-secondary" href="/banks/setup/tochka"><?= te('docs_tochka.wizard.connection.open') ?></a>
              <?php else: ?>
                <a class="btn-primary" href="/banks/setup/tochka"><?= te('docs_tochka.wizard.connection.open') ?></a>
              <?php endif; ?>
            </div>
            <?php require __DIR__ . '/_jwt_form.php'; ?>
          <?php endif; ?>
        <?php endif; ?>

      <?php elseif ($id === 'permission'): ?>
        <?php if ($st === 'done'): ?>
          <p><?= te('docs_tochka.wizard.permission.done') ?></p>
        <?php elseif ($st === 'wait'): ?>
          <p class="muted"><?= te('docs_tochka.wizard.after_connection') ?></p>
        <?php else: ?>
          <p><?= te($st === 'warn' ? 'docs_tochka.wizard.permission.unknown' : ($jwtSet ? 'docs_tochka.wizard.permission.jwt_missing' : 'docs_tochka.wizard.permission.todo')) ?></p>
          <?php if ($note !== ''): ?><p class="muted"><?= e($note) ?></p><?php endif; ?>
          <?php if ($canManage): ?>
            <?php if (!empty($payload['can_reauth'])): ?>
              <div class="page-actions"><?= $setupForm('grant', t('docs_tochka.wizard.permission.grant'), $st === 'todo' ? 'btn-primary' : 'btn-secondary') ?></div>
              <p class="form-hint"><?= te('docs_tochka.wizard.permission.grant_hint') ?></p>
            <?php endif; ?>
            <?php require __DIR__ . '/_jwt_form.php'; ?>
          <?php endif; ?>
        <?php endif; ?>

      <?php elseif ($id === 'account'): ?>
        <?php if ($st === 'wait'): ?>
          <p class="muted"><?= te('docs_tochka.wizard.after_connection') ?></p>
        <?php else: ?>
          <?php if ($st !== 'todo'): ?>
            <p><?= e($selected !== null ? DocsTochkaSetup::accountLabel($selected) : (string)$cfg['account_id']) ?></p>
          <?php else: ?>
            <p><?= te('docs_tochka.wizard.account.todo') ?></p>
          <?php endif; ?>
          <?php if ($note !== ''): ?><p class="muted"><?= e($note) ?></p><?php endif; ?>
          <?php if ($canManage && $accounts !== []): ?>
            <?php if ($st === 'done'): ?><details class="docs-tochka-more"><summary><?= te('docs_tochka.wizard.account.change') ?></summary><?php endif; ?>
            <form method="post" action="/docs-tochka/setup" class="form-grid">
              <input type="hidden" name="action" value="select_account">
              <?php $selectName = 'account_id'; require __DIR__ . '/_account_select.php'; ?>
              <div class="page-actions"><button class="btn-primary" type="submit"><?= te('docs_tochka.wizard.account.save') ?></button></div>
            </form>
            <?php if ($st === 'done'): ?></details><?php endif; ?>
          <?php elseif ($canManage && $st === 'todo'): ?>
            <p class="muted"><?= te('docs_tochka.wizard.account.empty') ?></p>
            <div class="page-actions"><a class="btn-secondary" href="/docs-tochka/settings"><?= te('docs_tochka.wizard.account.manual') ?></a></div>
          <?php endif; ?>
        <?php endif; ?>

      <?php elseif ($id === 'documents'): ?>
        <ul class="docs-tochka-facts">
          <li>
            <?php if ((int)$docs['template_id'] > 0): ?>
              <?= te('docs_tochka.wizard.documents.template', ['name' => (string)$docs['template_name']]) ?>
            <?php else: ?>
              <?= te('docs_tochka.status.issue_template') ?>
              <?php if (Auth::can('docs.manage')): ?>
                <a href="/documents/defs/import?pack=b2b"><?= te('docs_tochka.wizard.documents.import') ?></a>
              <?php endif; ?>
            <?php endif; ?>
          </li>
          <?php if ((int)($docs['act_template_id'] ?? 0) > 0): ?>
            <li><?= te('docs_tochka.wizard.documents.act', ['name' => (string)$docs['act_template_name']]) ?></li>
          <?php endif; ?>
          <li>
            <?= te('docs_tochka.wizard.documents.vat', ['vat' => (string)$docs['vat']]) ?>
            <?php if ($canManage): ?><a href="/documents/settings"><?= te('docs_tochka.wizard.documents.vat_change') ?></a><?php endif; ?>
          </li>
          <li>
            <?= te(!empty($docs['crm']) ? 'docs_tochka.wizard.documents.buyer' : 'docs_tochka.wizard.documents.no_crm') ?>
            <?php if (!empty($docs['crm']) && Auth::can('crm.view')): ?>
              <a href="/crm/companies"><?= te('docs_tochka.wizard.documents.companies') ?></a>
            <?php endif; ?>
          </li>
          <?php if (!empty($docs['inn_mismatch'])): ?>
            <li><?= te('docs_tochka.wizard.documents.inn_mismatch') ?></li>
          <?php endif; ?>
        </ul>

      <?php elseif ($id === 'ready'): ?>
        <?php if ($ok): ?>
          <p><?= te('docs_tochka.wizard.ready.done') ?></p>
          <div class="page-actions">
            <?php if (Auth::can('docs.edit') && (int)$docs['template_id'] > 0): ?>
              <a class="btn-primary" href="/documents/new?def=<?= (int)$docs['template_id'] ?>"><?= te('docs_tochka.wizard.ready.new') ?></a>
            <?php endif; ?>
            <a class="btn-secondary" href="/documents?kind=invoice"><?= te('docs_tochka.wizard.ready.list') ?></a>
          </div>
        <?php else: ?>
          <p class="muted"><?= te('docs_tochka.wizard.ready.wait') ?></p>
        <?php endif; ?>
      <?php endif; ?>
    </div>
  </li>
  <?php endforeach; ?>
</ol>

<?php if ($ok || $journal !== []): ?>
  <h2><?= te('docs_tochka.journal.title') ?></h2>
  <?php if ($journal === []): ?>
    <p class="muted"><?= te('docs_tochka.journal.empty') ?></p>
  <?php else: ?>
    <div class="table-wrap"><table class="data">
      <thead><tr>
        <th><?= te('docs_tochka.journal.document') ?></th>
        <th><?= te('docs_tochka.section.status') ?></th>
        <th><?= te('docs_tochka.section.amount') ?></th>
        <th><?= te('docs_tochka.journal.updated') ?></th>
      </tr></thead>
      <tbody>
        <?php foreach ($journal as $row): $iid = (int)$row['id_instance']; ?>
          <tr>
            <td>
              <?= te('docs_tochka.kind.' . (string)$row['kind']) ?> · <a href="/documents/<?= $iid ?>/edit">#<?= $iid ?></a>
              <?php if (trim((string)$row['document_id']) !== ''): ?>
                · <a href="/docs-tochka/pdf/<?= $iid ?>?kind=<?= e((string)$row['kind']) ?>" data-nav-no-ret>PDF</a>
              <?php endif; ?>
            </td>
            <td>
              <?= e(DocsTochkaInvoicesRepository::statusLabel((string)$row['status'])) ?>
              <?php if (trim((string)$row['last_error']) !== ''): ?><div class="muted"><?= e((string)$row['last_error']) ?></div><?php endif; ?>
            </td>
            <td><?= e(number_format((float)$row['total_amount'], 2, '.', ' ')) ?></td>
            <td><?= e(I18n::formatDate((int)$row['dt_update'], 'datetime')) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table></div>
  <?php endif; ?>
<?php endif; ?>

<ul class="muted docs-tochka-notes">
  <?php foreach ($payload['notes'] as $n): ?>
    <li><?= e((string)$n) ?></li>
  <?php endforeach; ?>
</ul>
