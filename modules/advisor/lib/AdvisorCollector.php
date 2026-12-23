<?php
declare(strict_types=1);

/**
 * Merges the cheap live provider pass (`advisor.collect`) with the last recalc result and
 * applies snooze / hidden state. Knows nothing about concrete modules.
 */
final class AdvisorCollector
{
    /** @return list<array<string,mixed>> */
    public static function providerItems(): array
    {
        $payload = EventBus::emit('advisor.collect', ['items' => []]);
        return AdvisorItems::normalizeList(is_array($payload) ? ($payload['items'] ?? []) : [], 'advisor.collect');
    }

    /**
     * @param array{user_id?:int,caps?:bool,snooze?:bool} $opts
     * @return array{
     *   items:list<array<string,mixed>>, hidden:list<array<string,mixed>>, snoozed:list<array<string,mixed>>,
     *   counts:array<string,int>, status:string, recalc_ts:?int, health:array<string,mixed>, health_checks:list<array<string,string>>, coverage:array<string,mixed>
     * }
     */
    public static function build(array $opts = []): array
    {
        $userId = (int)($opts['user_id'] ?? 0);
        $applyCaps = !array_key_exists('caps', $opts) || !empty($opts['caps']);
        $applySnooze = !array_key_exists('snooze', $opts) || !empty($opts['snooze']);

        $deep = AdvisorRecalc::loadResult();
        $all = [];
        foreach (self::providerItems() as $it) {
            $all[$it['id']] = $it;
        }
        // Health is always live (one source for the header counts and the list), never from the recalc file.
        foreach (AdvisorItems::normalizeList(AdvisorHealth::items(), 'health') as $it) {
            $all[$it['id']] = $it;
        }
        foreach ($deep['items'] ?? [] as $it) {
            if (strpos((string)$it['id'], 'health:') === 0) {
                continue;
            }
            // A recalc result outlives module switches: drop items of modules that are off now.
            $owner = (string)$it['owner'];
            if ($owner !== 'core' && $owner !== 'advisor' && !ModuleManager::isEnabled($owner)) {
                continue;
            }
            if (!isset($all[$it['id']])) {
                $all[$it['id']] = $it;
            }
        }

        $hiddenMap = AdvisorStateRepository::hiddenMap();
        $snoozeMap = $applySnooze ? AdvisorStateRepository::snoozeMap($userId) : [];

        $visible = [];
        $hidden = [];
        $snoozed = [];
        foreach ($all as $it) {
            if ($applyCaps && $it['capability'] !== '' && !Auth::capability($it['capability'])) {
                continue;
            }
            $id = (string)$it['id'];
            // danger is never hidden: a hidden item that turns broken resurfaces by itself.
            if (isset($hiddenMap[$id]) && $it['hideable'] && $it['severity'] !== 'danger') {
                $it['hidden'] = $hiddenMap[$id];
                $hidden[] = $it;
                continue;
            }
            if ($it['severity'] !== 'ok' && isset($snoozeMap[$id])) {
                $it['snoozed_until'] = $snoozeMap[$id];
                $snoozed[] = $it;
                continue;
            }
            $visible[] = $it;
        }

        $counts = ['danger' => 0, 'warn' => 0, 'info' => 0, 'ok' => 0];
        foreach ($visible as $it) {
            $counts[$it['severity']]++;
        }
        $status = $counts['danger'] > 0 ? 'danger' : ($counts['warn'] > 0 ? 'warn' : ($counts['info'] > 0 ? 'info' : 'ok'));

        return [
            'items' => AdvisorItems::sort($visible),
            'hidden' => AdvisorItems::sort($hidden),
            'snoozed' => AdvisorItems::sort($snoozed),
            'counts' => $counts,
            'status' => $status,
            'recalc_ts' => $deep['ts'] ?? null,
            'health' => [
                'status' => (string)(AdvisorHealth::report()['status'] ?? ''),
                'summary' => (array)(AdvisorHealth::report()['summary'] ?? []),
            ],
            'health_checks' => AdvisorHealth::checks(),
            'coverage' => $deep['coverage'] ?? [],
        ];
    }

    /** Find one current item (any state) by id. */
    public static function find(string $itemId): ?array
    {
        $data = self::build(['caps' => true, 'snooze' => false, 'user_id' => (int)Auth::userId()]);
        foreach (array_merge($data['items'], $data['hidden'], $data['snoozed']) as $it) {
            if ($it['id'] === $itemId) {
                return $it;
            }
        }
        return null;
    }
}
