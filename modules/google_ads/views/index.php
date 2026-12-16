<?php
declare(strict_types=1);
/** @var bool $canAdmin */
/** @var bool $canSettings */
/** @var array $accounts */
/** @var string $ingestUrl */
/** @var bool $secretSet */
/** @var string $defaultCurrency */
/** @var bool $schemaReady */
$fmtDt = static function (int $ts): string {
    return $ts > 0 ? date('Y-m-d H:i', $ts) : '—';
};
?>
<div class="page-head">
    <h1><?= te('google_ads.title') ?></h1>
    <?php if ($canSettings): ?>
        <div class="page-actions">
            <a class="btn" href="/google-ads/settings"><?= te('google_ads.menu.settings') ?></a>
        </div>
    <?php endif; ?>
</div>

<?php if (!$schemaReady): ?>
    <div class="card"><p><?= te('google_ads.schema_missing') ?></p></div>
<?php endif; ?>

<div class="card">
    <h2><?= te('google_ads.ingest.title') ?></h2>
    <p><strong><?= te('google_ads.ingest.endpoint') ?>:</strong> <code>POST <?= e($ingestUrl) ?></code></p>
    <p>
        <strong><?= te('google_ads.ingest.secret') ?>:</strong>
        <?= $secretSet ? te('google_ads.ingest.secret_set') : te('google_ads.ingest.secret_missing') ?>
    </p>
    <p class="muted"><?= te('google_ads.ingest.hint') ?></p>
    <pre><code>{"account_id": "123-456-7890", "year_month": "2026-11", "spend": 1234.56, "clicks": 820, "impressions": 51000}</code></pre>
</div>

<?php if ($accounts === []): ?>
    <div class="card"><p><?= te('google_ads.no_account') ?></p></div>
<?php endif; ?>

<?php foreach ($accounts as $a): $aid = (int)$a['id']; ?>
    <div class="card">
        <h2><?= e($a['name'] !== '' ? $a['name'] : $a['customer_id']) ?> <small><code><?= e($a['customer_id']) ?></code> · <?= e($a['currency']) ?></small></h2>
        <p>
            <strong><?= te('google_ads.last_ingest') ?>:</strong> <?= e($fmtDt((int)$a['last_ingest_at'])) ?>
            <?php if (!$a['enabled']): ?> · <em><?= te('google_ads.disabled') ?></em><?php endif; ?>
        </p>

        <table class="table">
            <thead>
                <tr>
                    <th><?= te('google_ads.col.month') ?></th>
                    <th><?= te('google_ads.col.spend') ?> (<?= e($a['currency']) ?>)</th>
                    <th><?= te('google_ads.col.clicks') ?></th>
                    <th><?= te('google_ads.col.impressions') ?></th>
                    <th><?= te('google_ads.col.cpc') ?></th>
                    <th><?= te('google_ads.col.source') ?></th>
                    <th><?= te('google_ads.col.synced') ?></th>
                    <?php if ($canAdmin): ?><th></th><?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php if ($a['months'] === []): ?>
                    <tr><td colspan="8"><?= te('google_ads.no_months') ?></td></tr>
                <?php endif; ?>
                <?php foreach ($a['months'] as $m): ?>
                    <tr>
                        <td><code><?= e($m['year_month']) ?></code></td>
                        <td><?= e(number_format((float)$m['spend'], 2, '.', ' ')) ?></td>
                        <td><?= (int)$m['clicks'] ?></td>
                        <td><?= (int)$m['impressions'] ?></td>
                        <td><?= $m['clicks'] > 0 ? e(number_format($m['spend'] / $m['clicks'], 2, '.', ' ')) : '—' ?></td>
                        <td><?= e($m['source']) ?></td>
                        <td><?= e($fmtDt((int)$m['synced_at'])) ?></td>
                        <?php if ($canAdmin): ?>
                            <td>
                                <form method="post" action="/google-ads" style="display:inline" onsubmit="return confirm(<?= tj('google_ads.confirm_delete_month') ?>)">
                                    <input type="hidden" name="action" value="delete_month">
                                    <input type="hidden" name="account_id" value="<?= $aid ?>">
                                    <input type="hidden" name="year_month" value="<?= e($m['year_month']) ?>">
                                    <button class="btn btn-sm" type="submit"><?= te('google_ads.delete') ?></button>
                                </form>
                            </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <?php if ($canAdmin): ?>
            <h3><?= te('google_ads.manual_title') ?></h3>
            <form method="post" action="/google-ads" class="form-row">
                <input type="hidden" name="action" value="save_month">
                <input type="hidden" name="account_id" value="<?= $aid ?>">
                <label><?= te('google_ads.col.month') ?> <input type="month" name="year_month" required></label>
                <label><?= te('google_ads.col.spend') ?> <input type="text" name="spend" inputmode="decimal" required></label>
                <label><?= te('google_ads.col.clicks') ?> <input type="number" name="clicks" min="0" value="0"></label>
                <label><?= te('google_ads.col.impressions') ?> <input type="number" name="impressions" min="0" value="0"></label>
                <button class="btn" type="submit"><?= te('google_ads.save') ?></button>
            </form>

            <h3><?= te('google_ads.edit_account') ?></h3>
            <form method="post" action="/google-ads" class="form-row">
                <input type="hidden" name="action" value="save_account">
                <input type="hidden" name="id" value="<?= $aid ?>">
                <label><?= te('google_ads.field.customer_id') ?> <input type="text" name="customer_id" value="<?= e($a['customer_id']) ?>" required></label>
                <label><?= te('google_ads.field.name') ?> <input type="text" name="name" value="<?= e($a['name']) ?>"></label>
                <label><?= te('google_ads.field.currency') ?> <input type="text" name="currency" maxlength="3" value="<?= e($a['currency']) ?>"></label>
                <label><input type="checkbox" name="enabled" value="1" <?= $a['enabled'] ? 'checked' : '' ?>> <?= te('google_ads.field.enabled') ?></label>
                <button class="btn" type="submit"><?= te('google_ads.save') ?></button>
            </form>
            <form method="post" action="/google-ads" onsubmit="return confirm(<?= tj('google_ads.confirm_delete_account') ?>)">
                <input type="hidden" name="action" value="delete_account">
                <input type="hidden" name="account_id" value="<?= $aid ?>">
                <button class="btn btn-danger" type="submit"><?= te('google_ads.remove') ?></button>
            </form>
        <?php endif; ?>
    </div>
<?php endforeach; ?>

<?php if ($canAdmin): ?>
    <div class="card">
        <h2><?= te('google_ads.add_title') ?></h2>
        <p class="muted"><?= te('google_ads.add_hint') ?></p>
        <form method="post" action="/google-ads" class="form-row">
            <input type="hidden" name="action" value="save_account">
            <label><?= te('google_ads.field.customer_id') ?> <input type="text" name="customer_id" placeholder="123-456-7890" required></label>
            <label><?= te('google_ads.field.name') ?> <input type="text" name="name"></label>
            <label><?= te('google_ads.field.currency') ?> <input type="text" name="currency" maxlength="3" value="<?= e($defaultCurrency) ?>"></label>
            <button class="btn btn-primary" type="submit"><?= te('google_ads.add') ?></button>
        </form>
    </div>
<?php endif; ?>
