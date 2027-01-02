<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/ProcedureTypesRepository.php';
require_once __DIR__ . '/lib/ProcedureTypeCogs.php';
require_once __DIR__ . '/lib/ProceduresRepository.php';
require_once __DIR__ . '/lib/ProceduresConfig.php';
require_once __DIR__ . '/lib/ProceduresChain.php';
require_once __DIR__ . '/lib/ProceduresEditAcl.php';
require_once __DIR__ . '/lib/ProceduresDayLoad.php';
require_once __DIR__ . '/lib/ProcedureBotNotify.php';
require_once __DIR__ . '/lib/ProceduresNotifyProvider.php';
require_once __DIR__ . '/lib/AssignedProceduresBotPlugin.php';
require_once __DIR__ . '/lib/VisitsClientBotPlugin.php';
require_once __DIR__ . '/lib/ProceduresAssistantPreview.php';
require_once __DIR__ . '/lib/ProceduresAssignPreflight.php';
require_once __DIR__ . '/lib/ProceduresBiContrib.php';
require_once __DIR__ . '/lib/ProcedureCreatedCollect.php';

ProceduresNotifyProvider::register();

StatusesRepository::registerFieldGroup([
    'title' => 'procedures.statuses.group',
    'when' => 'procedures',
    'fields' => [
        ['key' => 'ASSIST_STA', 'label' => 'procedures.statuses.field.ASSIST_STA', 'type' => 'checkbox'],
        ['key' => 'PARTNER_STA', 'label' => 'procedures.statuses.field.PARTNER_STA', 'type' => 'checkbox'],
    ],
]);

EventBus::on('bi.datasets', [ProceduresBiContrib::class, 'onDatasets']);
EventBus::on('bi.recipes', [ProceduresBiContrib::class, 'onRecipes']);
EventBus::on('bi.link_targets', static function ($payload) {
    if (!is_array($payload)) {
        return [];
    }
    $targets = is_array($payload['targets'] ?? null) ? $payload['targets'] : [];
    $targets[] = [
        'id' => 'procedures.list',
        'module' => 'procedures',
        'permission' => 'procedures.view',
        'path' => '/procedures',
        'label' => 'procedures.menu.list',
        'params' => [
            'date_from' => ['type' => 'date'],
            'date_to' => ['type' => 'date'],
            'enabled' => ['type' => 'enum', 'enum' => ['', '0', '1']],
            'restored' => ['type' => 'enum', 'enum' => ['', '0', '1']],
            'type' => ['type' => 'int'],
            'id_user' => ['type' => 'int'],
            'id_good' => ['type' => 'int'],
            'id_admin' => ['type' => 'int'],
            'id_operator' => ['type' => 'int'],
            'q' => ['type' => 'string'],
        ],
    ];
    $payload['targets'] = $targets;
    return $payload;
});

EventBus::on('calendar.settings.sections', static function ($payload) {
    if (!is_array($payload) || !Auth::capability('SUPERADMIN_ACCESS')) {
        return $payload;
    }
    $payload['html'] = (string)($payload['html'] ?? '') . View::capture('_settings_calendar_yoy', [
        'cfg' => ProceduresConfig::formValues(),
    ], 'procedures');
    return $payload;
});

EventBus::on('calendar.settings.save', static function ($payload) {
    if (!is_array($payload) || !Auth::capability('SUPERADMIN_ACCESS')) {
        return $payload;
    }
    $post = is_array($payload['post'] ?? null) ? $payload['post'] : [];
    if (!isset($post['procedures_calendar_yoy_save'])) {
        return $payload;
    }
    ProceduresConfig::saveFromPost($post);
    return $payload;
});

// Soft: attach CRM procedure creates (TYPE + DTCREATE) to audio script collections.
EventBus::on('audio_pipeline.collect.after_admin', [ProcedureCreatedCollect::class, 'onCollectAfterAdmin']);

EventBus::on('audio_reports.day_quality.part_metric', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    if ((string)($payload['cond_type'] ?? '') !== ProcedureCreatedCollect::COND_TYPE) {
        return $payload;
    }
    $adminId = (int)($payload['admin_id'] ?? 0);
    $date = (string)($payload['date'] ?? '');
    $scriptId = (int)($payload['script_id'] ?? 0);
    if ($adminId < 1 || $date === '' || $scriptId < 1) {
        return $payload;
    }
    $m = ProcedureCreatedCollect::matchedForScript($adminId, $date, $scriptId);
    if (empty($m['available'])) {
        return $payload;
    }
    $payload['available'] = true;
    $payload['numerator'] = (int)($m['matched'] ?? 0);
    $payload['denominator'] = (int)($m['sessions'] ?? 0);
    $payload['percent'] = (float)($m['percent'] ?? 0);
    $payload['window_sec'] = (int)($m['window_sec'] ?? 0);

    return $payload;
});

EventBus::on('assistant.write.preview', static function ($payload) {
    if (!is_array($payload)) {
        return [];
    }
    return ProceduresAssistantPreview::onWritePreview($payload);
});

EventBus::on('assistant.write.preflight', static function ($payload) {
    if (!is_array($payload)) {
        return [];
    }
    return ProceduresAssignPreflight::onWritePreflight($payload);
});

ModuleManager::registerMenuGroup('procedures.menu.group', 300, '/procedures', '💆');

$pages = [
    '/procedures' => ['permission' => 'procedures.view', 'methods' => ['GET', 'POST'], 'file' => 'list.php'],
    '/procedures/day-stats' => ['permission' => 'procedures.view', 'methods' => ['GET'], 'file' => 'day_stats.php'],
    '/procedures/set-admin' => [
        // SUPERADMIN always passes Auth::capability; partners / partner-candidates
        // get PARTNER_STA via secondary status (ID_STATUS2).
        'capability' => 'PARTNER_STA',
        'methods' => ['POST'],
        'file' => 'set_admin.php',
    ],
    '/procedures/new' => ['permission' => 'procedures.edit', 'methods' => ['GET', 'POST'], 'file' => 'edit.php'],
    '/procedures/{id}' => ['permission' => 'procedures.edit', 'methods' => ['GET'], 'file' => 'edit_redirect.php'],
    '/procedures/{id}/edit' => ['permission' => 'procedures.edit', 'methods' => ['GET', 'POST'], 'file' => 'edit.php'],
    '/procedure-types' => ['permission' => 'procedures.types', 'methods' => ['GET', 'POST'], 'file' => 'types.php'],
    '/procedure-types/new' => ['permission' => 'procedures.types', 'methods' => ['GET', 'POST'], 'file' => 'type_edit.php'],
    '/procedure-types/{id}/edit' => ['permission' => 'procedures.types', 'methods' => ['GET', 'POST'], 'file' => 'type_edit.php'],
];

foreach ($pages as $path => $def) {
    $file = (string)$def['file'];
    $route = [
        'module' => 'procedures',
        'methods' => $def['methods'],
        'handler' => static function () use ($file): void {
            require base_path('modules/procedures/pages/' . $file);
        },
    ];
    if (!empty($def['capability'])) {
        $route['capability'] = (string)$def['capability'];
    } else {
        $route['permission'] = (string)($def['permission'] ?? '');
    }
    ModuleManager::registerRoute($path, $route);
}

EventBus::on('assistant.system.hints', static function ($payload) {
    if (!is_array($payload)) {
        return [];
    }
    $ids = is_array($payload['op_ids'] ?? null) ? $payload['op_ids'] : [];
    $hints = is_array($payload['hints'] ?? null) ? $payload['hints'] : [];
    if (isset($ids['procedures.set_admin'])) {
        $hints[] = t('procedures.assistant.hint.set_admin');
    }
    if (isset($ids['procedures.update']) || isset($ids['procedures.list'])) {
        $hints[] = t('procedures.assistant.hint.move_time');
        $hints[] = t('procedures.assistant.hint.reassign_operator');
    }
    $payload['hints'] = $hints;
    return $payload;
});

BulkActions::register('procedures', 'delete', [
    'label' => 'core.bulk.delete',
    'permission' => 'procedures.delete',
        'confirm' => 'core.bulk.confirm_delete',
    'run' => static function (array $ids, array $params): array {
        return ['done' => ProceduresRepository::deleteByIds($ids), 'skipped' => []];
    },
]);

BulkActions::register('procedures', 'set_admin', [
    'label' => 'procedures.bulk.set_admin',
    'capability' => 'PARTNER_STA',
    'fields' => [
        [
            'name' => 'admin_id',
            'type' => 'select',
            'label' => 'procedures.bulk.admin',
            'options' => static function (): array {
                $out = [];
                foreach (UsersRepository::listEnabledStaff() as $u) {
                    $label = trim((string)$u['name']);
                    if ($label === '') {
                        $label = (string)$u['login'];
                    }
                    $out[(int)$u['id']] = $label;
                }
                return $out;
            },
        ],
    ],
    'run' => static function (array $ids, array $params): array {
        $adminId = (int)($params['admin_id'] ?? 0);
        if ($adminId < 1) {
            $skipped = [];
            foreach ($ids as $id) {
                $skipped[] = ['id' => (int)$id, 'reason' => t('procedures.bulk.err.admin_required')];
            }
            return ['done' => 0, 'skipped' => $skipped];
        }
        return ['done' => ProceduresRepository::setAdminByIds($ids, $adminId), 'skipped' => []];
    },
]);

BulkActions::register('procedure_types', 'delete', [
    'label' => 'core.bulk.delete',
    'permission' => 'procedures.types.delete',
    'confirm' => 'core.bulk.confirm_delete',
    'run' => static function (array $ids, array $params): array {
        return ['done' => ProcedureTypesRepository::deleteByIds($ids), 'skipped' => []];
    },
]);

$cogsColOk = false;
try {
    // Static CI / module-validate boot without MySQL — skip DB probe.
    $cogsColOk = Database::columnExists('base_procedure_types', 'COGS_MODE');
} catch (Throwable $e) {
    $cogsColOk = false;
}
if (ProcedureTypesRepository::showCogsModeField() && $cogsColOk) {
    BulkActions::register('procedure_types', 'set_cogs_mode', [
        'label' => 'procedures.bulk.set_cogs_mode',
        'permission' => 'procedures.types',
        'fields' => [
            [
                'name' => 'cogs_mode',
                'type' => 'select',
                'label' => 'procedures.type.cogs_mode',
                'options' => static function (): array {
                    return ProcedureTypesRepository::cogsModeOptions();
                },
            ],
        ],
        'run' => static function (array $ids, array $params): array {
            $mode = ProcedureTypesRepository::normalizeCogsMode($params['cogs_mode'] ?? ProcedureTypesRepository::COGS_NORMS);
            return ['done' => ProcedureTypesRepository::setCogsModeByIds($ids, $mode), 'skipped' => []];
        },
    ]);
}

EventBus::on('core.bulk.check_item', static function (array $payload): array {
    $listId = (string)($payload['list_id'] ?? '');
    $action = (string)($payload['action'] ?? '');
    if (!empty($payload['blocked'])) {
        return $payload;
    }
    $id = (int)($payload['id'] ?? 0);

    if ($listId === 'procedure_types' && $action === 'delete') {
        $n = ProceduresRepository::countByTypeId($id);
        if ($n > 0) {
            $payload['blocked'] = true;
            $payload['reason'] = t('procedures.bulk.type_in_use', ['n' => $n]);
        }
        return $payload;
    }

    if ($listId === 'clients' && $action === 'delete') {
        $n = ProceduresRepository::countByClientId($id);
        if ($n > 0) {
            $payload['blocked'] = true;
            $payload['reason'] = t('procedures.bulk.client_in_use', ['n' => $n]);
        }
        return $payload;
    }

    if ($listId === 'core_users' && $action === 'delete') {
        $n = 0;
        if ($id > 0 && Database::tableExists('base_procedures')) {
            $pdo = Database::pdo();
            foreach (['ID_ADMIN', 'ID_OPERATOR'] as $col) {
                if (!Database::columnExists('base_procedures', $col)) {
                    continue;
                }
                $st = $pdo->prepare('SELECT COUNT(*) FROM base_procedures WHERE `' . $col . '` = ?');
                $st->execute([$id]);
                $n += (int)$st->fetchColumn();
            }
        }
        if ($n > 0) {
            $payload['blocked'] = true;
            $payload['reason'] = t('procedures.users.err.in_use', ['n' => $n]);
        }
    }
    return $payload;
});

EventBus::on('calendar.day.stats', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    if (!Auth::can('procedures.view') || !Database::tableExists('base_procedures')) {
        return $payload;
    }
    $ctx = is_array($payload['context'] ?? null) ? $payload['context'] : [];
    $canMoney = !empty($ctx['can_money']);
    $isSuper = !empty($ctx['is_super']);
    $myOnly = !empty($ctx['my_only']);
    $showAdmin = !empty($ctx['show_admin_data']);
    $days = is_array($payload['days'] ?? null) ? $payload['days'] : [];

    foreach ($days as $date => $day) {
        if (!is_array($day)) {
            continue;
        }
        $tsStart = (int)($day['ts_start'] ?? 0);
        $tsEnd = (int)($day['ts_end'] ?? 0);
        if ($tsStart <= 0 || !empty($day['is_future'])) {
            continue;
        }
        $staffFilter = isset($day['staff_filter']) ? (int)$day['staff_filter'] : null;
        if ($staffFilter !== null && $staffFilter < 1) {
            $staffFilter = null;
        }
        // One bundle: dayColumnStats + dayStaffPay + load % (request-memoized; week reuse).
        $bundle = ProceduresDayLoad::bundleForDay($tsStart, $tsEnd, $staffFilter);
        $stats = $bundle['stats'];
        $pay = $bundle['pay'];
        $loads = $bundle['loads'];
        $colors = class_exists('CalendarTimeline', false)
            ? CalendarTimeline::operatorColors(array_keys($stats['operators']))
            : [];

        $lines = [];
        $salaryTotal = 0.0;
        foreach ($stats['operators'] as $oid => $op) {
            // Equipment (IS_HIDDEN): show proc count only — never load % / pay bits.
            $isEquipment = !empty($op['is_hidden']);
            if ($myOnly && (int)$oid !== Auth::userId()) {
                continue;
            }
            $p = $pay[$oid] ?? null;
            $isAdminLine = $p && (float)($p['salary_fix'] ?? 0) > 0;
            // Admin/fix lines: only with SHOW_ADMINISTRATOR_DATA (or self / super).
            if ($isAdminLine && !$showAdmin && !$isSuper && (int)$oid !== Auth::userId()) {
                continue;
            }
            if ($myOnly && $isAdminLine) {
                continue;
            }
            // Performer count (ID_OPERATOR); if none, desk/terminal count (ID_ADMIN).
            // Omit "0п" — show only pay bits / load when there are no procedures yet.
            $procShown = (int)($op['proc_count'] ?? 0);
            $summShown = (float)($op['summ'] ?? 0);
            if ($procShown < 1 && (int)($op['admin_proc_count'] ?? 0) > 0) {
                $procShown = (int)$op['admin_proc_count'];
                $summShown = (float)($op['admin_summ'] ?? 0);
            }
            $parts = [];
            if ($procShown > 0) {
                $part = $procShown . t('procedures.stats.proc_unit');
                if ($isSuper && $summShown > 0) {
                    $part .= ' [' . number_format($summShown, 0, '.', '') . ']';
                }
                $parts[] = $part;
            }
            $loadPct = null;
            $loadMin = false;
            if (!$isEquipment && !$isAdminLine && isset($loads[$oid])) {
                $loadPct = (int)$loads[$oid]['pct'];
                $loadMin = !empty($loads[$oid]['is_min']);
                // Load % is for team balancing — visible without money capability.
                $parts[] = $loadPct . '%';
            }
            // Salary bits follow can_money only (includes SalaryVisibility gate; no is_super bypass).
            if (!$isEquipment && $p && $canMoney) {
                // Oper: Ф30+Т140+А1316=1486 (sum when more than one element).
                $bits = [];
                $bitAmounts = [];
                $pushBit = static function (string $label, float $amount) use (&$bits, &$bitAmounts): void {
                    $n = (int)round($amount);
                    if ($n === 0 && $amount == 0.0) {
                        return;
                    }
                    $bits[] = $label . $n;
                    $bitAmounts[] = $n;
                };
                if ((float)$p['salary_fix'] > 0) {
                    $pushBit(t('procedures.stats.pay_fix'), (float)$p['salary_fix']);
                }
                if ((float)$p['salary'] > 0) {
                    $pushBit('', (float)$p['salary']);
                }
                if ((float)$p['salary_terminal'] > 0) {
                    $pushBit(t('procedures.stats.pay_terminal'), (float)$p['salary_terminal']);
                }
                if ((float)$p['salary_sales'] > 0) {
                    $pushBit(t('procedures.stats.pay_sales'), (float)$p['salary_sales']);
                }
                if ((float)($p['salary_audio'] ?? 0) > 0) {
                    $pushBit(t('procedures.stats.pay_audio'), (float)($p['salary_audio'] ?? 0));
                }
                if ((float)($p['salary_scripts'] ?? 0) > 0) {
                    $pushBit(t('procedures.stats.pay_scripts'), (float)($p['salary_scripts'] ?? 0));
                }
                if ($bits) {
                    $bitsText = implode('+', $bits);
                    if (count($bits) > 1) {
                        $bitsText .= '=' . (int)array_sum($bitAmounts);
                    }
                    $parts[] = t('procedures.stats.salary_abbr') . ' ' . $bitsText;
                }
                $salaryTotal += (float)$p['total'];
            }
            $text = implode(' ', $parts);
            $c = $colors[$oid] ?? null;
            // Oper footer buckets: mass → admin → equipment (fish chairs last).
            $sortGroup = $isEquipment ? 2 : ($isAdminLine ? 1 : 0);
            $lines[] = [
                'acronym' => (string)$op['acronym'],
                'text' => $text,
                'is_admin' => $isAdminLine,
                'is_equipment' => $isEquipment,
                'sort_group' => $sortGroup,
                'load_pct' => $loadPct,
                'load_min' => $loadMin,
                'bg' => $c['bg'] ?? '',
                'fg' => $c['fg'] ?? '',
            ];
        }

        usort($lines, static function (array $a, array $b): int {
            return ((int)($a['sort_group'] ?? 0) <=> (int)($b['sort_group'] ?? 0))
                ?: strcmp((string)$a['acronym'], (string)$b['acronym']);
        });

        $sections = is_array($day['sections'] ?? null) ? $day['sections'] : [];

        if ($isSuper && (float)$stats['revenue'] > 0) {
            $sections[] = [
                'id' => 'procedures.revenue_bar',
                'module' => 'procedures',
                'order' => 10,
                'html' => View::capture('_day_stats_bar', [
                    'pct' => (float)$stats['revenue'] / 1000.0,
                    'labelShort' => t('procedures.stats.bar_short'),
                    'labelLong' => t('procedures.stats.bar_long'),
                ], 'procedures'),
            ];
        }

        // Month-to-date vs last year (oper ГкГ); gated by ini + money capability.
        if (($canMoney || $isSuper)
            && !$myOnly
            && empty($day['is_future'])
            && ProceduresConfig::showCalendarYoy()
        ) {
            $yoy = ProceduresRepository::monthYoYRevenue($tsStart);
            // Need a last-year baseline; skip empty both sides and the oper «999%» case.
            if ((float)$yoy['last_year'] > 0) {
                $sections[] = [
                    'id' => 'procedures.yoy',
                    'module' => 'procedures',
                    'order' => 15,
                    'html' => View::capture('_day_stats_yoy', [
                        'pct' => (float)$yoy['pct'],
                        'current' => (float)$yoy['current'],
                        'lastYear' => (float)$yoy['last_year'],
                        'showAmounts' => $isSuper,
                    ], 'procedures'),
                    'data' => [
                        'pct' => (float)$yoy['pct'],
                        'current' => (float)$yoy['current'],
                        'last_year' => (float)$yoy['last_year'],
                    ],
                ];
            }
        }

        if ($lines) {
            $sections[] = [
                'id' => 'procedures.staff',
                'module' => 'procedures',
                'order' => 20,
                'html' => View::capture('_day_stats_staff', [
                    'lines' => $lines,
                    'myOnly' => $myOnly,
                ], 'procedures'),
            ];
        }

        if ($canMoney || $isSuper) {
            $sections[] = [
                'id' => 'procedures.totals',
                'module' => 'procedures',
                'order' => 30,
                'html' => View::capture('_day_stats_totals', [
                    'revenue' => (float)$stats['revenue'],
                    'procCount' => (int)$stats['proc_count'],
                    'promoCount' => (int)$stats['promo_count'],
                    'restored' => (float)$stats['restored'],
                    'salaryTotal' => $salaryTotal,
                    'showSalary' => $canMoney && $salaryTotal > 0,
                ], 'procedures'),
                'data' => [
                    'revenue' => (float)$stats['revenue'],
                    'restored' => (float)$stats['restored'],
                    'proc_count' => (int)$stats['proc_count'],
                ],
            ];
        }

        $day['sections'] = $sections;
        $payload['days'][$date] = $day;
    }

    return $payload;
});

// Skill bans moved to rates (ban_booking / ban_online). Legacy RESTRICT_* still
// dual-read in BookingOperatorGate until migrator restrict_to_bans; UI removed.

$registerProceduresBots = static function (): void {
    AssignedProceduresBotPlugin::register();
    VisitsClientBotPlugin::register();
};
if (ModuleManager::isEnabled('bots')) {
    $registerProceduresBots();
}
EventBus::on('bots.ready', static function ($payload) use ($registerProceduresBots) {
    $registerProceduresBots();
    return is_array($payload) ? $payload : [];
});


EventBus::on('client_portal.sections', static function (array $payload): array {
    $sections = is_array($payload['sections'] ?? null) ? $payload['sections'] : [];
    $sections[] = [
        'id' => 'visits',
        'module' => 'procedures',
        'title' => t('procedures.portal.section'),
        'weight' => 30,
        'nav' => true,
        'home_card' => true,
    ];
    $payload['sections'] = $sections;
    return $payload;
});

EventBus::on('client_portal.home', static function (array $payload): array {
    $cards = is_array($payload['cards'] ?? null) ? $payload['cards'] : [];
    foreach ($cards as $i => $card) {
        if (!is_array($card) || (string)($card['id'] ?? '') !== 'visits') {
            continue;
        }
        $cards[$i]['html'] = '<p class="muted">' . e(t('procedures.portal.home_card')) . '</p>';
    }
    $payload['cards'] = $cards;
    return $payload;
});

EventBus::on('calendar.event.actions', static function ($payload) {
    if (!is_array($payload) || !Auth::can('procedures.view')) {
        return is_array($payload) ? $payload : [];
    }
    $eventId = (int)($payload['id'] ?? 0);
    if ($eventId < 1 || !empty($payload['is_new'])) {
        return $payload;
    }
    $linked = ProceduresRepository::listByEventParent($eventId);
    $pid = 0;
    foreach ($linked as $proc) {
        $pid = (int)($proc['id'] ?? 0);
        if ($pid > 0) {
            break;
        }
    }
    if ($pid < 1) {
        return $payload;
    }
    $actions = is_array($payload['actions'] ?? null) ? $payload['actions'] : [];
    $actions[] = [
        'id' => 'procedures',
        'icon' => '💆',
        'label' => t('procedures.menu.list'),
        'href' => '/procedures/' . $pid . '/edit',
        'order' => 30,
    ];
    $payload['actions'] = $actions;
    return $payload;
});

EventBus::on('client_portal.render', static function (array $payload): array {
    if ((string)($payload['section'] ?? '') !== 'visits') {
        return $payload;
    }
    $clientId = (int)($payload['client_id'] ?? 0);
    $list = ProceduresRepository::list(['id_user' => $clientId, 'limit' => 50, 'offset' => 0]);
    $items = $list['items'] ?? [];
    ob_start();
    echo '<h2>' . e(t('procedures.portal.section')) . '</h2>';
    if ($items === []) {
        echo '<p class="muted">' . e(t('procedures.portal.empty')) . '</p>';
    } else {
        echo '<table class="table"><thead><tr><th>ID</th><th>' . e(t('procedures.portal.when')) . '</th><th>' . e(t('procedures.portal.staff')) . '</th><th>' . e(t('procedures.portal.sum')) . '</th></tr></thead><tbody>';
        foreach ($items as $row) {
            $when = (int)($row['dtstart'] ?? $row['dt_start'] ?? $row['dt'] ?? 0);
            $staff = (string)($row['operator_name'] ?? $row['admin_name'] ?? ('#' . (int)($row['id_operator'] ?? 0)));
            echo '<tr><td>' . (int)$row['id'] . '</td><td>' . ($when > 0 ? e(date('Y-m-d H:i', $when)) : '') . '</td><td>' . e($staff) . '</td><td>' . e(I18n::number((float)($row['summ'] ?? 0), 2)) . '</td></tr>';
        }
        echo '</tbody></table>';
    }
    $payload['html'] = (string)ob_get_clean();
    return $payload;
});

EventBus::on('core.entity_link', static function ($p) {
    if (!is_array($p) || !empty($p['path'])) {
        return $p;
    }
    $id = (int)($p['entity_id'] ?? 0);
    if ($id > 0 && ($p['module'] ?? '') === 'procedures' && ($p['entity'] ?? '') === 'procedure') {
        $p['path'] = '/procedures/' . $id . '/edit';
    }
    return $p;
});

EventBus::on('procedures.created', static function ($p) {
    if (is_array($p)) {
        EventBus::emit('activity.record', [
            'module' => 'procedures',
            'entity' => 'procedure',
            'op' => 'create',
            'entity_id' => (int)($p['id'] ?? 0),
        ]);
    }
    return $p;
});
EventBus::on('procedures.updated', static function ($p) {
    if (is_array($p)) {
        EventBus::emit('activity.record', [
            'module' => 'procedures',
            'entity' => 'procedure',
            'op' => 'update',
            'entity_id' => (int)($p['id'] ?? 0),
        ]);
    }
    return $p;
});
EventBus::on('activity.list_target', static function ($p) {
    if (!is_array($p) || (($p['module'] ?? '') !== '' && ($p['entity'] ?? '') !== '')) {
        return $p;
    }
    $list = (string)($p['list_id'] ?? '');
    if ($list === 'procedures') {
        $p['module'] = 'procedures';
        $p['entity'] = 'procedure';
    } elseif ($list === 'procedure_types') {
        $p['module'] = 'procedures';
        $p['entity'] = 'type';
    }
    return $p;
});
