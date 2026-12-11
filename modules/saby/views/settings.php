<?php
declare(strict_types=1);
/** @var array<string, mixed> $cfg */
/** @var bool $configured */
/** @var array{active:int, total:int} $counts */
/** @var list<array<string, mixed>> $statuses */
?>
<div class="page-head">
    <h1><?= te('saby.settings.title') ?></h1>
    <div class="page-actions">
        <?php if ((int)$cfg['ticket_id'] > 0): ?>
            <a class="btn" href="/news/<?= (int)$cfg['ticket_id'] ?>"><?= e(t('saby.settings.ticket_open', ['id' => (int)$cfg['ticket_id']])) ?></a>
        <?php endif; ?>
        <?php if ($configured): ?>
            <form method="post" action="/saby/sync" style="display:inline">
                <button type="submit" class="btn btn-primary"><?= te('saby.settings.sync_now') ?></button>
            </form>
        <?php endif; ?>
    </div>
</div>

<div class="card">
    <?php if (!$configured): ?>
        <p class="muted"><?= te('saby.settings.not_configured') ?></p>
    <?php else: ?>
        <p><?= e(t('saby.settings.stats', ['active' => $counts['active'], 'total' => $counts['total']])) ?></p>
        <?php if ($cfg['last_event_dt'] !== ''): ?>
            <p class="muted"><?= e(t('saby.settings.last_sync', ['dt' => $cfg['last_event_dt']])) ?></p>
        <?php endif; ?>
    <?php endif; ?>
</div>

<form method="post" action="/saby/settings" class="card form-grid">
    <input type="hidden" name="action" value="save">

    <h2><?= te('saby.settings.section.auth') ?></h2>
    <p class="muted"><?= te('saby.settings.section.auth_hint') ?></p>

    <details class="muted" style="margin-bottom:12px">
        <summary style="cursor:pointer"><?= te('saby.settings.guide.title') ?></summary>
        <ol style="margin:8px 0 6px 20px;line-height:1.5">
            <li><?= te('saby.settings.guide.step1') ?></li>
            <li><?= te('saby.settings.guide.step2') ?></li>
            <li><?= te('saby.settings.guide.step3') ?></li>
            <li><?= te('saby.settings.guide.step4') ?></li>
            <li><?= te('saby.settings.guide.step5') ?></li>
        </ol>
        <p style="margin:4px 0 0">
            <a href="https://saby.ru/help/integration/api/auth/add_app" target="_blank" rel="noopener"><?= te('saby.settings.guide.docs') ?></a>
        </p>
    </details>

    <label>
        <span><?= te('saby.settings.app_client_id') ?></span>
        <input type="text" name="app_client_id" value="<?= e((string)$cfg['app_client_id']) ?>" autocomplete="off">
    </label>

    <label>
        <span><?= te('saby.settings.app_secret') ?></span>
        <input type="password" name="app_secret" value="<?= e((string)$cfg['app_secret']) ?>" autocomplete="new-password">
    </label>

    <label>
        <span><?= te('saby.settings.secret_key') ?></span>
        <input type="password" name="secret_key" value="<?= e((string)$cfg['secret_key']) ?>" autocomplete="new-password">
    </label>
    <p class="muted"><?= te('saby.settings.secret_keep_hint') ?></p>

    <h2><?= te('saby.settings.section.employee') ?></h2>
    <p class="muted"><?= te('saby.settings.employee_hint') ?></p>

    <label>
        <span><?= te('saby.settings.employee_id') ?></span>
        <input type="text" name="employee_id" value="<?= e((string)$cfg['employee_id']) ?>">
    </label>

    <label>
        <span><?= te('saby.settings.employee_fio') ?></span>
        <input type="text" name="employee_fio" value="<?= e((string)$cfg['employee_fio']) ?>">
    </label>

    <h2><?= te('saby.settings.section.ticket') ?></h2>

    <label>
        <span><?= te('saby.settings.ticket_id') ?></span>
        <input type="number" min="0" name="ticket_id" value="<?= (int)$cfg['ticket_id'] ?>">
        <small class="muted"><?= te('saby.settings.ticket_id_hint') ?></small>
    </label>

    <label>
        <span><?= te('saby.settings.status_in_work') ?></span>
        <select name="status_in_work_id">
            <option value="0"><?= te('saby.settings.status_auto') ?></option>
            <?php foreach ($statuses as $st): ?>
                <option value="<?= (int)$st['ID'] ?>" <?= (int)$cfg['status_in_work_id'] === (int)$st['ID'] ? 'selected' : '' ?>>
                    <?= e((string)$st['NAME']) ?> (#<?= (int)$st['ID'] ?>)
                </option>
            <?php endforeach; ?>
        </select>
    </label>

    <label>
        <span><?= te('saby.settings.status_done') ?></span>
        <select name="status_done_id">
            <option value="0"><?= te('saby.settings.status_auto') ?></option>
            <?php foreach ($statuses as $st): ?>
                <option value="<?= (int)$st['ID'] ?>" <?= (int)$cfg['status_done_id'] === (int)$st['ID'] ? 'selected' : '' ?>>
                    <?= e((string)$st['NAME']) ?> (#<?= (int)$st['ID'] ?>)
                </option>
            <?php endforeach; ?>
        </select>
    </label>

    <label>
        <span><?= te('saby.settings.poll_minutes') ?></span>
        <input type="number" min="5" max="1440" name="poll_minutes" value="<?= (int)$cfg['poll_minutes'] ?>">
    </label>

    <div class="form-actions">
        <button type="submit" class="btn btn-primary"><?= te('saby.settings.save') ?></button>
    </div>
</form>
