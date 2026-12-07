<?php
declare(strict_types=1);

/** EventBus bi.datasets / bi.recipes — guests + admin conversion. */
final class TerminalsBiContrib
{
    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public static function onDatasets($payload)
    {
        if (!is_array($payload) || !class_exists('BiDatasetCatalog', false)) {
            return is_array($payload) ? $payload : ['datasets' => []];
        }
        $list = is_array($payload['datasets'] ?? null) ? $payload['datasets'] : [];

        $guestFields = [
            ['id' => 'id', 'col' => 'ID', 'type' => 'int', 'agg' => true],
            ['id' => 'dtstart', 'col' => 'DTSTART', 'type' => 'datetime'],
            ['id' => 'is_oasis', 'col' => 'IS_OASIS', 'type' => 'int'],
        ];
        $guestJoins = [];
        $normalizedReady = class_exists('FullstatsNormalize', false)
            && FullstatsNormalize::canUseNormalizedQueries();
        // Legacy denormalized columns (pre-normalize) or join to types catalog.
        if (Database::tableExists('base_fullstats')
            && class_exists('FullstatsNormalize', false)
            && FullstatsNormalize::columnExists('base_fullstats', 'TICKET_TYPE')
        ) {
            $guestFields[] = ['id' => 'ticket_type', 'col' => 'TICKET_TYPE', 'type' => 'string'];
            $guestFields[] = ['id' => 'id_type', 'col' => 'ID_TYPE', 'type' => 'int'];
        } elseif ($normalizedReady) {
            $guestFields[] = ['id' => 'id_ticket_type', 'col' => 'ID_TICKET_TYPE', 'type' => 'int'];
            $guestFields[] = ['id' => 'onec_package_id', 'col' => 'ONEC_PACKAGE_ID', 'type' => 'int'];
            $guestJoins[] = [
                'dataset' => 'fullstats_ticket_types',
                'left' => 'id_ticket_type',
                'right' => 'id',
            ];
        }

        $list[] = BiDatasetCatalog::define('guests', 'Guests (fullstats)', 'base_fullstats', 'terminals', [
            'period_field' => 'DTSTART',
            'period_kind' => 'half_open',
            'filters' => [],
            'fields' => $guestFields,
            'joins' => $guestJoins,
        ]);

        if (Database::tableExists('base_fullstats_ticket_types')) {
            $list[] = BiDatasetCatalog::define(
                'fullstats_ticket_types',
                'Fullstats ticket types',
                'base_fullstats_ticket_types',
                'terminals',
                [
                    'period_field' => null,
                    'period_kind' => null,
                    'filters' => [],
                    'fields' => [
                        ['id' => 'id', 'col' => 'ID', 'type' => 'int'],
                        ['id' => 'ticket_type', 'col' => 'TICKET_TYPE', 'type' => 'string'],
                        ['id' => 'id_type', 'col' => 'ID_TYPE', 'type' => 'int'],
                        ['id' => 'is_limited', 'col' => 'IS_LIMITED', 'type' => 'int'],
                        ['id' => 'is_payer', 'col' => 'IS_PAYER', 'type' => 'int'],
                        ['id' => 'is_oasis', 'col' => 'IS_OASIS', 'type' => 'int'],
                    ],
                    'joins' => [],
                ]
            );
        }

        $payload['datasets'] = $list;
        return $payload;
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public static function onRecipes($payload)
    {
        if (!is_array($payload)) {
            return ['recipes' => []];
        }
        $list = is_array($payload['recipes'] ?? null) ? $payload['recipes'] : [];
        foreach (['admin_conversion', 'tickets_oasis'] as $rid) {
            $path = base_path('modules/terminals/recipes/bi/' . $rid . '.json');
            if (is_file($path)) {
                $list[] = ['id' => $rid, 'module' => 'terminals', 'path' => $path];
            }
        }
        $payload['recipes'] = $list;
        return $payload;
    }
}
