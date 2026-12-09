<?php
declare(strict_types=1);
/** @var array<string,list<array<string,mixed>>> $items_by_day */
/** @var list<array<string,mixed>> $channels */
/** @var array<string,mixed> $filters */
$active = 'calendar';
require __DIR__ . '/_nav.php';
?>
<form method="get" class="filters">
  <label><?= te('social.calendar.filter.channel') ?>
    <select name="channel_id">
      <option value="0"><?= te('social.calendar.filter.all') ?></option>
      <?php foreach ($channels as $ch): ?>
        <option value="<?= (int)$ch['id'] ?>"<?= (int)$filters['channel_id'] === (int)$ch['id'] ? ' selected' : '' ?>><?= e((string)$ch['name']) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <label><?= te('social.calendar.filter.locale') ?>
    <input type="text" name="locale" value="<?= e((string)$filters['locale']) ?>" size="6">
  </label>
  <label><?= te('social.calendar.filter.status') ?>
    <input type="text" name="content_status" value="<?= e((string)$filters['content_status']) ?>" size="10">
  </label>
  <label><?= te('social.calendar.filter.driver') ?>
    <select name="driver">
      <option value=""><?= te('social.calendar.filter.all') ?></option>
      <?php foreach (SocialChannelsRepository::DRIVERS as $d): ?>
        <option value="<?= e($d) ?>"<?= (string)$filters['driver'] === $d ? ' selected' : '' ?>><?= e($d) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <label><?= te('social.calendar.filter.from') ?>
    <input type="date" name="from" value="<?= e((string)$filters['from']) ?>">
  </label>
  <label><?= te('social.calendar.filter.to') ?>
    <input type="date" name="to" value="<?= e((string)$filters['to']) ?>">
  </label>
  <button type="submit" class="btn-secondary"><?= te('social.btn.filter') ?></button>
</form>

<?php if ($items_by_day === []): ?>
  <p class="muted"><?= te('social.calendar.empty') ?></p>
<?php else: ?>
  <?php foreach ($items_by_day as $day => $posts): ?>
    <section class="social-calendar-day">
      <h3><?= e($day) ?></h3>
      <ul class="feed-list">
        <?php foreach ($posts as $p): ?>
          <li class="feed-item">
            <a class="feed-title" href="/social/posts/<?= (int)$p['id'] ?>"><?= e((string)($p['title'] !== '' ? $p['title'] : ('#' . $p['id']))) ?></a>
            <div class="feed-meta muted">
              <?= e((string)($p['channel_name'] ?? '')) ?>
              · <?= e((string)$p['locale']) ?>
              · <?= te('social.format.' . (string)$p['format']) ?>
              · <?= te('social.status.' . (string)$p['content_status']) ?>
              · <?= e(date('H:i', (int)$p['publish_at'])) ?>
            </div>
          </li>
        <?php endforeach; ?>
      </ul>
    </section>
  <?php endforeach; ?>
<?php endif; ?>
