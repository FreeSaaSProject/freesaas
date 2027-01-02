<?php
declare(strict_types=1);

/**
 * News left core. Existing databases already have base_news and must keep the feed on.
 * A fresh install without that table does not enable the module here.
 * Only an absent [modules] news key is written; an explicit 0 or 1 is left alone.
 */
return static function (PDO $pdo): void {
    if (!Database::tableExists('base_news')) {
        return;
    }
    $mods = Config::section('modules');
    if (array_key_exists('news', $mods)) {
        return;
    }
    Config::setModuleEnabled('news', true);
    error_log('[core/034] enabled news because base_news already exists');
};
