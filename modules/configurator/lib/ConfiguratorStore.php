<?php
declare(strict_types=1);

/**
 * The chosen scope of a lead / deal: one JSON value in `base_crm_deals.configurator_json`.
 * Only the picks are stored; dependencies, queues of dependants and the rollout plan are
 * computed from the live catalog on every read.
 */
final class ConfiguratorStore
{
    public const ORIGIN_SITE = 'site';
    public const ORIGIN_MANAGER = 'manager';
    public const ORIGIN_CLIENT = 'client';

    public const OTHER_MAX = 2000;

    public static function ready(): bool
    {
        return ConfiguratorSchema::dealReady();
    }

    public static function dealExists(int $dealId): bool
    {
        if ($dealId < 1 || !Database::tableExists(ConfiguratorSchema::DEAL_TABLE)) {
            return false;
        }
        $st = Database::pdo()->prepare('SELECT 1 FROM base_crm_deals WHERE id = ? LIMIT 1');
        $st->execute([$dealId]);

        return (bool)$st->fetchColumn();
    }

    /**
     * @return array{v:int,industry:string,origin:string,items:array<string,string>,other:string,rev:int,updated_at:int,updated_by:int}|null
     */
    public static function get(int $dealId): ?array
    {
        if ($dealId < 1 || !self::ready()) {
            return null;
        }
        $st = Database::pdo()->prepare('SELECT configurator_json FROM base_crm_deals WHERE id = ? LIMIT 1');
        $st->execute([$dealId]);
        $raw = $st->fetchColumn();
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $data = json_decode($raw, true);

        return is_array($data) ? self::normalize($data) : null;
    }

    /**
     * @param array<string,mixed> $input `industry`, `items`, `other`
     * @return array{saved:array<string,mixed>,changes:list<string>}
     */
    public static function save(int $dealId, array $input, string $origin, int $userId = 0): array
    {
        if (!self::ready() || !self::dealExists($dealId)) {
            throw new RuntimeException('configurator: deal storage is not ready');
        }
        $catalog = ConfiguratorCatalog::current();
        $prev = self::get($dealId);
        $next = self::normalize([
            'industry' => ConfiguratorIndustries::clean((string)($input['industry'] ?? '')),
            'origin' => $origin,
            'items' => ConfiguratorEngine::cleanItems($catalog, $input['items'] ?? []),
            'other' => (string)($input['other'] ?? ''),
            'rev' => $prev['rev'] ?? 1,
            'updated_at' => time(),
            'updated_by' => $userId,
        ]);
        self::write($dealId, $next);

        return ['saved' => $next, 'changes' => self::changes($catalog, $prev, $next)];
    }

    /** New link generation: every link sent before stops working. */
    public static function rotate(int $dealId): int
    {
        $data = self::get($dealId) ?? self::normalize(['origin' => self::ORIGIN_MANAGER]);
        $data['rev']++;
        self::write($dealId, $data);

        return $data['rev'];
    }

    /** Link generation of a deal (1 until a configuration exists). */
    public static function rev(int $dealId): int
    {
        return (int)(self::get($dealId)['rev'] ?? 1);
    }

    /**
     * @param array<string,mixed> $data
     * @return array{v:int,industry:string,origin:string,items:array<string,string>,other:string,rev:int,updated_at:int,updated_by:int}
     */
    public static function normalize(array $data): array
    {
        $items = [];
        foreach (is_array($data['items'] ?? null) ? $data['items'] : [] as $id => $queue) {
            if (is_string($id) && preg_match('/^[a-z][a-z0-9_]*$/', $id) && in_array($queue, ConfiguratorEngine::QUEUES, true)) {
                $items[$id] = (string)$queue;
            }
        }
        $origin = (string)($data['origin'] ?? '');
        $other = trim((string)($data['other'] ?? ''));
        if (function_exists('mb_substr')) {
            $other = mb_substr($other, 0, self::OTHER_MAX);
        }

        return [
            'v' => 1,
            'industry' => preg_match('/^[a-z][a-z0-9_]{1,31}$/', (string)($data['industry'] ?? '')) ? (string)$data['industry'] : '',
            'origin' => in_array($origin, [self::ORIGIN_SITE, self::ORIGIN_MANAGER, self::ORIGIN_CLIENT], true) ? $origin : self::ORIGIN_SITE,
            'items' => $items,
            'other' => $other,
            'rev' => max(1, (int)($data['rev'] ?? 1)),
            'updated_at' => max(0, (int)($data['updated_at'] ?? 0)),
            'updated_by' => max(0, (int)($data['updated_by'] ?? 0)),
        ];
    }

    /** @param array<string,mixed> $data */
    private static function write(int $dealId, array $data): void
    {
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $st = Database::pdo()->prepare('UPDATE base_crm_deals SET configurator_json = ? WHERE id = ?');
        $st->execute([$json === false ? null : $json, $dealId]);
    }

    /**
     * Human lines for the deal timeline: what moved between queues.
     *
     * @param array{modules:array<string,array<string,mixed>>} $catalog
     * @param array<string,mixed>|null $prev
     * @param array<string,mixed> $next
     * @return list<string>
     */
    private static function changes(array $catalog, ?array $prev, array $next): array
    {
        $before = is_array($prev['items'] ?? null) ? $prev['items'] : [];
        $after = $next['items'];
        $out = [];
        foreach ($after as $id => $queue) {
            $was = (string)($before[$id] ?? '');
            if ($was === $queue) {
                continue;
            }
            $title = (string)($catalog['modules'][$id]['title'] ?? $id);
            $out[] = $was === ''
                ? $title . ': ' . t('configurator.queue.' . $queue)
                : $title . ': ' . t('configurator.queue.' . $was) . ' → ' . t('configurator.queue.' . $queue);
        }
        foreach ($before as $id => $was) {
            if (!isset($after[$id])) {
                $out[] = (string)($catalog['modules'][$id]['title'] ?? $id) . ': ' . t('configurator.queue.' . $was) . ' → ' . t('configurator.queue.unset');
            }
        }
        if ((string)($prev['other'] ?? '') !== $next['other'] && $next['other'] !== '') {
            $out[] = t('configurator.other') . ': ' . $next['other'];
        }

        return $out;
    }
}
