<?php
declare(strict_types=1);
/** @var array<string,mixed> $status */
$status = is_array($status ?? null) ? $status : [];
$cfg = is_array($status['cfg'] ?? null) ? $status['cfg'] : [];
$on = static function (string $k) use ($cfg): bool {
    return ($cfg[$k] ?? '') !== '' && ($cfg[$k] ?? '0') !== '0';
};
$flags = ['push_approval', 'push_help', 'push_report', 'push_status', 'digest_enabled', 'debug_chat'];
?>
<section class="panel">
  <p class="muted"><?= te('ai_employees_bot.status.help') ?></p>
  <h3><?= te('ai_employees_bot.status.bots') ?></h3>
  <table class="table">
    <thead><tr><th><?= te('ai_employees_bot.status.platform') ?></th><th><?= te('ai_employees_bot.status.bot') ?></th><th><?= te('ai_employees_bot.status.webhook') ?></th></tr></thead>
    <tbody>
    <?php foreach (($status['platforms'] ?? []) as $p): ?>
      <tr>
        <td><?= e(ucfirst((string)$p['platform'])) ?></td>
        <?php if ($p['bot'] === null): ?>
          <td colspan="2" class="muted"><?= te('ai_employees_bot.status.no_bot') ?></td>
        <?php else: ?>
          <td><?= e((string)$p['bot']) ?><?= (string)$p['title'] !== '' ? ' · ' . e((string)$p['title']) : '' ?>
            <span class="muted">(<?= te($p['dedicated'] ? 'ai_employees_bot.status.dedicated' : 'ai_employees_bot.status.generic') ?>)</span></td>
          <td><code><?= e((string)$p['webhook']) ?></code></td>
        <?php endif; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <p class="muted"><?= te('ai_employees_bot.status.bots_help') ?> <a href="/bots/settings"><?= te('ai_employees_bot.status.bots_link') ?></a></p>
</section>

<section class="panel">
  <h3><?= te('ai_employees_bot.status.recipients') ?></h3>
  <?php if (empty($status['recipients'])): ?>
    <p class="muted"><?= te('ai_employees_bot.status.no_recipients') ?></p>
  <?php else: ?>
    <table class="table">
      <thead><tr><th><?= te('ai_employees_bot.status.manager') ?></th><th>Max</th><th>Telegram</th></tr></thead>
      <tbody>
      <?php foreach ($status['recipients'] as $r): ?>
        <tr>
          <td><?= e((string)$r['name']) ?></td>
          <td><?= $r['max'] ? '✓' : '—' ?></td>
          <td><?= $r['telegram'] ? '✓' : '—' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
  <?php if ((int)($status['employees_without_manager'] ?? 0) > 0): ?>
    <p class="muted"><?= te('ai_employees_bot.status.no_manager', ['n' => (string)(int)$status['employees_without_manager']]) ?></p>
  <?php endif; ?>
</section>

<section class="panel">
  <h3><?= te('ai_employees_bot.settings.title') ?></h3>
  <form method="post" action="/ai-employees-bot">
    <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
    <?php foreach ($flags as $k): ?>
      <label class="check">
        <input type="checkbox" name="<?= e($k) ?>" value="1"<?= $on($k) ? ' checked' : '' ?>>
        <?= te('ai_employees_bot.settings.' . $k) ?>
      </label>
    <?php endforeach; ?>
    <label>
      <?= te('ai_employees_bot.settings.digest_at') ?>
      <input type="text" name="digest_at" value="<?= e((string)($status['digest_at'] ?? '09:00')) ?>" pattern="([01]?[0-9]|2[0-3]):[0-5][0-9]" maxlength="5" size="6" autocomplete="off">
      <span class="muted"><?= te('ai_employees_bot.settings.digest_at_help') ?></span>
    </label>
    <button type="submit" class="btn-primary"><?= te('ai_employees_bot.btn.save') ?></button>
  </form>
</section>
