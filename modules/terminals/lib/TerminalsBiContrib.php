<?php
declare(strict_types=1);

/** EventBus bi.datasets / bi.recipes — guests + admin conversion + ticket↔client map. */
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
            ['id' => 'duration', 'col' => 'DURATION', 'type' => 'int'],
            ['id' => 'id1c_user', 'col' => 'ID1C_USER', 'type' => 'string'],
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

        if (Database::tableExists('base_client_onec_map')) {
            $guestJoins[] = [
                'dataset' => 'client_onec_map',
                'left' => 'id1c_user',
                'right' => 'onec_id',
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
            $typeFields = [
                ['id' => 'id', 'col' => 'ID', 'type' => 'int'],
                ['id' => 'ticket_type', 'col' => 'TICKET_TYPE', 'type' => 'string'],
                ['id' => 'id_type', 'col' => 'ID_TYPE', 'type' => 'int'],
                ['id' => 'is_limited', 'col' => 'IS_LIMITED', 'type' => 'int'],
                ['id' => 'is_payer', 'col' => 'IS_PAYER', 'type' => 'int'],
                ['id' => 'is_oasis', 'col' => 'IS_OASIS', 'type' => 'int'],
            ];
            if (FullstatsTicketTypesRepository::hasAbonementColumn()) {
                $typeFields[] = ['id' => 'is_abonement', 'col' => 'IS_ABONEMENT', 'type' => 'int'];
            }
            $list[] = BiDatasetCatalog::define(
                'fullstats_ticket_types',
                'Fullstats ticket types',
                'base_fullstats_ticket_types',
                'terminals',
                [
                    'period_field' => null,
                    'period_kind' => null,
                    'filters' => [],
                    'fields' => $typeFields,
                    'joins' => [],
                ]
            );
        }

        if (Database::tableExists('base_client_onec_map')) {
            $list[] = BiDatasetCatalog::define(
                'client_onec_map',
                '1C ticket ↔ client map',
                'base_client_onec_map',
                'terminals',
                [
                    'period_field' => null,
                    'period_kind' => null,
                    'filters' => [],
                    'fields' => [
                        ['id' => 'onec_id', 'col' => 'onec_id', 'type' => 'string'],
                        ['id' => 'client_id', 'col' => 'client_id', 'type' => 'int'],
                        ['id' => 'first_seen', 'col' => 'first_seen', 'type' => 'datetime'],
                        ['id' => 'last_seen', 'col' => 'last_seen', 'type' => 'datetime'],
                        ['id' => 'source', 'col' => 'source', 'type' => 'string'],
                    ],
                    'joins' => [
                        ['dataset' => 'procedures', 'left' => 'client_id', 'right' => 'id_user'],
                    ],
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
        foreach (['admin_conversion', 'tickets_oasis', 'tickets_abonement', 'tickets_spa_conversion'] as $rid) {
            $path = base_path('modules/terminals/recipes/bi/' . $rid . '.json');
            if (is_file($path)) {
                $list[] = ['id' => $rid, 'module' => 'terminals', 'path' => $path];
            }
        }
        $payload['recipes'] = $list;
        return $payload;
    }
}
