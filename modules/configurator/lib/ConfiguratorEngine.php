<?php
declare(strict_types=1);

/**
 * Turns a customer's picks into the full picture: what joins on its own, in which queue,
 * and what is still worth asking. Pure — the same call serves the site, the deal card and
 * (later) a bot dialog.
 */
final class ConfiguratorEngine
{
    public const QUEUE_NOW = 'now';
    public const QUEUE_NEXT = 'next';
    public const QUEUE_LATER = 'later';
    public const QUEUE_NO = 'no';

    public const QUEUES = [self::QUEUE_NOW, self::QUEUE_NEXT, self::QUEUE_LATER, self::QUEUE_NO];

    private const RANK = [self::QUEUE_NOW => 1, self::QUEUE_NEXT => 2, self::QUEUE_LATER => 3];

    /**
     * Keep only picks the catalog knows and a customer may decide on.
     *
     * @param array{modules:array<string,array<string,mixed>>} $catalog
     * @param mixed $items
     * @return array<string,string> id => queue
     */
    public static function cleanItems(array $catalog, $items): array
    {
        $out = [];
        foreach (is_array($items) ? $items : [] as $id => $queue) {
            $id = (string)$id;
            $queue = is_string($queue) ? $queue : '';
            $m = $catalog['modules'][$id] ?? null;
            if ($m === null || !in_array($queue, self::QUEUES, true)) {
                continue;
            }
            if (in_array($m['role'], ConfiguratorManifest::VISIBLE, true)) {
                $out[$id] = $queue;
            }
        }

        return $out;
    }

    /**
     * @param array{modules:array<string,array<string,mixed>>,closure:array<string,list<string>>,options:array<string,list<string>>} $catalog
     * @param array<string,string> $items id => queue (as stored)
     * @return array{
     *   items: array<string,array{queue:string,origin:string,by:list<string>}>,
     *   modules: array<string,string>,
     *   queues: array<string,list<string>>,
     *   open: array{options:array<string,list<string>>,integrations:list<string>},
     *   dropped: list<string>
     * }
     */
    public static function resolve(array $catalog, array $items, string $industry = ''): array
    {
        $modules = $catalog['modules'];
        $items = self::cleanItems($catalog, $items);

        // 1. Picks that count. An option lives only while its parent is in; loop because an
        //    accepted option may pull in the parent of another one.
        $rank = [];
        $by = [];
        $accepted = [];
        $pending = [];
        foreach ($items as $id => $queue) {
            if ($queue === self::QUEUE_NO) {
                continue;
            }
            if ($modules[$id]['role'] === ConfiguratorManifest::ROLE_OPTION) {
                $pending[$id] = $queue;
            } else {
                $accepted[$id] = $queue;
            }
        }
        $apply = static function (string $id, string $queue) use (&$rank, &$by, $catalog): void {
            $r = self::RANK[$queue];
            $rank[$id] = min($rank[$id] ?? 9, $r);
            foreach ($catalog['closure'][$id] ?? [] as $dep) {
                if (!isset($rank[$dep]) || $rank[$dep] > $r) {
                    $rank[$dep] = $r;
                }
                $by[$dep][$id] = true;
            }
        };
        foreach ($accepted as $id => $queue) {
            $apply($id, $queue);
        }
        do {
            $moved = false;
            foreach ($pending as $id => $queue) {
                if (isset($rank[(string)$modules[$id]['of']])) {
                    $accepted[$id] = $queue;
                    unset($pending[$id]);
                    $apply($id, $queue);
                    $moved = true;
                }
            }
        } while ($moved);
        $dropped = array_keys($pending);

        // 2. A parent never comes later than what hangs on it.
        $queueOf = array_flip(self::RANK);
        $outModules = [];
        foreach ($modules as $id => $m) {
            if ($m['role'] === ConfiguratorManifest::ROLE_SYSTEM) {
                $outModules[$id] = self::QUEUE_NOW;
            } elseif (isset($rank[$id])) {
                $outModules[$id] = $queueOf[$rank[$id]];
            }
        }

        // 3. Customer-facing rows.
        $outItems = [];
        $queues = [self::QUEUE_NOW => [], self::QUEUE_NEXT => [], self::QUEUE_LATER => [], self::QUEUE_NO => []];
        foreach ($modules as $id => $m) {
            if (!in_array($m['role'], ConfiguratorManifest::VISIBLE, true)) {
                continue;
            }
            if (isset($rank[$id])) {
                $queue = $queueOf[$rank[$id]];
                $outItems[$id] = [
                    'queue' => $queue,
                    'origin' => isset($accepted[$id]) ? 'chosen' : 'dependency',
                    'by' => array_keys($by[$id] ?? []),
                ];
                $queues[$queue][] = $id;
            } elseif (($items[$id] ?? '') === self::QUEUE_NO && !in_array($id, $dropped, true)) {
                $outItems[$id] = ['queue' => self::QUEUE_NO, 'origin' => 'chosen', 'by' => []];
                $queues[self::QUEUE_NO][] = $id;
            }
        }

        // 4. What is still unanswered.
        $openOptions = [];
        foreach ($catalog['options'] as $parent => $ids) {
            if (!isset($rank[$parent])) {
                continue;
            }
            foreach ($ids as $id) {
                if (!isset($items[$id]) && !isset($rank[$id]) && self::shownFor($modules[$id], $industry)) {
                    $openOptions[$parent][] = $id;
                }
            }
        }
        $openIntegrations = [];
        foreach ($modules as $id => $m) {
            if ($m['role'] !== ConfiguratorManifest::ROLE_INTEGRATION || isset($items[$id]) || isset($rank[$id])) {
                continue;
            }
            if (self::shownFor($m, $industry) && self::integrationRelevant($catalog, $id, $rank)) {
                $openIntegrations[] = $id;
            }
        }

        return [
            'items' => $outItems,
            'modules' => $outModules,
            'queues' => $queues,
            'open' => ['options' => $openOptions, 'integrations' => $openIntegrations],
            'dropped' => $dropped,
        ];
    }

    /**
     * Industry preset: the starting picks for a chosen industry.
     * Features the industry does not start with, and that nothing chosen pulls in, are `no`.
     * Options and integrations stay unanswered: they are asked only after the parent is in.
     *
     * @param array{modules:array<string,array<string,mixed>>,closure?:array<string,list<string>>,options?:array<string,list<string>>} $catalog
     * @return array<string,string>
     */
    public static function preset(array $catalog, string $industry): array
    {
        $out = [];
        if ($industry === '') {
            return $out;
        }
        foreach ($catalog['modules'] as $id => $m) {
            $q = (int)($m['industries'][$industry] ?? 0);
            if ($m['role'] === ConfiguratorManifest::ROLE_FEATURE && ($q === 1 || $q === 2)) {
                $out[$id] = $q === 1 ? self::QUEUE_NOW : self::QUEUE_NEXT;
            }
        }
        $resolved = self::resolve($catalog, $out, $industry);
        foreach ($catalog['modules'] as $id => $m) {
            if ($m['role'] !== ConfiguratorManifest::ROLE_FEATURE || isset($out[$id]) || isset($resolved['modules'][$id])) {
                continue;
            }
            if (self::shownFor($m, $industry)) {
                $out[$id] = self::QUEUE_NO;
            }
        }

        return $out;
    }

    /** @param array<string,mixed> $module */
    public static function shownFor(array $module, string $industry): bool
    {
        $only = is_array($module['only'] ?? null) ? $module['only'] : [];

        return $only === [] || $industry === '' || in_array($industry, $only, true);
    }

    /**
     * An integration is worth asking about once every tile it is built on is already in
     * (an integration that stands alone is always asked).
     *
     * @param array{modules:array<string,array<string,mixed>>,closure:array<string,list<string>>} $catalog
     * @param array<string,int> $rank
     */
    private static function integrationRelevant(array $catalog, string $id, array $rank): bool
    {
        foreach ($catalog['closure'][$id] ?? [] as $dep) {
            if ($catalog['modules'][$dep]['role'] === ConfiguratorManifest::ROLE_FEATURE && !isset($rank[$dep])) {
                return false;
            }
        }

        return true;
    }
}
