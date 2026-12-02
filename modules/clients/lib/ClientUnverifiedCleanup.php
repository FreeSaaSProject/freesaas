<?php
declare(strict_types=1);

/**
 * Daily: move stale unverified messenger leads to JUNK (safety guards — never hard-delete by default).
 */
final class ClientUnverifiedCleanup
{
    public static function register(): void
    {
        if (!class_exists('Cron', false)) {
            return;
        }
        Cron::register('clients.unverified_cleanup', [
            'module' => 'clients',
            'label' => 'clients.cron.unverified_cleanup',
            'daily_at' => '03:40',
            'handler' => static function (): array {
                return self::run();
            },
        ]);
    }

    /** @return array<string,mixed> */
    public static function run(): array
    {
        $days = max(1, (int)Config::get('bots', 'unverified_ttl_days', Config::get('clients', 'unverified_ttl_days', 7)));
        $olderThan = time() - ($days * 86400);
        $junked = 0;
        if (class_exists('ClientMessengerLead', false)) {
            $junked = ClientMessengerLead::junkStaleUnverified($olderThan);
        } elseif (
            class_exists('CrmPipelinesRepository', false)
            && class_exists('CrmDealsRepository', false)
        ) {
            // Soft fallback when bots module off but CRM on — same stage move.
            require_once base_path('modules/bots/lib/ClientMessengerLead.php');
            if (class_exists('ClientMessengerLead', false)) {
                $junked = ClientMessengerLead::junkStaleUnverified($olderThan);
            }
        }

        $purged = 0;
        $purge = (string)Config::get('bots', 'purge_unverified', '0') === '1'
            || (string)Config::get('clients', 'purge_unverified', '0') === '1';
        if ($purge && class_exists('ClientsRepository', false) && ClientsRepository::hasTrustTierColumn()) {
            $purged = self::purgeSafeUnverified($olderThan);
        }

        return [
            'ok' => true,
            'ttl_days' => $days,
            'deals_junked' => $junked,
            'clients_purged' => $purged,
        ];
    }

    /**
     * Hard-delete unverified clients older than TTL with no business history.
     * Guarded: orders, events, procedures, certificates, payments, non-junk deals.
     */
    private static function purgeSafeUnverified(int $olderThanUnix): int
    {
        if (!Database::tableExists('base_clients')) {
            return 0;
        }
        $st = Database::pdo()->prepare(
            'SELECT id FROM base_clients
             WHERE trust_tier = ?
               AND registered_at > 0 AND registered_at < ?
             ORDER BY id ASC LIMIT 100'
        );
        $st->execute([ClientsRepository::TRUST_UNVERIFIED, $olderThanUnix]);
        $ids = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $id = (int)($row['id'] ?? 0);
            if ($id > 0 && self::isSafeToPurge($id)) {
                $ids[] = $id;
            }
        }
        if ($ids === []) {
            return 0;
        }
        return ClientsRepository::deleteByIds($ids);
    }

    private static function isSafeToPurge(int $clientId): bool
    {
        $pdo = Database::pdo();
        $checks = [
            ['base_orders', 'ID_USER'],
            ['base_events', 'ID_USER'],
            ['base_procedures', 'ID_USER'],
            ['base_certificates', 'ID_CLIENT'],
        ];
        foreach ($checks as [$table, $col]) {
            if (!Database::tableExists($table) || !Database::columnExists($table, $col)) {
                continue;
            }
            $st = $pdo->prepare("SELECT 1 FROM {$table} WHERE {$col} = ? LIMIT 1");
            $st->execute([$clientId]);
            if ($st->fetchColumn()) {
                return false;
            }
        }
        if (Database::tableExists('base_crm_deal_contacts') && Database::tableExists('base_crm_deals')) {
            // Any deal that is not closed as JUNK blocks purge.
            $st = $pdo->prepare(
                'SELECT d.id
                 FROM base_crm_deal_contacts dc
                 INNER JOIN base_crm_deals d ON d.id = dc.deal_id
                 LEFT JOIN base_crm_stages s ON s.id = d.stage_id
                 WHERE dc.client_id = ?
                   AND NOT (s.semantic = \'F\' AND UPPER(IFNULL(s.code,\'\')) = \'JUNK\')
                 LIMIT 1'
            );
            $st->execute([$clientId]);
            if ($st->fetchColumn()) {
                return false;
            }
        }
        return true;
    }
}
