<?php
declare(strict_types=1);

/**
 * CRM reports its own staff actions to the activity journal.
 * External sync writes are not staff actions.
 */
final class CrmActivity
{
    public static function register(): void
    {
        EventBus::on('crm.deal.created', static function ($p) {
            self::recordDeal($p, 'create');
            return $p;
        });
        EventBus::on('crm.deal.updated', static function ($p) {
            self::recordDeal($p, 'update');
            return $p;
        });
        EventBus::on('crm.deal.stage_changed', static function ($p) {
            if (is_array($p) && !self::external($p)) {
                self::emit('crm', 'deal', 'status_change', (int)($p['deal_id'] ?? $p['id'] ?? 0));
            }
            return $p;
        });
        EventBus::on('crm.deal.deleted', static function ($p) {
            self::recordDeal($p, 'delete');
            return $p;
        });
        EventBus::on('crm.company.created', static function ($p) {
            self::recordCompany($p, 'create');
            return $p;
        });
        EventBus::on('crm.company.updated', static function ($p) {
            self::recordCompany($p, 'update');
            return $p;
        });
        EventBus::on('crm.company.deleted', static function ($p) {
            self::recordCompany($p, 'delete');
            return $p;
        });
        EventBus::on('crm.note.created', static function ($p) {
            if (!is_array($p) || self::external($p)) {
                return $p;
            }
            $ent = (string)($p['entity'] ?? '');
            $eid = (int)($p['entity_id'] ?? 0);
            if ($ent === 'deal' && $eid > 0) {
                self::emit('crm', 'deal', 'comment', $eid);
            } elseif ($ent === 'company' && $eid > 0) {
                self::emit('crm', 'company', 'comment', $eid);
            } elseif ($ent === 'contact' && $eid > 0) {
                self::emit('clients', 'client', 'comment', $eid);
            } else {
                self::emit('crm', 'note', 'create', (int)($p['id'] ?? 0));
            }
            return $p;
        });
        EventBus::on('activity.list_target', static function ($p) {
            if (!is_array($p) || (($p['module'] ?? '') !== '' && ($p['entity'] ?? '') !== '')) {
                return $p;
            }
            $list = (string)($p['list_id'] ?? '');
            if ($list === 'crm_deals') {
                $p['module'] = 'crm';
                $p['entity'] = 'deal';
            } elseif ($list === 'crm_companies') {
                $p['module'] = 'crm';
                $p['entity'] = 'company';
            } elseif ($list === 'crm_company_tags') {
                $p['module'] = 'crm';
                $p['entity'] = 'tag';
            }
            return $p;
        });
    }

    /** @param mixed $p */
    private static function recordDeal($p, string $op): void
    {
        if (!is_array($p) || self::external($p)) {
            return;
        }
        self::emit('crm', 'deal', $op, (int)($p['id'] ?? $p['deal_id'] ?? 0));
    }

    /** @param mixed $p */
    private static function recordCompany($p, string $op): void
    {
        if (!is_array($p) || self::external($p)) {
            return;
        }
        self::emit('crm', 'company', $op, (int)($p['id'] ?? 0));
    }

    /** @param array<string,mixed> $p */
    private static function external(array $p): bool
    {
        $origin = strtolower(trim((string)($p['_sync_origin'] ?? $p['origin'] ?? '')));

        return $origin !== '' && $origin !== 'local' && $origin !== 'crm';
    }

    private static function emit(string $module, string $entity, string $op, int $id): void
    {
        if ($id < 1 && $op !== 'create') {
            return;
        }
        EventBus::emit('activity.record', [
            'module' => $module,
            'entity' => $entity,
            'op' => $op,
            'entity_id' => max(0, $id),
        ]);
    }
}
