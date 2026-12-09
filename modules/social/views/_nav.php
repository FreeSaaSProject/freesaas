<?php
declare(strict_types=1);
/** @var string $active */
$active = $active ?? '';
?>
<nav class="page-actions social-nav" aria-label="<?= te('social.nav.aria') ?>">
  <a class="btn-secondary<?= $active === 'calendar' ? ' is-active' : '' ?>" href="/social/calendar"<?= $active === 'calendar' ? ' aria-current="page"' : '' ?>><?= te('social.nav.calendar') ?></a>
  <a class="btn-secondary<?= $active === 'backlog' ? ' is-active' : '' ?>" href="/social/backlog"<?= $active === 'backlog' ? ' aria-current="page"' : '' ?>><?= te('social.nav.backlog') ?></a>
  <a class="btn-secondary<?= $active === 'series' ? ' is-active' : '' ?>" href="/social/series"<?= $active === 'series' ? ' aria-current="page"' : '' ?>><?= te('social.nav.series') ?></a>
  <a class="btn-secondary<?= $active === 'board' ? ' is-active' : '' ?>" href="/social/board"<?= $active === 'board' ? ' aria-current="page"' : '' ?>><?= te('social.nav.board') ?></a>
</nav>
