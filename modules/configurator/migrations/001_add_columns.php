<?php
declare(strict_types=1);

/**
 * No own tables. Two additive columns on tables of other modules (not owned, never dropped):
 *   base_crm_deals.configurator_json — the chosen scope of a lead / deal;
 *   base_site_hosts.configurator     — the widget switch of a storefront host.
 * A table that does not exist yet is skipped; the column is then added on first use.
 */
return static function (PDO $pdo): void {
    require_once dirname(__DIR__) . '/lib/ConfiguratorSchema.php';
    ConfiguratorSchema::ensure($pdo);
};
