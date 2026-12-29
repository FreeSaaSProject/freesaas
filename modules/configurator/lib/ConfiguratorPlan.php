<?php
declare(strict_types=1);

/**
 * The integrator's side of a configuration: which modules to switch on in each queue, in
 * an order where everything a module needs comes before it.
 */
final class ConfiguratorPlan
{
    /**
     * @param array{modules:array<string,array<string,mixed>>,closure:array<string,list<string>>} $catalog
     * @param array{modules:array<string,string>,items:array<string,array<string,mixed>>} $resolved ConfiguratorEngine::resolve()
     * @return array<string,list<array{id:string,name:string,title:string,role:string,origin:string,maturity:string,installed:bool,enabled:bool,commands:list<string>}>>
     */
    public static function build(array $catalog, array $resolved): array
    {
        $out = [
            ConfiguratorEngine::QUEUE_NOW => [],
            ConfiguratorEngine::QUEUE_NEXT => [],
            ConfiguratorEngine::QUEUE_LATER => [],
        ];
        $done = [];
        foreach (array_keys($out) as $queue) {
            $ids = [];
            foreach ($resolved['modules'] as $id => $q) {
                $m = $catalog['modules'][$id] ?? null;
                if ($q === $queue && $m !== null && $m['role'] !== ConfiguratorManifest::ROLE_SYSTEM) {
                    $ids[] = $id;
                }
            }
            foreach (self::order($catalog, $ids, $done) as $id) {
                $done[$id] = true;
                $m = $catalog['modules'][$id];
                $item = $resolved['items'][$id] ?? null;
                $out[$queue][] = [
                    'id' => $id,
                    'name' => (string)$m['name'],
                    'title' => in_array($m['role'], ConfiguratorManifest::VISIBLE, true) ? (string)$m['title'] : '',
                    'role' => (string)$m['role'],
                    'origin' => $item !== null ? (string)$item['origin'] : 'dependency',
                    'maturity' => (string)$m['maturity'],
                    'installed' => !empty($m['installed']),
                    'enabled' => !empty($m['enabled']),
                    'commands' => self::commands($m),
                ];
            }
        }

        return $out;
    }

    /**
     * Shell lines for one queue, complete: the plan is run on the client's instance, which
     * does not share the state of the one that shows it. `module activate` is safe to repeat.
     *
     * @param list<array{commands:list<string>}> $rows
     * @return list<string>
     */
    public static function script(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            foreach ($row['commands'] as $cmd) {
                $out[] = $cmd;
            }
        }

        return $out;
    }

    /**
     * Dependencies first; ties keep catalog order.
     *
     * @param array{modules:array<string,array<string,mixed>>,closure:array<string,list<string>>} $catalog
     * @param list<string> $ids
     * @param array<string,bool> $done modules placed in an earlier queue
     * @return list<string>
     */
    private static function order(array $catalog, array $ids, array $done): array
    {
        $set = array_fill_keys($ids, true);
        $out = [];
        $state = [];
        $visit = static function (string $id) use (&$visit, &$out, &$state, $set, $done, $catalog): void {
            if (isset($state[$id]) || isset($done[$id]) || !isset($set[$id])) {
                return;
            }
            $state[$id] = 1;
            foreach ($catalog['modules'][$id]['requires'] as $dep) {
                $visit((string)$dep);
            }
            $out[] = $id;
        };
        foreach ($ids as $id) {
            $visit($id);
        }

        return $out;
    }

    /**
     * @param array<string,mixed> $m
     * @return list<string>
     */
    private static function commands(array $m): array
    {
        $id = (string)$m['id'];
        $risk = in_array($m['maturity'], ['alpha', 'beta'], true) ? ' --accept-risk' : '';
        $out = [];
        if (empty($m['installed'])) {
            $out[] = 'php bin/freesaas.php module install ' . $id;
        }
        $out[] = 'php bin/freesaas.php module activate ' . $id . $risk;

        return $out;
    }
}
