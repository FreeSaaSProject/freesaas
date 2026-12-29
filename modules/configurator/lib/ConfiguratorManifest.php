<?php
declare(strict_types=1);

/**
 * The `configurator` block of a module.json: how a module is offered to a customer.
 * Pure (no platform calls) so `bin/check-configurator.php` can load it without a database.
 *
 * A module without the block does not exist for the configurator (private packs stay out).
 */
final class ConfiguratorManifest
{
    /** Tile the customer sees and picks. */
    public const ROLE_FEATURE = 'feature';
    /** Variant / add-on of a parent tile (`of`); asked only when the parent is chosen. */
    public const ROLE_OPTION = 'option';
    /** External system (`group`); asked in a separate step. */
    public const ROLE_INTEGRATION = 'integration';
    /** Comes silently with the parent tile (`of`). */
    public const ROLE_PART = 'part';
    /** Never shown; joins only as a dependency. */
    public const ROLE_BASE = 'base';
    /** Always on; never asked. */
    public const ROLE_SYSTEM = 'system';
    /** Takes no part at all. */
    public const ROLE_HIDDEN = 'hidden';

    public const ROLES = [
        self::ROLE_FEATURE, self::ROLE_OPTION, self::ROLE_INTEGRATION,
        self::ROLE_PART, self::ROLE_BASE, self::ROLE_SYSTEM, self::ROLE_HIDDEN,
    ];

    /** Roles a customer can decide on. */
    public const VISIBLE = [self::ROLE_FEATURE, self::ROLE_OPTION, self::ROLE_INTEGRATION];

    /** Grid sections (same ids as the advisor «Improvements» areas). */
    public const AREAS = ['sales', 'clients', 'finance', 'team', 'analytics', 'platform'];

    /** Groups of the integrations step. */
    public const GROUPS = [
        'booking_systems', 'crm_systems', 'aggregators', 'maps',
        'accounting', 'medical', 'ads', 'calendars',
    ];

    /** Built-in industries; instance packs add their own via EventBus `configurator.industries`. */
    public const INDUSTRIES = ['beauty', 'clinic', 'fitness', 'services', 'retail', 'education'];

    public const TITLE_MAX = 30;
    public const PITCH_MAX = 70;

    /**
     * @param array<string,mixed> $manifest module.json
     * @return array{role:string,of:string,group:string,area:string,title:string,pitch:string,industries:array<string,int>,only:list<string>}|null
     */
    public static function parse(array $manifest): ?array
    {
        $b = $manifest['configurator'] ?? null;
        if (!is_array($b)) {
            return null;
        }
        $industries = [];
        foreach (is_array($b['industries'] ?? null) ? $b['industries'] : [] as $id => $queue) {
            if (is_string($id) && $id !== '') {
                $industries[$id] = (int)$queue;
            }
        }
        $only = [];
        foreach (is_array($b['only'] ?? null) ? $b['only'] : [] as $id) {
            if (is_string($id) && $id !== '') {
                $only[] = $id;
            }
        }

        return [
            'role' => (string)($b['role'] ?? ''),
            'of' => (string)($b['of'] ?? ''),
            'group' => (string)($b['group'] ?? ''),
            'area' => (string)($b['area'] ?? ''),
            'title' => (string)($b['title'] ?? ''),
            'pitch' => (string)($b['pitch'] ?? ''),
            'industries' => $industries,
            'only' => array_values(array_unique($only)),
        ];
    }

    /**
     * @param array<string,mixed> $manifest module.json
     * @param callable(string):string $roleOf role of another module id ('' = unknown / no block)
     * @param list<string> $industries allowed industry ids
     * @return list<string> errors
     */
    public static function validate(array $manifest, callable $roleOf, array $industries = self::INDUSTRIES): array
    {
        if (!array_key_exists('configurator', $manifest)) {
            return [];
        }
        if (!is_array($manifest['configurator'])) {
            return ['configurator must be an object'];
        }
        $b = self::parse($manifest);
        if ($b === null) {
            return [];
        }
        $errors = [];
        $role = $b['role'];
        if (!in_array($role, self::ROLES, true)) {
            return ['configurator.role must be one of: ' . implode(', ', self::ROLES)];
        }
        $id = (string)($manifest['id'] ?? '');

        if (in_array($role, [self::ROLE_OPTION, self::ROLE_PART], true)) {
            if ($b['of'] === '' || $b['of'] === $id) {
                $errors[] = "configurator.of is required for role {$role}";
            } elseif (!in_array($roleOf($b['of']), [self::ROLE_FEATURE, self::ROLE_INTEGRATION], true)) {
                $errors[] = "configurator.of={$b['of']} must be a module with role feature or integration";
            }
        } elseif ($b['of'] !== '') {
            $errors[] = "configurator.of is only for roles option and part";
        }

        if ($role === self::ROLE_INTEGRATION) {
            if (!in_array($b['group'], self::GROUPS, true)) {
                $errors[] = 'configurator.group must be one of: ' . implode(', ', self::GROUPS);
            }
        } elseif ($b['group'] !== '') {
            $errors[] = 'configurator.group is only for role integration';
        }

        if ($role === self::ROLE_FEATURE) {
            if (!in_array($b['area'], self::AREAS, true)) {
                $errors[] = 'configurator.area must be one of: ' . implode(', ', self::AREAS);
            }
            if ($b['pitch'] === '') {
                $errors[] = 'configurator.pitch (i18n key) is required for role feature';
            }
        } elseif ($b['area'] !== '') {
            $errors[] = 'configurator.area is only for role feature';
        }

        if (in_array($role, self::VISIBLE, true)) {
            if ($b['title'] === '') {
                $errors[] = "configurator.title (i18n key) is required for role {$role}";
            }
        } elseif ($b['title'] !== '' || $b['pitch'] !== '') {
            $errors[] = "configurator.title / pitch are not used for role {$role}";
        }
        foreach (['title', 'pitch'] as $f) {
            if ($b[$f] !== '' && !preg_match('/^[a-z0-9_]+(\.[a-z0-9_]+)+$/', $b[$f])) {
                $errors[] = "configurator.{$f} must be an i18n key";
            }
        }

        if ($b['industries'] !== [] && $role !== self::ROLE_FEATURE) {
            $errors[] = 'configurator.industries (presets) is only for role feature';
        }
        foreach ($b['industries'] as $ind => $queue) {
            if (!in_array($ind, $industries, true)) {
                $errors[] = "configurator.industries: unknown industry {$ind}";
            }
            if ($queue !== 1 && $queue !== 2) {
                $errors[] = "configurator.industries.{$ind} must be 1 (now) or 2 (next)";
            }
        }
        if ($b['only'] !== [] && !in_array($role, self::VISIBLE, true)) {
            $errors[] = "configurator.only is not used for role {$role}";
        }
        foreach ($b['only'] as $ind) {
            if (!in_array($ind, $industries, true)) {
                $errors[] = "configurator.only: unknown industry {$ind}";
            }
        }
        // Optional sort weight inside a section / question (default 100).
        $num = $manifest['configurator']['num'] ?? null;
        if ($num !== null && (!is_int($num) || $num < 0)) {
            $errors[] = 'configurator.num must be a non-negative integer';
        }

        return $errors;
    }
}
