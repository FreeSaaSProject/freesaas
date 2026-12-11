<?php
declare(strict_types=1);
/** @var bool $canEdit */
/** @var array $branchesList */
/** @var array $savedBranches */
/** @var array $products */
/** @var array $serviceMap */
/** @var array $logs */
?>
<div class="page-head">
    <h1><?= te('twogis.status.title') ?></h1>
    <div class="page-actions">
        <a class="btn" href="/twogis/export.csv"><?= te('twogis.status.export_csv') ?></a>
        <a class="btn" href="<?= e(TwogisConfig::feedUrl(0)) ?>" target="_blank" rel="noopener"><?= te('twogis.status.open_feed') ?></a>
        <?php if ($canEdit): ?>
            <form method="post" action="/twogis" style="display:inline">
                <input type="hidden" name="action" value="ping">
                <button class="btn" type="submit"><?= te('twogis.status.ping') ?></button>
            </form>
            <form method="post" action="/twogis" style="display:inline">
                <input type="hidden" name="action" value="push_schedule">
                <button class="btn" type="submit"><?= te('twogis.status.push_schedule') ?></button>
            </form>
        <?php endif; ?>
    </div>
</div>

<div class="card">
    <p><strong><?= te('twogis.status.mode') ?>:</strong> <code><?= e(TwogisConfig::mode()) ?></code></p>
    <p><strong><?= te('twogis.status.feed_url') ?>:</strong> <code><?= e(TwogisConfig::feedUrl(0)) ?></code></p>
    <p><strong><?= te('twogis.status.booking_url') ?>:</strong> <code><?= e(TwogisConfig::bookingUrl(0)) ?></code></p>
</div>

<div class="card">
    <h2><?= te('twogis.status.branches_title') ?></h2>
    <?php foreach ($branchesList as $b):
        $bid = (int)$b['id'];
        $cur = $savedBranches[$bid] ?? [];
    ?>
        <form method="post" action="/twogis" class="form-row" style="margin-bottom:12px;padding-bottom:12px;border-bottom:1px solid var(--border,#ddd)">
            <input type="hidden" name="action" value="save_branch">
            <input type="hidden" name="branch_id" value="<?= $bid ?>">
            <div><strong><?= e((string)$b['name']) ?></strong> — <code><?= e(TwogisConfig::feedUrl($bid)) ?></code></div>
            <label><?= te('twogis.status.firm_id') ?> <input type="text" name="firm_id" value="<?= e((string)($cur['FIRM_ID'] ?? '')) ?>"></label>
            <label><?= te('twogis.status.map_url') ?> <input type="url" name="map_url" value="<?= e((string)($cur['MAP_URL'] ?? '')) ?>"></label>
            <label><?= te('twogis.status.booking_override') ?> <input type="url" name="booking_url_override" value="<?= e((string)($cur['BOOKING_URL_OVERRIDE'] ?? '')) ?>"></label>
            <label><?= te('twogis.status.widget_html') ?> <input type="text" name="widget_html" value="<?= e((string)($cur['WIDGET_HTML'] ?? '')) ?>"></label>
            <label><input type="checkbox" name="enabled" value="1" <?= !isset($cur['ENABLED']) || !empty($cur['ENABLED']) ? 'checked' : '' ?>> <?= te('twogis.status.enabled') ?></label>
            <?php if ($canEdit): ?>
                <button class="btn" type="submit"><?= te('twogis.status.save_branch') ?></button>
            <?php endif; ?>
        </form>
    <?php endforeach; ?>
</div>

<div class="card">
    <h2><?= te('twogis.status.services_title') ?></h2>
    <table class="table">
        <thead>
            <tr>
                <th><?= te('twogis.status.service_name') ?></th>
                <th><?= te('twogis.status.service_price') ?></th>
                <th><?= te('twogis.status.service_export') ?></th>
                <th><?= te('twogis.status.service_custom_title') ?></th>
                <th><?= te('twogis.status.service_external_id') ?></th>
                <th></th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($products as $p):
                $pid = (int)$p['ID'];
                $cfg = $serviceMap[$pid] ?? [];
                $exported = !isset($cfg['EXPORT_ENABLED']) || (int)$cfg['EXPORT_ENABLED'] === 1;
            ?>
                <tr>
                    <td><?= e((string)$p['NAME']) ?></td>
                    <td><?= e((string)$p['PRICE']) ?></td>
                    <td colspan="4">
                        <form method="post" action="/twogis" style="display:flex;gap:8px;align-items:center">
                            <input type="hidden" name="action" value="save_service">
                            <input type="hidden" name="product_id" value="<?= $pid ?>">
                            <input type="checkbox" name="export_enabled" value="1" <?= $exported ? 'checked' : '' ?>>
                            <input type="text" name="custom_title" value="<?= e((string)($cfg['CUSTOM_TITLE'] ?? '')) ?>" placeholder="<?= e((string)$p['NAME']) ?>">
                            <input type="text" name="external_id" value="<?= e((string)($cfg['EXTERNAL_SERVICE_ID'] ?? '')) ?>">
                            <?php if ($canEdit): ?>
                                <button class="btn btn-sm" type="submit"><?= te('twogis.status.save_service') ?></button>
                            <?php endif; ?>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>

<div class="card">
    <h2><?= te('twogis.status.log_title') ?></h2>
    <?php if ($logs === []): ?>
        <p><?= te('twogis.status.log_empty') ?></p>
    <?php else: ?>
        <table class="table">
            <tbody>
                <?php foreach ($logs as $l): ?>
                    <tr>
                        <td><?= e(date('Y-m-d H:i:s', (int)$l['CREATED_AT'])) ?></td>
                        <td><code><?= e((string)$l['KIND']) ?></code></td>
                        <td><?= !empty($l['OK']) ? 'OK' : 'ERR' ?></td>
                        <td><?= e((string)$l['MESSAGE']) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>
