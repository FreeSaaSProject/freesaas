<?php declare(strict_types=1); ?>
<section class="ai-emp-section">
  <h1><?= te('ai_employees.qa.title') ?></h1>
  <p class="muted"><?= te('ai_employees.qa.hint') ?></p>

  <form method="post" action="/ai-employees/<?= (int)$id ?>/qa" class="page-actions">
    <input type="hidden" name="action" value="create">
    <button class="btn-primary" type="submit"><?= te('ai_employees.qa.create') ?></button>
  </form>

  <?php if ($detail !== null): ?>
    <?php
      $session = $detail['session'];
      $messages = $detail['messages'];
      $secrets = is_array($detail['secrets'] ?? null) ? $detail['secrets'] : [];
      $isolation = is_array($detail['isolation'] ?? null) ? $detail['isolation'] : [];
    ?>
    <h2>#<?= (int)$session['ID'] ?> · <?= e((string)$session['TITLE']) ?>
      <span class="muted">(<?= e((string)$session['STATUS']) ?>)</span>
    </h2>
    <?php
      $telemetry = is_array($detail['telemetry'] ?? null) ? $detail['telemetry'] : [];
      $inf = is_array($telemetry['inference_requested'] ?? null) ? $telemetry['inference_requested'] : [];
      $totals = is_array($telemetry['totals'] ?? null) ? $telemetry['totals'] : [];
    ?>
    <?php if ($inf !== [] || $totals !== []): ?>
      <p class="muted">
        <?php if ($inf !== []): ?>
          <strong><?= te('ai_employees.qa.inference') ?>:</strong>
          <code><?= e((string)($inf['provider'] ?? '')) ?>/<?= e((string)($inf['model'] ?? '')) ?></code>
        <?php endif; ?>
        <?php if ($totals !== []): ?>
          · <?= te('ai_employees.qa.telemetry') ?>:
          in <?= (int)($totals['input_tokens'] ?? 0) ?> /
          out <?= (int)($totals['output_tokens'] ?? 0) ?> /
          cache <?= (int)($totals['cache_read_tokens'] ?? 0) ?>
          <?php if (isset($totals['cost_usd'])): ?>
            · $<?= e(number_format((float)$totals['cost_usd'], 4, '.', '')) ?>
          <?php endif; ?>
        <?php endif; ?>
      </p>
    <?php endif; ?>
    <?php if ($secrets !== [] || $isolation !== []): ?>
      <div class="ai-emp-qa-isolation">
        <?php if ($secrets !== []): ?>
          <p><strong><?= te('ai_employees.qa.secrets') ?></strong>
            <?php foreach ($secrets as $sk => $sv): ?>
              <code><?= e((string)$sk) ?>=<?= e((string)$sv) ?></code>
            <?php endforeach; ?>
            <span class="muted"><?= te('ai_employees.qa.secrets_hint') ?></span>
          </p>
        <?php endif; ?>
        <?php if ($isolation !== []): ?>
          <details class="muted">
            <summary><?= te('ai_employees.qa.isolation') ?></summary>
            <pre class="ai-emp-qa-tool-log"><?= e(json_encode($isolation, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?: '') ?></pre>
          </details>
        <?php endif; ?>
        <?php if ((string)$session['STATUS'] === 'open'): ?>
          <form method="post" action="/ai-employees/<?= (int)$id ?>/qa/<?= (int)$session['ID'] ?>" class="page-actions">
            <input type="hidden" name="action" value="fire_deferred">
            <button class="btn-secondary" type="submit"><?= te('ai_employees.qa.fire_deferred') ?></button>
          </form>
        <?php endif; ?>
      </div>
    <?php endif; ?>
    <div class="ai-emp-qa-thread">
      <?php foreach ($messages as $m): ?>
        <div class="ai-emp-qa-msg role-<?= e((string)$m['ROLE']) ?>">
          <strong><?= e((string)$m['ROLE']) ?></strong>
          <?php if ((int)$m['LATENCY_MS'] > 0): ?>
            <span class="muted"><?= te('ai_employees.qa.latency') ?>: <?= (int)$m['LATENCY_MS'] ?> ms</span>
          <?php endif; ?>
          <div><?= e_nl((string)$m['BODY_MD']) ?></div>
          <?php
            $toolLogRaw = trim((string)($m['TOOL_LOG_JSON'] ?? ''));
            $toolLog = $toolLogRaw !== '' ? json_decode($toolLogRaw, true) : null;
          ?>
          <?php if (is_array($toolLog)): ?>
            <details class="muted">
              <summary><?= te('ai_employees.qa.tool_log') ?></summary>
              <pre class="ai-emp-qa-tool-log"><?= e(json_encode($toolLog, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?: $toolLogRaw) ?></pre>
            </details>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
      <?php if ($messages === []): ?><p class="muted"><?= te('ai_employees.qa.empty') ?></p><?php endif; ?>
    </div>
    <?php if ((string)$session['STATUS'] === 'open'): ?>
      <form method="post" action="/ai-employees/<?= (int)$id ?>/qa/<?= (int)$session['ID'] ?>" class="form-grid form-wide">
        <input type="hidden" name="action" value="send">
        <label class="wide"><?= te('ai_employees.qa.message') ?>
          <textarea name="text" rows="4" required></textarea>
        </label>
        <div class="page-actions"><button class="btn-primary" type="submit"><?= te('ai_employees.qa.send') ?></button></div>
      </form>
      <form method="post" action="/ai-employees/<?= (int)$id ?>/qa/<?= (int)$session['ID'] ?>" class="form-grid">
        <input type="hidden" name="action" value="finish">
        <label><?= te('ai_employees.qa.score') ?>
          <input type="number" name="score" min="1" max="5" value="3">
        </label>
        <label class="wide"><?= te('ai_employees.qa.notes') ?>
          <textarea name="notes" rows="3"></textarea>
        </label>
        <div class="page-actions"><button class="btn-secondary" type="submit"><?= te('ai_employees.qa.finish') ?></button></div>
      </form>
    <?php else: ?>
      <p><?= te('ai_employees.qa.score') ?>: <?= (int)$session['SCORE'] ?></p>
      <div class="muted"><?= e_nl((string)($session['NOTES_MD'] ?? '')) ?></div>
    <?php endif; ?>
  <?php endif; ?>

  <h2><?= te('ai_employees.tab.qa') ?></h2>
  <div class="table-wrap">
    <table class="data">
      <thead><tr>
        <th>ID</th>
        <th><?= te('ai_employees.qa.status') ?></th>
        <th><?= te('ai_employees.qa.score') ?></th>
        <th></th>
      </tr></thead>
      <tbody>
      <?php foreach ($sessions as $s): ?>
        <tr>
          <td>#<?= (int)$s['ID'] ?> <?= e((string)$s['TITLE']) ?></td>
          <td><?= e((string)$s['STATUS']) ?></td>
          <td><?= (int)$s['SCORE'] ?></td>
          <td><a href="/ai-employees/<?= (int)$id ?>/qa/<?= (int)$s['ID'] ?>"><?= te('ai_employees.qa.open') ?></a></td>
        </tr>
      <?php endforeach; ?>
      <?php if ($sessions === []): ?>
        <tr><td colspan="4" class="muted"><?= te('ai_employees.qa.empty') ?></td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
</section>
