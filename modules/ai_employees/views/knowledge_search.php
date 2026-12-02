<?php declare(strict_types=1); ?>
<section class="ai-emp-section">
  <h1><?= te('ai_employees.knowledge.probe_title') ?></h1>
  <p class="muted"><?= te('ai_employees.knowledge.probe_hint') ?></p>
  <form method="get" action="/ai-employees/<?= (int)$id ?>/knowledge/search" class="form-grid">
    <label class="wide"><?= te('ai_employees.knowledge.q') ?>
      <input type="search" name="q" value="<?= e((string)$q) ?>" required>
    </label>
    <div class="page-actions">
      <button class="btn-primary" type="submit"><?= te('ai_employees.knowledge.search') ?></button>
      <a class="btn-secondary" href="/ai-employees/<?= (int)$id ?>#kb"><?= te('ai_employees.knowledge.back') ?></a>
    </div>
  </form>

  <?php if (is_array($pack ?? null)): ?>
  <h2><?= te('ai_employees.knowledge.pack') ?></h2>
  <p class="muted">
    version_int=<?= e((string)($pack['version_int'] ?? '')) ?>
    · files=<?= (int)($pack['file_count'] ?? 0) ?>
    · bytes=<?= (int)($pack['bytes'] ?? 0) ?>
  </p>
  <?php endif; ?>

  <?php if ($q !== ''): ?>
  <h2><?= te('ai_employees.knowledge.hits') ?> (<?= count($result['hits'] ?? []) ?>)</h2>
  <div class="table-wrap">
    <table class="data">
      <thead><tr>
        <th><?= te('ai_employees.knowledge.col.level') ?></th>
        <th><?= te('ai_employees.knowledge.col.title') ?></th>
        <th><?= te('ai_employees.knowledge.col.score') ?></th>
        <th><?= te('ai_employees.knowledge.col.url') ?></th>
      </tr></thead>
      <tbody>
      <?php foreach (($result['hits'] ?? []) as $h): ?>
        <tr>
          <td><code><?= e((string)($h['level'] ?? '')) ?></code></td>
          <td>
            <strong><?= e((string)($h['title'] ?? '')) ?></strong>
            <div class="muted"><?= e(mb_substr((string)($h['text'] ?? ''), 0, 200)) ?></div>
          </td>
          <td><?= e((string)($h['score'] ?? '')) ?></td>
          <td><?php if (!empty($h['source_url'])): ?><a href="<?= e((string)$h['source_url']) ?>" target="_blank" rel="noopener"><?= e((string)$h['source_url']) ?></a><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (($result['hits'] ?? []) === []): ?>
        <tr><td colspan="4" class="muted"><?= te('ai_employees.knowledge.empty') ?></td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</section>
