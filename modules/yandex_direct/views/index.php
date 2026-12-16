<?php
declare(strict_types=1);
/** @var bool $canAdmin */
/** @var array $accounts */
/** @var bool $schemaReady */
$fmtDt = static function (int $ts): string {
    return $ts > 0 ? date('Y-m-d H:i', $ts) : '—';
};
?>
<div class="page-head">
    <h1><?= te('yandex_direct.title') ?></h1>
    <?php if ($canAdmin && $accounts !== []): ?>
        <div class="page-actions">
            <form method="post" action="/yandex-direct" style="display:inline">
                <input type="hidden" name="action" value="sync">
                <button class="btn btn-primary" type="submit"><?= te('yandex_direct.sync_now') ?></button>
            </form>
        </div>
    <?php endif; ?>
</div>

<?php if (!$schemaReady): ?>
    <div class="card"><p><?= te('yandex_direct.schema_missing') ?></p></div>
<?php endif; ?>

<?php if ($accounts === []): ?>
    <div class="card"><p><?= te('yandex_direct.no_account') ?></p></div>
<?php endif; ?>

<?php foreach ($accounts as $a): $aid = (int)$a['id']; ?>
    <div class="card">
        <h2><?= e($a['name'] !== '' ? $a['name'] : $a['login']) ?> <small><code><?= e($a['login']) ?></code> · <?= e($a['currency']) ?></small></h2>
        <p>
            <strong><?= te('yandex_direct.token') ?>:</strong>
            <?= $a['token_set'] ? te('yandex_direct.token_set') : te('yandex_direct.token_missing') ?>
            · <strong><?= te('yandex_direct.last_sync') ?>:</strong> <?= e($fmtDt((int)$a['last_sync_at'])) ?>
            <?php if ($a['last_sync_msg'] !== ''): ?>(<?= e($a['last_sync_msg']) ?>)<?php endif; ?>
            <?php if (!$a['enabled']): ?> · <em><?= te('yandex_direct.disabled') ?></em><?php endif; ?>
        </p>

        <table class="table">
            <thead>
                <tr>
                    <th><?= te('yandex_direct.col.month') ?></th>
                    <th><?= te('yandex_direct.col.spend') ?> (<?= e($a['currency']) ?>)</th>
                    <th><?= te('yandex_direct.col.clicks') ?></th>
                    <th><?= te('yandex_direct.col.impressions') ?></th>
                    <th><?= te('yandex_direct.col.cpc') ?></th>
                    <th><?= te('yandex_direct.col.source') ?></th>
                    <th><?= te('yandex_direct.col.synced') ?></th>
                    <?php if ($canAdmin): ?><th></th><?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php if ($a['months'] === []): ?>
                    <tr><td colspan="8"><?= te('yandex_direct.no_months') ?></td></tr>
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
                                <form method="post" action="/yandex-direct" style="display:inline" onsubmit="return confirm(<?= tj('yandex_direct.confirm_delete_month') ?>)">
                                    <input type="hidden" name="action" value="delete_month">
                                    <input type="hidden" name="account_id" value="<?= $aid ?>">
                                    <input type="hidden" name="year_month" value="<?= e($m['year_month']) ?>">
                                    <button class="btn btn-sm" type="submit"><?= te('yandex_direct.delete') ?></button>
                                </form>
                            </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <?php if ($canAdmin): ?>
            <h3><?= te('yandex_direct.manual_title') ?></h3>
            <form method="post" action="/yandex-direct" class="form-row">
                <input type="hidden" name="action" value="save_month">
                <input type="hidden" name="account_id" value="<?= $aid ?>">
                <label><?= te('yandex_direct.col.month') ?> <input type="month" name="year_month" required></label>
                <label><?= te('yandex_direct.col.spend') ?> <input type="text" name="spend" inputmode="decimal" required></label>
                <label><?= te('yandex_direct.col.clicks') ?> <input type="number" name="clicks" min="0" value="0"></label>
                <label><?= te('yandex_direct.col.impressions') ?> <input type="number" name="impressions" min="0" value="0"></label>
                <button class="btn" type="submit"><?= te('yandex_direct.save') ?></button>
            </form>

            <h3><?= te('yandex_direct.csv_title') ?></h3>
            <p class="muted"><?= te('yandex_direct.csv_hint') ?></p>
            <form method="post" action="/yandex-direct" enctype="multipart/form-data">
                <input type="hidden" name="action" value="import_csv">
                <input type="hidden" name="account_id" value="<?= $aid ?>">
                <div class="form-group"><textarea name="csv" rows="4" placeholder="2026-11;12345.67;820;51000"></textarea></div>
                <div class="form-group"><input type="file" name="csv_file" accept=".csv,.tsv,.txt,text/plain,text/csv"></div>
                <button class="btn" type="submit"><?= te('yandex_direct.csv_import') ?></button>
            </form>

            <h3><?= te('yandex_direct.edit_account') ?></h3>
            <form method="post" action="/yandex-direct" class="form-row">
                <input type="hidden" name="action" value="save_account">
                <input type="hidden" name="id" value="<?= $aid ?>">
                <label><?= te('yandex_direct.field.login') ?> <input type="text" name="login" value="<?= e($a['login']) ?>" required></label>
                <label><?= te('yandex_direct.field.name') ?> <input type="text" name="name" value="<?= e($a['name']) ?>"></label>
                <label><?= te('yandex_direct.field.currency') ?> <input type="text" name="currency" maxlength="3" value="<?= e($a['currency']) ?>"></label>
                <label><?= te('yandex_direct.field.token') ?> <input type="password" name="token" value="" autocomplete="new-password" placeholder="<?= te('yandex_direct.token_keep') ?>"></label>
                <label><input type="checkbox" name="enabled" value="1" <?= $a['enabled'] ? 'checked' : '' ?>> <?= te('yandex_direct.field.enabled') ?></label>
                <button class="btn" type="submit"><?= te('yandex_direct.save') ?></button>
            </form>
            <form method="post" action="/yandex-direct" onsubmit="return confirm(<?= tj('yandex_direct.confirm_delete_account') ?>)">
                <input type="hidden" name="action" value="delete_account">
                <input type="hidden" name="account_id" value="<?= $aid ?>">
                <button class="btn btn-danger" type="submit"><?= te('yandex_direct.disconnect') ?></button>
            </form>
        <?php endif; ?>
    </div>
<?php endforeach; ?>

<?php if ($canAdmin): ?>
    <div class="card">
        <h2><?= te('yandex_direct.connect_title') ?></h2>
        <p class="muted"><?= te('yandex_direct.connect_hint') ?></p>
        <form method="post" action="/yandex-direct" class="form-row">
            <input type="hidden" name="action" value="save_account">
            <label><?= te('yandex_direct.field.login') ?> <input type="text" name="login" required></label>
            <label><?= te('yandex_direct.field.name') ?> <input type="text" name="name"></label>
            <label><?= te('yandex_direct.field.currency') ?> <input type="text" name="currency" maxlength="3" value="RUB"></label>
            <label><?= te('yandex_direct.field.token') ?> <input type="password" name="token" value="" autocomplete="new-password"></label>
            <button class="btn btn-primary" type="submit"><?= te('yandex_direct.connect') ?></button>
        </form>
    </div>
<?php endif; ?>
