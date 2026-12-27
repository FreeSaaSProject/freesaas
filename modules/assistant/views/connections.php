<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $list */
/** @var list<array<string,mixed>> $projects */
/** @var string $error */
/** @var string $message */
/** @var string $address */
$button = static function (int $id, string $action, string $label, string $confirm = ''): void { ?>
  <form method="post" action="/assistant/connections" data-nav-no-ret<?= $confirm !== '' ? ' onsubmit="return confirm(' . e((string)json_encode($confirm, JSON_UNESCAPED_UNICODE)) . ')"' : '' ?>>
    <input type="hidden" name="id" value="<?= $id ?>">
    <button type="submit" class="btn-secondary" name="action" value="<?= e($action) ?>"><?= e($label) ?></button>
  </form>
<?php }; ?>
<div class="aimport aconn">
<div class="page-head-row"><h1><?= te('assistant.connections.title') ?></h1></div>
<p class="aimport-lede"><?= te('assistant.connections.lede') ?></p>
<?php if ($message !== ''): ?><p class="flash flash-ok"><?= e($message) ?></p><?php endif; ?>
<?php if ($error !== ''): ?><p class="flash flash-danger" role="alert"><?= e($error) ?></p><?php endif; ?>

<form method="post" action="/assistant/connections" class="aconn-add" data-nav-no-ret>
  <label><?= te('assistant.connections.address') ?>
    <input type="text" name="address" value="<?= e($address) ?>" placeholder="crm.example.com" autocomplete="off" autocapitalize="none" spellcheck="false" inputmode="url" required>
  </label>
  <button type="submit" class="btn-primary" name="action" value="connect"><?= te('assistant.connections.connect') ?></button>
</form>

<?php foreach ($list as $c): $id = (int)$c['id']; ?>
<section class="aconn-item">
  <h2><?= e((string)$c['title']) ?></h2>
  <p class="muted"><a href="https://<?= e((string)$c['host']) ?>/" target="_blank" rel="noopener"><?= e((string)$c['host']) ?></a><?php if ($c['user'] !== ''): ?> · <?= te('assistant.connections.as', ['user' => (string)$c['user']]) ?><?php endif; ?>
    · <?= te('assistant.connections.tools', ['n' => array_sum(array_column($c['modules'], 'tools')), 'm' => count($c['modules'])]) ?></p>
  <?php if (!$c['ok']): ?>
    <p class="flash flash-warn"><?= te('assistant.connections.expired') ?></p>
    <form method="post" action="/assistant/connections" data-nav-no-ret>
      <input type="hidden" name="address" value="<?= e((string)$c['host']) ?>">
      <button type="submit" class="btn-primary" name="action" value="connect"><?= te('assistant.connections.again') ?></button>
    </form>
  <?php endif; ?>
  <details>
    <summary><?= te('assistant.connections.settings') ?></summary>
    <form method="post" action="/assistant/connections" class="aconn-form" data-nav-no-ret>
      <input type="hidden" name="id" value="<?= $id ?>">
      <label><?= te('assistant.connections.name') ?> <input type="text" name="title" value="<?= e((string)$c['title']) ?>" maxlength="120" required></label>
      <?php if ($projects !== []): ?>
      <fieldset>
        <legend><?= te('assistant.connections.projects') ?></legend>
        <?php foreach ($projects as $p): ?>
          <label class="check"><input type="checkbox" name="projects[]" value="<?= (int)$p['id'] ?>"<?= in_array((int)$p['id'], $c['projects'], true) ? ' checked' : '' ?>> <?= e((string)$p['name']) ?></label>
        <?php endforeach; ?>
        <p class="muted"><?= te('assistant.connections.projects_hint') ?></p>
      </fieldset>
      <?php endif; ?>
      <button type="submit" class="btn-primary" name="action" value="save"><?= te('core.common.save') ?></button>
    </form>
  </details>
  <div class="page-actions">
    <?php if ($c['ok']) { $button($id, 'refresh', t('assistant.connections.refresh')); } ?>
    <?php $button($id, 'delete', t('assistant.connections.delete'), t('assistant.connections.delete_confirm', ['name' => (string)$c['title']])); ?>
  </div>
</section>
<?php endforeach; ?>
</div>
