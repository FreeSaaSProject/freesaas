<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $items */
/** @var list<array<string,mixed>> $channels */
/** @var bool $show_sent */
/** @var int $channel_id */
/** @var string $delivery_status */

$canMark = static function (array $o): bool {
    $st = (string)($o['delivery_status'] ?? '');
    if ($st === 'sent') {
        return false;
    }
    $driver = (string)($o['channel_driver'] ?? '');
    $mode = (string)($o['channel_approval_mode'] ?? '');
    // Sites mount/cms: drain auto-reconciles — Mark only as escape hatch when failed.
    if ($driver === 'sites') {
        return in_array($st, ['failed_temp', 'failed_perm'], true);
    }
    if ($driver === 'manual' || $mode === 'manual_place') {
        return true;
    }
    // Other auto drivers: mark only while stuck (ops escape hatch).
    return in_array($st, ['pending', 'failed_temp', 'failed_perm'], true)
        && !in_array($driver, ['telegram', 'instagram', 'threads'], true);
};

$canRetry = static function (array $o): bool {
    return in_array((string)($o['delivery_status'] ?? ''), ['failed_temp', 'failed_perm'], true);
};
?>
<form method="get" class="filters" style="margin-bottom:1rem;display:flex;flex-wrap:wrap;gap:.75rem;align-items:end">
  <label><?= te('social.outbox.col.channel') ?>
    <select name="channel_id">
      <option value="0"><?= te('social.outbox.filter.all_channels') ?></option>
      <?php foreach ($channels as $ch): ?>
        <option value="<?= (int)$ch['id'] ?>"<?= $channel_id === (int)$ch['id'] ? ' selected' : '' ?>>
          <?= e((string)$ch['name']) ?> (<?= e((string)$ch['driver']) ?>)
        </option>
      <?php endforeach; ?>
    </select>
  </label>
  <label><?= te('social.outbox.col.status') ?>
    <select name="delivery_status">
      <option value=""><?= te('social.outbox.filter.any_status') ?></option>
      <?php foreach (SocialOutboxRepository::STATUSES as $st): ?>
        <option value="<?= e($st) ?>"<?= $delivery_status === $st ? ' selected' : '' ?>><?= te('social.outbox.status.' . $st) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <label class="inline">
    <input type="checkbox" name="show_sent" value="1"<?= $show_sent ? ' checked' : '' ?>>
    <?= te('social.outbox.filter.show_sent') ?>
  </label>
  <button type="submit" class="btn-secondary"><?= te('social.outbox.filter.apply') ?></button>
</form>

<?php if ($items === []): ?>
  <p class="muted"><?= te('social.outbox.empty') ?></p>
<?php else: ?>
  <table class="table">
    <thead>
      <tr>
        <th><?= te('social.outbox.col.post') ?></th>
        <th><?= te('social.outbox.col.channel') ?></th>
        <th><?= te('social.outbox.col.status') ?></th>
        <th><?= te('social.outbox.col.url') ?></th>
        <th><?= te('social.outbox.col.error') ?></th>
        <th><?= te('social.outbox.col.when') ?></th>
        <th></th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($items as $o): ?>
        <?php
        $postTitle = trim((string)($o['post_title'] ?? ''));
        $postSlug = trim((string)($o['post_slug'] ?? ''));
        $postLabel = $postTitle !== '' ? $postTitle : ($postSlug !== '' ? $postSlug : ('#' . (int)$o['post_id']));
        $chName = trim((string)($o['channel_name'] ?? ''));
        $chDriver = (string)($o['channel_driver'] ?? '');
        $chLabel = $chName !== '' ? $chName : ('#' . (int)$o['channel_id']);
        if ($chDriver !== '') {
            $chLabel .= ' · ' . $chDriver;
        }
        $extUrl = trim((string)($o['external_url'] ?? ''));
        $hint = trim((string)($o['mount_hint'] ?? ''));
        $status = (string)($o['delivery_status'] ?? '');
        $when = (int)($o['publish_at'] ?? 0) > 0 ? (int)$o['publish_at'] : (int)($o['dt_update'] ?? 0);
        ?>
        <tr>
          <td>
            <a href="/social/posts/<?= (int)$o['post_id'] ?>"><?= e($postLabel) ?></a>
            <?php if ($postSlug !== '' && $postTitle !== ''): ?>
              <div class="muted" style="font-size:.9em"><?= e($postSlug) ?></div>
            <?php endif; ?>
          </td>
          <td><?= e($chLabel) ?></td>
          <td><?= te('social.outbox.status.' . $status) ?></td>
          <td>
            <?php if ($extUrl !== ''): ?>
              <?php if ($extUrl[0] === '/'): ?>
                <a href="<?= e($extUrl) ?>" target="_blank" rel="noopener"><?= e($extUrl) ?></a>
              <?php else: ?>
                <a href="<?= e($extUrl) ?>" target="_blank" rel="noopener"><?= e($extUrl) ?></a>
              <?php endif; ?>
            <?php elseif ($hint !== ''): ?>
              <span class="muted"><?= e($hint) ?></span>
              <?php if ($chDriver === 'sites' && $status === 'pending'): ?>
                <div class="muted" style="font-size:.85em"><?= te('social.outbox.mount_live_hint') ?></div>
              <?php endif; ?>
            <?php else: ?>
              <span class="muted">—</span>
            <?php endif; ?>
          </td>
          <td class="muted"><?= e((string)$o['last_error']) ?></td>
          <td class="muted"><?= $when > 0 ? e(date('Y-m-d H:i', $when)) : '—' ?></td>
          <td>
            <?php if ($canRetry($o)): ?>
              <form method="post" class="inline-form"><?= Csrf::field() ?>
                <input type="hidden" name="action" value="retry">
                <input type="hidden" name="id" value="<?= (int)$o['id'] ?>">
                <?php if ($show_sent): ?><input type="hidden" name="show_sent" value="1"><?php endif; ?>
                <?php if ($channel_id > 0): ?><input type="hidden" name="channel_id" value="<?= $channel_id ?>"><?php endif; ?>
                <button type="submit" class="btn-secondary"><?= te('social.outbox.retry') ?></button>
              </form>
            <?php endif; ?>
            <?php if ($canMark($o)): ?>
              <form method="post" class="inline-form"><?= Csrf::field() ?>
                <input type="hidden" name="action" value="mark">
                <input type="hidden" name="id" value="<?= (int)$o['id'] ?>">
                <?php if ($show_sent): ?><input type="hidden" name="show_sent" value="1"><?php endif; ?>
                <?php if ($channel_id > 0): ?><input type="hidden" name="channel_id" value="<?= $channel_id ?>"><?php endif; ?>
                <input type="url" name="external_url" placeholder="<?= te('social.outbox.external_url') ?>" size="22" value="<?= e($hint !== '' ? $hint : $extUrl) ?>">
                <button type="submit" class="btn-primary"><?= te('social.outbox.mark') ?></button>
              </form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
<?php endif; ?>
