<?php
declare(strict_types=1);

/**
 * Drop-in legacy HTTP API (api_termy.php / api.php) over FreeSaaS booking/orders/terminals.
 * Public routes; optional legacy_api_key and/or IP allowlist (OR); Termy shape for Volga Termy clients.
 */
final class LikespaLegacyApi
{
    public static function termyEnabled(): bool
    {
        return LikespaConfig::flag('legacy_api_enabled', false)
            && class_exists(BookingBook::class, false)
            && class_exists(OrdersRepository::class, false);
    }

    /**
     * Gate: neither key nor IP list → reject (fail closed).
     * Key and/or IP list set → allow if valid key OR REMOTE_ADDR in allowlist (or both).
     */
    public static function assertKey(): void
    {
        $key = trim(LikespaConfig::string('legacy_api_key', ''));
        $allow = LikespaConfig::legacyApiAllowedIps();
        $keyConfigured = $key !== '';
        $ipConfigured = $allow !== [];
        // Fail closed: an enabled legacy API with neither a key nor an IP allowlist is
        // reachable by anyone. Refuse and tell the operator which setting is missing.
        if (!$keyConfigured && !$ipConfigured) {
            error_log('[likespa] legacy api requested but neither legacy_api_key nor legacy_api_allowed_ips is configured');
            self::json(['error' => 'unauthorized'], 401);
        }

        $got = (string)($_SERVER['HTTP_X_LIKESPA_API_KEY'] ?? $_GET['api_key'] ?? $_GET['key'] ?? '');
        $keyOk = $keyConfigured && $got !== '' && hash_equals($key, $got);

        $ip = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
        $ipOk = $ipConfigured && $ip !== '' && self::ipInAllowlist($ip, $allow);

        if ($keyOk || $ipOk) {
            return;
        }

        if ($keyConfigured && ($got !== '' || !$ipConfigured)) {
            self::json(['error' => 'unauthorized'], 401);
        }
        self::json(['error' => 'forbidden'], 403);
    }

    /**
     * @param list<string> $allow exact IPs or CIDR (e.g. 10.0.0.0/8)
     */
    private static function ipInAllowlist(string $ip, array $allow): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        $ipBin = @inet_pton($ip);
        if ($ipBin === false) {
            return false;
        }
        foreach ($allow as $rule) {
            $rule = trim($rule);
            if ($rule === '') {
                continue;
            }
            if (strpos($rule, '/') === false) {
                if (strcasecmp($ip, $rule) === 0) {
                    return true;
                }
                continue;
            }
            [$subnet, $bitsRaw] = explode('/', $rule, 2);
            $subnet = trim($subnet);
            $bits = (int)$bitsRaw;
            if (filter_var($subnet, FILTER_VALIDATE_IP) === false) {
                continue;
            }
            $subBin = @inet_pton($subnet);
            if ($subBin === false || strlen($subBin) !== strlen($ipBin)) {
                continue;
            }
            $maxBits = strlen($ipBin) * 8;
            if ($bits < 0 || $bits > $maxBits) {
                continue;
            }
            $bytes = intdiv($bits, 8);
            $rem = $bits % 8;
            if ($bytes > 0 && substr($ipBin, 0, $bytes) !== substr($subBin, 0, $bytes)) {
                continue;
            }
            if ($rem === 0) {
                return true;
            }
            $mask = (0xFF << (8 - $rem)) & 0xFF;
            if ((ord($ipBin[$bytes]) & $mask) === (ord($subBin[$bytes]) & $mask)) {
                return true;
            }
        }
        return false;
    }

    public static function dispatchTermy(): void
    {
        self::assertKey();
        if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
            self::json(['error' => 'Method Not Allowed'], 405);
        }
        $endpoint = trim((string)($_GET['endpoint'] ?? ''));
        $cat = LikespaConfig::int('legacy_api_termy_category', 16);
        switch ($endpoint) {
            case 'health':
                self::json([
                    'status' => 'ok',
                    'timestamp' => time(),
                    'php_version' => PHP_VERSION,
                    'server_time' => date('c'),
                ]);
                break;
            case 'get_categories':
                self::json(self::termyCategories($cat));
                break;
            case 'get_services':
                self::json(self::termyServices($cat));
                break;
            case 'get_personnel':
                self::json(self::termyPersonnel($cat));
                break;
            case 'get_client':
                self::json(self::getClient());
                break;
            case 'book_service':
                self::json(self::termyBook($cat, 'api_termy'));
                break;
            case 'get_my_orders':
                self::json(self::myOrders());
                break;
            case 'cancel_order':
                self::json(self::cancelOrder());
                break;
            default:
                self::json(['error' => 'Not Found'], 404);
        }
    }

    public static function dispatchFull(): void
    {
        self::assertKey();
        if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
            self::json(['error' => 'Method Not Allowed'], 405);
        }
        $endpoint = trim((string)($_GET['endpoint'] ?? ''));
        switch ($endpoint) {
            case 'health':
                self::json([
                    'status' => 'OK',
                    'timestamp' => time(),
                    'php_version' => PHP_VERSION,
                    'server_time' => date('c'),
                    'work_hours' => self::salonWorkHours(),
                ]);
                break;
            case 'get_categories':
                self::json(self::allCategories());
                break;
            case 'get_services':
                self::json(self::allServices());
                break;
            case 'get_personnel':
                self::json(self::termyPersonnel(0));
                break;
            case 'get_client':
                self::json(self::getClient());
                break;
            case 'book_service':
                self::json(self::fullBook());
                break;
            case 'get_my_orders':
                self::json(self::myOrders());
                break;
            case 'cancel_order':
                self::json(self::cancelOrder());
                break;
            case 'cancel_booking':
                self::json(self::cancelBooking());
                break;
            case 'free_terminal':
                self::json(self::freeTerminal());
                break;
            case 'get_employee_status':
                self::json(self::employeeStatus());
                break;
            case 'log_event':
                self::json(['ok' => 1]);
                break;
            default:
                // Termy-compatible subset also works on api.php
                if ($endpoint === '') {
                    self::json(['error' => 'Not Found'], 404);
                }
                self::json(['error' => 'Not Found'], 404);
        }
    }

    public static function dispatchApi1c(): void
    {
        self::assertKey();
        if (!class_exists(OnecClient::class, false)) {
            self::json(['error' => 'terminals unavailable'], 503);
        }
        $uri = (string)($_SERVER['REQUEST_URI'] ?? '');
        $path = (string)(parse_url($uri, PHP_URL_PATH) ?? '');
        $path = preg_replace('#^/api1c\.php#', '', $path) ?? '';
        $query = (string)(parse_url($uri, PHP_URL_QUERY) ?? '');
        $rel = $path . ($query !== '' ? '?' . $query : '');
        if ($rel === '' || $rel === '?') {
            $rel = '/' . ltrim((string)($_SERVER['PATH_INFO'] ?? ''), '/');
            if ($query !== '' && strpos($rel, '?') === false) {
                $rel .= '?' . $query;
            }
        }
        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $body = in_array($method, ['POST', 'PUT', 'PATCH'], true)
            ? (string)file_get_contents('php://input')
            : null;
        $res = OnecClient::proxy($method, $rel === '' ? '/' : $rel, $body);
        http_response_code((int)($res['http'] ?? 502));
        header('Content-Type: application/json; charset=utf-8');
        if (($res['body'] ?? '') !== '') {
            echo $res['body'];
        } else {
            echo json_encode([
                'error' => '1C server ERROR',
                'message' => (string)($res['error'] ?? ''),
            ], JSON_UNESCAPED_UNICODE);
        }
        exit;
    }

    /** @return array<string,mixed> */
    public static function diagnose(): array
    {
        $issues = [];
        $enabled = LikespaConfig::flag('legacy_api_enabled', false);
        if (!$enabled) {
            $issues[] = 'legacy_api_disabled';
        }
        if (!class_exists(BookingBook::class, false)) {
            $issues[] = 'booking_missing';
        }
        if (!class_exists(OrdersRepository::class, false)) {
            $issues[] = 'orders_missing';
        }
        if (!class_exists(ClientsRepository::class, false)) {
            $issues[] = 'clients_missing';
        }
        $key = trim(LikespaConfig::string('legacy_api_key', ''));
        $ips = LikespaConfig::legacyApiAllowedIps();
        return [
            'legacy_api_enabled' => $enabled,
            'legacy_api_key_set' => $key !== '',
            'legacy_api_allowed_ips' => $ips,
            'legacy_api_ip_gate' => $ips !== [],
            'termy_category' => LikespaConfig::int('legacy_api_termy_category', 16),
            'routes' => ['/api_termy.php', '/api.php', '/api1c.php', '/api1c.php/{*path}'],
            'soft_deps' => [
                'booking' => class_exists(BookingBook::class, false),
                'orders' => class_exists(OrdersRepository::class, false),
                'clients' => class_exists(ClientsRepository::class, false),
                'terminals' => class_exists(OnecClient::class, false),
                'procedures' => class_exists(ProceduresRepository::class, false),
            ],
            'issues' => $issues,
        ];
    }

    /** @param array<string,mixed> $payload */
    private static function json(array $payload, int $code = 200): void
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        $flags = JSON_UNESCAPED_UNICODE;
        if (!empty($_GET['debug'])) {
            $flags |= JSON_PRETTY_PRINT;
        }
        echo json_encode($payload, $flags);
        exit;
    }

    /** @return array<string,mixed> */
    private static function termyCategories(int $cat): array
    {
        $name = 'Termy';
        if (class_exists(CategoriesRepository::class, false)) {
            $c = CategoriesRepository::find($cat);
            if ($c !== null) {
                $name = (string)($c['name'] ?? $name);
            }
        }
        return ['categories' => [['id' => (string)$cat, 'name' => $name]]];
    }

    /** @return array<string,mixed> */
    private static function allCategories(): array
    {
        if (!class_exists(CategoriesRepository::class, false)) {
            return ['categories' => new stdClass()];
        }
        $res = CategoriesRepository::list(['limit' => 500, 'offset' => 0]);
        $out = [];
        foreach ($res['items'] ?? [] as $c) {
            if ((int)($c['hidden'] ?? 0) > 0) {
                continue;
            }
            $id = (int)($c['id'] ?? 0);
            if ($id < 1) {
                continue;
            }
            $key = (string)$id;
            $out[$key] = [
                'id' => $id,
                'name' => (string)($c['name'] ?? ''),
                'num' => (string)($c['num'] ?? ''),
                'parent_to' => (string)(int)($c['parent_id'] ?? 0),
                'contentstart' => '',
                'NO_CART' => !empty($c['no_cart']) ? '1' : '0',
            ];
        }
        return ['categories' => $out === [] ? new stdClass() : $out];
    }

    /** @return array<string,mixed> */
    private static function termyServices(int $cat): array
    {
        $date = trim((string)($_GET['date'] ?? date('Y-m-d')));
        $services = [];
        if (!class_exists(BookingCatalog::class, false)) {
            return ['services' => [], 'date' => $date];
        }
        foreach (BookingCatalog::listServices(1000) as $p) {
            if ($cat > 0 && (int)($p['category'] ?? 0) !== $cat) {
                continue;
            }
            $id = (int)($p['id'] ?? 0);
            $price = (float)($p['price3'] ?? 0);
            if ($price <= 0) {
                $price = (float)($p['price'] ?? 0);
            }
            $services[] = [
                'id' => (string)$id,
                'name' => (string)($p['name'] ?? ''),
                'price' => $price,
                'duration' => (int)($p['time_sec'] ?? 0),
                'category_id' => (string)(int)($p['category'] ?? 0),
            ];
        }
        return ['services' => $services, 'date' => $date];
    }

    /**
     * Android /api.php catalog: id-keyed map with id1c, descriptions, relations, optional eligibility.
     * Termy keeps termyServices() list shape — do not reuse this for api_termy.
     *
     * @return array<string,mixed>
     */
    private static function allServices(): array
    {
        $date = trim((string)($_GET['date'] ?? date('Y-m-d')));
        if ($date === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $date = date('Y-m-d');
        }
        $wantEligibility = !empty($_GET['include_booking_eligibility'])
            && (string)$_GET['include_booking_eligibility'] !== '0'
            && strtolower((string)$_GET['include_booking_eligibility']) !== 'false';
        $out = [];
        $eligibility = [];
        if (!class_exists(ProductsRepository::class, false)) {
            return self::fullServicesPayload($out, $date, $wantEligibility ? $eligibility : null);
        }
        $res = ProductsRepository::list([
            'enabled' => '1',
            'is_material' => '0',
            'limit' => 2000,
            'offset' => 0,
        ]);
        $leadSec = LikespaConfig::leadSecApi();
        foreach ($res['items'] ?? [] as $row) {
            $id = (int)($row['id'] ?? 0);
            if ($id < 1) {
                continue;
            }
            $onecId = trim((string)($row['onec_id'] ?? ''));
            if ($onecId === '') {
                continue;
            }
            $full = ProductsRepository::find($id);
            if ($full === null || empty($full['enabled']) || !empty($full['is_material'])) {
                continue;
            }
            $onecId = trim((string)($full['onec_id'] ?? ''));
            if ($onecId === '') {
                continue;
            }
            $price = (float)($full['price3'] ?? 0);
            if ($price <= 0) {
                $price = (float)($full['price'] ?? 0);
            }
            $listPrice = (float)($full['price'] ?? $price);
            $timeSec = max(0, (int)($full['time_sec'] ?? 0));
            $timeNet = max(0, (int)($full['time_net'] ?? 0));
            if ($timeSec < 1) {
                $timeSec = class_exists(BookingSlots::class, false) ? BookingSlots::DEFAULT_DURATION_SEC : 3600;
            }
            if ($timeNet < 1) {
                $timeNet = $timeSec;
            }
            // Same chill cap as BookingSlots::check — client "fits before close" must match engine.
            $duration = $timeSec;
            if (class_exists(BookingSlots::class, false)) {
                $capped = BookingSlots::durationWithChill($timeSec, $timeNet);
                $duration = (int)$capped['total_time'];
            }
            // Gson List<ServiceRelation>: JSON arrays of {id, benefit}, never object-maps / {}.
            $addons = [];
            $upgrades = [];
            if (class_exists(ProductRelationsRepository::class, false)) {
                foreach (ProductRelationsRepository::forProduct($id, true) as $rel) {
                    if (empty($rel['enabled'])) {
                        continue;
                    }
                    $toId = (int)($rel['product_to_id'] ?? 0);
                    if ($toId < 1) {
                        continue;
                    }
                    $relRow = [
                        'id' => (string)$toId,
                        'benefit' => (string)($rel['benefit'] ?? ''),
                    ];
                    $type = (string)($rel['type'] ?? '');
                    if ($type === 'addon') {
                        $addons[] = $relRow;
                    } elseif ($type === 'upgrade') {
                        $upgrades[] = $relRow;
                    }
                }
            }
            $key = (string)$id;
            $svc = [
                'id' => $key,
                'category' => (string)(int)($full['category'] ?? 0),
                'id1c' => $onecId,
                'name' => (string)($full['name'] ?? ''),
                'price' => $price,
                'price_without_discount' => $listPrice > 0 ? $listPrice : $price,
                'invite' => '0',
                'description' => (string)($full['descr_proc'] ?? ''),
                'description_after' => '',
                'description_price' => (string)($full['description'] ?? ''),
                'duration' => $duration,
                'duration_net' => $timeNet,
                'is_addon' => 0,
                'addons' => $addons,
                'upgrades' => $upgrades,
            ];
            if ($wantEligibility) {
                $eligibility[$key] = self::serviceEligibility($id, $date, $leadSec);
            }
            $out[$key] = $svc;
        }
        return self::fullServicesPayload($out, $date, $wantEligibility ? $eligibility : null);
    }

    /**
     * @param array<string,array<string,mixed>> $services
     * @param array<string,string>|null $eligibility top-level map when include_booking_eligibility
     * @return array<string,mixed>
     */
    private static function fullServicesPayload(array $services, string $date, ?array $eligibility = null): array
    {
        $payload = [
            'services' => $services === [] ? new stdClass() : $services,
            'date' => $date,
            // Salon calendar window (calendar settings). Slot engine uses this — NOT workweeks PRICE_COL / shift I 15:30.
            'work_hours' => self::salonWorkHours(),
        ];
        if ($eligibility !== null) {
            // Android reads only top-level booking_eligibility (not per-service field).
            $payload['booking_eligibility'] = $eligibility === [] ? new stdClass() : $eligibility;
        }
        if (isset($_GET['promo_code']) || isset($_GET['client_id'])) {
            $payload['promo'] = [
                'valid' => false,
                'error' => 'promo not available',
            ];
        }
        return $payload;
    }

    /** @return array{start:string,end:string,start_hour:int,start_minute:int,end_hour:int,end_minute:int} */
    private static function salonWorkHours(): array
    {
        $hs = 10;
        $ms = 0;
        $he = 22;
        $me = 0;
        if (class_exists(BookingAvailability::class, false)) {
            [$hs, $ms] = BookingAvailability::workDayStart();
            [$he, $me] = BookingAvailability::workDayEnd();
        }
        return [
            'start' => sprintf('%02d:%02d', $hs, $ms),
            'end' => sprintf('%02d:%02d', $he, $me),
            'start_hour' => $hs,
            'start_minute' => $ms,
            'end_hour' => $he,
            'end_minute' => $me,
        ];
    }

    private static function serviceEligibility(int $productId, string $date, int $leadSec, ?int $intervalSec = null): string
    {
        if ($productId < 1 || !class_exists(BookingAvailability::class, false)) {
            return 'no_masters';
        }
        $intervalSec = $intervalSec ?? LikespaConfig::slotIntervalSecApi();
        $slotOpts = ['interval_sec' => $intervalSec];
        try {
            $avail = BookingAvailability::forDay($date, [$productId], null, null, false, $leadSec, null, $slotOpts);
        } catch (Throwable $e) {
            return 'no_masters';
        }
        $hasSlots = false;
        foreach ($avail['operators'] ?? [] as $op) {
            $rawSlots = array_map('intval', $op['slots'] ?? []);
            $slots = class_exists(BookingSlots::class, false)
                ? BookingSlots::filterListSlots($rawSlots, $intervalSec)
                : $rawSlots;
            if ($slots !== []) {
                $hasSlots = true;
                break;
            }
        }
        if ($hasSlots) {
            return 'bookable';
        }
        $reason = (string)($avail['empty_reason'] ?? '');
        if ($reason === 'no_shifts' || $reason === 'none_can_do' || $reason === 'branch_unassigned') {
            return 'no_masters';
        }
        return 'no_time_slots';
    }

    /** @return array<string,mixed> */
    private static function termyPersonnel(int $cat): array
    {
        $empty = [
            'massage_therapists' => [],
            'equipment' => [],
            'administrators' => [],
        ];
        $date = trim((string)($_GET['date'] ?? ''));
        if ($date === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $date = date('Y-m-d');
        }
        $serviceId = (int)($_GET['service_id'] ?? 0);
        if ($serviceId < 1) {
            $services = self::termyServices($cat)['services'] ?? [];
            $serviceId = (int)(($services[0]['id'] ?? 0));
        }
        if ($serviceId < 1) {
            return $empty;
        }
        if ($cat > 0 && class_exists(ProductsRepository::class, false)) {
            $p = ProductsRepository::find($serviceId);
            if ($p === null || (int)($p['category'] ?? 0) !== $cat) {
                return $empty + ['error' => 'service_id not in catalog ' . $cat];
            }
        }
        if ($cat > 0 && !LikespaConfig::isTermyDateBookable($date)) {
            return $empty;
        }
        if (!class_exists(BookingAvailability::class, false)) {
            return $empty;
        }
        $leadSec = $cat > 0 ? LikespaConfig::leadSecTermy() : LikespaConfig::leadSecApi();
        $intervalSec = $cat > 0 ? LikespaConfig::slotIntervalSecTermy() : LikespaConfig::slotIntervalSecApi();
        $slotOpts = ['interval_sec' => $intervalSec];
        try {
            $avail = BookingAvailability::forDay($date, [$serviceId], null, null, false, $leadSec, null, $slotOpts);
        } catch (Throwable $e) {
            return $empty + ['error' => $e->getMessage()];
        }
        $shiftMetaByOp = [];
        if (class_exists(WorkweeksRepository::class, false)) {
            $dayStart = class_exists(BookingAvailability::class, false)
                ? BookingAvailability::parseDayStart($date)
                : strtotime($date . ' 00:00:00');
            if ($dayStart) {
                foreach (WorkweeksRepository::listForDay((int)$dayStart) as $shift) {
                    $oid = (int)($shift['id_operator'] ?? 0);
                    if ($oid < 1) {
                        continue;
                    }
                    $pc = class_exists(WorkweeksRepository::class, false)
                        ? WorkweeksRepository::normalizePriceCol((int)($shift['price_col'] ?? 1))
                        : max(1, (int)($shift['price_col'] ?? 1));
                    $range = WorkweeksRepository::shiftRangeForDay((int)$dayStart, $pc);
                    $shiftMetaByOp[$oid] = [
                        'price_col' => $pc,
                        'shift_label' => (string)($range['label'] ?? WorkweeksRepository::shiftLabel($pc)),
                        'shift_start' => $range !== null ? date('H:i', (int)$range['start']) : '',
                        'shift_end' => $range !== null ? date('H:i', (int)$range['end']) : '',
                    ];
                }
            }
        }

        $therapists = [];
        foreach ($avail['operators'] ?? [] as $op) {
            if (empty($op['available']) && ($op['slots'] ?? []) === []) {
                continue;
            }
            $rawSlots = array_map('intval', $op['slots'] ?? []);
            $slots = class_exists(BookingSlots::class, false)
                ? BookingSlots::filterListSlots($rawSlots, $intervalSec)
                : $rawSlots;
            $slotsHhmm = [];
            foreach ($slots as $ts) {
                $slotsHhmm[] = date('H:i', (int)$ts);
            }
            $nameParts = preg_split('/\s+/', trim((string)($op['name'] ?? '')), 3) ?: [];
            $opId = (int)$op['id'];
            $meta = $shiftMetaByOp[$opId] ?? [
                'price_col' => 0,
                'shift_label' => '',
                'shift_start' => '',
                'shift_end' => '',
            ];
            $therapists[] = [
                'id' => (string)$opId,
                'surname' => (string)($nameParts[0] ?? ''),
                'name' => (string)($nameParts[1] ?? ($nameParts[0] ?? '')),
                'patronimic' => (string)($nameParts[2] ?? ''),
                'gender' => 0,
                'bday' => '',
                'image_url' => '',
                'description' => '',
                'available_slots' => $slotsHhmm,
                'products' => $slotsHhmm !== [] ? [(string)$serviceId => $slotsHhmm[0]] : [],
                'startTime' => $slotsHhmm[0] ?? '',
                'endTime' => $slotsHhmm !== [] ? $slotsHhmm[count($slotsHhmm) - 1] : '',
                // Lane metadata; available_slots already clipped to PRICE_COL ∩ salon hours.
                'price_col' => (int)$meta['price_col'],
                'shift_label' => (string)$meta['shift_label'],
                'shift_start' => (string)$meta['shift_start'],
                'shift_end' => (string)$meta['shift_end'],
            ];
        }
        return [
            'massage_therapists' => $therapists,
            'equipment' => [],
            'administrators' => [],
            'work_hours' => self::salonWorkHours(),
        ];
    }

    /** @return array<string,mixed> */
    private static function getClient(): array
    {
        $phone = preg_replace('/\D+/', '', (string)($_GET['phone'] ?? '')) ?? '';
        if ($phone === '') {
            return ['error' => 'Missing required parameter: phone'];
        }
        if (strlen($phone) === 11 && $phone[0] === '8') {
            $phone = '7' . substr($phone, 1);
        }
        if (!class_exists(ClientsRepository::class, false)) {
            return ['error' => 'clients unavailable'];
        }
        $name = trim((string)($_GET['name'] ?? ''));
        $client = ClientsRepository::findByPhoneDigits($phone);
        if ($client === null) {
            $id = ClientsRepository::create(ClientsRepository::dataFromPost([
                'tel' => $phone,
                'name' => $name !== '' ? $name : $phone,
                'enabled' => '1',
            ]));
            $client = ClientsRepository::find($id);
        } elseif ($name !== '' && trim((string)($client['name'] ?? '')) === '') {
            $data = ClientsRepository::dataFromPost([
                'tel' => (string)($client['tel'] ?? $phone),
                'name' => $name,
                'mail' => (string)($client['mail'] ?? ''),
                'enabled' => !empty($client['enabled']) ? '1' : '0',
                'status_id' => (int)($client['status_id'] ?? 0),
            ]);
            ClientsRepository::update((int)$client['id'], $data);
            $client = ClientsRepository::find((int)$client['id']);
        }
        if ($client === null) {
            return ['error' => 'client create failed'];
        }
        $orders = [];
        if (class_exists(OrdersRepository::class, false)) {
            foreach (OrdersRepository::listFutureByClient((int)$client['id'], 20) as $o) {
                $orders[(string)$o['id']] = [
                    'id' => (string)$o['id'],
                    'dt_event' => (int)$o['dt_event'],
                    'status' => (string)$o['status'],
                    'summ' => (float)$o['summ'],
                ];
            }
        }
        // Legacy api.php: map keyed by procedure id (Android ClientResponse.procedures).
        $procs = [];
        if (class_exists(ProceduresRepository::class, false)) {
            $listed = ProceduresRepository::list([
                'id_user' => (int)$client['id'],
                'skip_viewer_scope' => true,
                'skip_total' => true,
                'order' => 'p.DTSTART DESC',
                'limit' => 100,
            ]);
            foreach ($listed['items'] as $row) {
                $pid = (string)(int)($row['id'] ?? 0);
                if ($pid === '0') {
                    continue;
                }
                $procs[$pid] = [
                    'DTCREATE' => (int)($row['dtcreate'] ?? 0),
                    'DTSTART' => (int)($row['dtstart'] ?? 0),
                    'DTEND' => (int)($row['dtend'] ?? 0),
                    'DTEND_PLAN' => (int)($row['dtend_plan'] ?? 0),
                    'ID_OPERATOR' => (int)($row['id_operator'] ?? 0),
                    'ID_ADMIN' => (int)($row['id_admin'] ?? 0),
                    'ID_GOOD' => (int)($row['id_good'] ?? 0),
                    'ID_TABLE' => (int)($row['id_table'] ?? 0),
                    'ID_TERMINAL' => (int)($row['id_terminal'] ?? 0),
                    'TYPE' => (int)($row['type'] ?? 0),
                    'SUMM' => (string)($row['summ'] ?? '0'),
                    'SUMM_DEFAULT' => (string)($row['summ_default'] ?? '0'),
                    'NOTICE' => (string)($row['notice'] ?? ''),
                    'ENABLED' => (string)(int)($row['enabled'] ?? 0),
                    'TOKEN' => (string)($row['token'] ?? ''),
                    '1C_ID' => (string)($row['onec_id'] ?? ''),
                    '1C_BRACELET' => (string)($row['onec_bracelet'] ?? ''),
                    'RESTORED' => (string)(int)($row['restored'] ?? 0),
                ];
            }
        }
        $onecId = '';
        $onecDtValid = '';
        if (class_exists(ClientOnecBindingsRepository::class, false)
            && ClientOnecBindingsRepository::tableReady()
        ) {
            $bind = ClientOnecBindingsRepository::findByClientId((int)$client['id']);
            if ($bind !== null) {
                $onecId = (string)($bind['onec_id'] ?? '');
                $onecDtValid = (string)(int)($bind['dt_valid'] ?? 0);
            }
        }
        return [
            'id' => (string)(int)$client['id'],
            'name' => (string)($client['name'] ?? ''),
            'gender' => (string)($client['gender'] ?? ''),
            'bday' => (string)($client['bday'] ?? ''),
            'status' => (string)($client['status_id'] ?? $client['status'] ?? '0'),
            'BONUS' => (float)($client['bonus'] ?? 0),
            'procedures' => $procs === [] ? new stdClass() : $procs,
            'orders' => $orders === [] ? new stdClass() : $orders,
            '1C_ID' => $onecId,
            '1C_DT_VALID' => $onecDtValid,
            '1C_BRACELET' => '',
            'ID_USER' => '',
        ];
    }

    /**
     * @param 'api_termy'|'api' $source
     * @return array<string,mixed>
     */
    private static function termyBook(int $cat, string $source = 'api_termy'): array
    {
        $serviceId = (int)($_GET['service_id'] ?? 0);
        $clientId = (int)($_GET['client_id'] ?? 0);
        $specialistId = (int)($_GET['specialist_id'] ?? $_GET['adminId'] ?? 0);
        $hour = (int)($_GET['hour'] ?? -1);
        $minute = (int)($_GET['minute'] ?? -1);
        $date = trim((string)($_GET['date'] ?? ''));
        $nowHm = date('H:i:s');
        if ($serviceId < 1 || $clientId < 1 || $specialistId < 1 || $hour < 0 || $minute < 0 || $date === '') {
            return [
                'error' => 'Missing required parameters: service_id, client_id, specialist_id, hour, minute, date',
                'booked' => 0,
            ];
        }
        if ($cat > 0 && class_exists(ProductsRepository::class, false)) {
            $p = ProductsRepository::find($serviceId);
            if ($p === null || (int)($p['category'] ?? 0) !== $cat) {
                return ['error' => 'service_id not in catalog ' . $cat, 'booked' => 0];
            }
        }
        $dayStart = strtotime($date . ' 00:00:00');
        if ($dayStart === false) {
            return ['error' => 'invalid date', 'booked' => 0, 'currentTime' => $nowHm];
        }
        if ($source !== 'api' && !LikespaConfig::isTermyDateBookable($date)) {
            return ['error' => 'date not available', 'booked' => 0, 'currentTime' => $nowHm];
        }
        $dtStart = (int)mktime($hour, $minute, 0, (int)date('n', $dayStart), (int)date('j', $dayStart), (int)date('Y', $dayStart));
        $client = class_exists(ClientsRepository::class, false) ? ClientsRepository::find($clientId) : null;
        if ($client === null) {
            return ['error' => 'client not found', 'booked' => 0, 'currentTime' => $nowHm];
        }
        $phone = preg_replace('/\D+/', '', (string)($client['tel'] ?? '')) ?? '';
        $bookIn = [
            'phone' => $phone,
            'client_id' => $clientId,
            'client_name' => (string)($client['name'] ?? ''),
            'product_ids' => [$serviceId],
            'operator_id' => $specialistId,
            'dt_start' => $dtStart,
            'source' => $source === 'api' ? 'api' : 'api_termy',
            'lead_sec' => $source === 'api'
                ? LikespaConfig::leadSecApi()
                : LikespaConfig::leadSecTermy(),
            'interval_sec' => $source === 'api'
                ? LikespaConfig::slotIntervalSecApi()
                : LikespaConfig::slotIntervalSecTermy(),
        ];
        if (isset($_GET['price']) && $_GET['price'] !== '') {
            $price = (float)$_GET['price'];
            $bookIn['cart_lines'] = [[
                'id' => $serviceId,
                'name' => '',
                'price' => $price,
                'price_original' => $price,
            ]];
        }
        try {
            $book = BookingBook::createOrder($bookIn);
        } catch (Throwable $e) {
            return [
                'currentTime' => $nowHm,
                'error' => $e->getMessage(),
                'booked' => 0,
                'reserved' => 0,
                'result' => [
                    'executable' => 0,
                    'selected_specialistId' => 0,
                    'selected_hour' => 0,
                    'selected_minute' => 0,
                    'changes' => [],
                    'rus' => $e->getMessage(),
                ],
                'totalTime' => 0,
                'updateInfo' => [],
            ];
        }
        $duration = 3600;
        if (class_exists(ProductsRepository::class, false)) {
            $p = ProductsRepository::find($serviceId);
            if ($p !== null) {
                $duration = max(300, (int)($p['time_sec'] ?? 3600));
            }
        }
        return [
            'currentTime' => $nowHm,
            'error' => '',
            'booked' => 1,
            'reserved' => 0,
            'result' => [
                'executable' => 1,
                'selected_specialistId' => (string)$specialistId,
                'selected_hour' => $hour,
                'selected_minute' => $minute,
                'changes' => new stdClass(),
                'order_id' => (int)$book['order_id'],
                'rus' => 'OK',
            ],
            'totalTime' => $duration,
            'updateInfo' => [],
        ];
    }

    /** @return array<string,mixed> */
    private static function fullBook(): array
    {
        $bookByOrder = !empty($_GET['bookByOrder']) || (string)($_GET['strict'] ?? '') === '1';
        $terminalId = (int)($_GET['terminalID'] ?? $_GET['terminalId'] ?? $_GET['terminalid'] ?? 0);
        $documentId = trim((string)($_GET['document_id'] ?? ''));
        $braceletId = trim((string)($_GET['bracelet_id'] ?? $_GET['braceletid'] ?? ''));
        if (!$bookByOrder && $terminalId > 0 && class_exists(TerminalBooking::class, false)) {
            $serviceId = (int)($_GET['service_id'] ?? 0);
            // Old api.php: ID_OPERATOR = specialist_id, ID_ADMIN = terminal adminId (settings).
            // Do not collapse adminId ?? specialist_id — that books the settings admin as the masseur.
            $specialistId = (int)($_GET['specialist_id'] ?? 0);
            $adminId = (int)($_GET['adminId'] ?? 0);
            $operatorId = $specialistId > 0 ? $specialistId : $adminId;
            $adminForProc = $adminId > 0 ? $adminId : $operatorId;
            $clientId = (int)($_GET['client_id'] ?? 0);
            $date = trim((string)($_GET['date'] ?? date('Y-m-d')));
            if ($date === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                $date = date('Y-m-d');
            }
            $hour = (int)($_GET['hour'] ?? date('G'));
            $minute = (int)($_GET['minute'] ?? 0);
            $nowHm = date('H:i:s');
            $dayStart = strtotime($date . ' 00:00:00');
            $dtStart = $dayStart !== false
                ? (int)mktime($hour, $minute, 0, (int)date('n', $dayStart), (int)date('j', $dayStart), (int)date('Y', $dayStart))
                : time();
            $duration = 3600;
            if (class_exists(ProductsRepository::class, false)) {
                $p = ProductsRepository::find($serviceId);
                if ($p !== null) {
                    $duration = max(300, (int)($p['time_sec'] ?? 3600));
                }
            }
            // Incomplete identity: return structured executable envelope (no raw TerminalBooking).
            if ($serviceId < 1 || $operatorId < 1) {
                return [
                    'currentTime' => $nowHm,
                    'error' => 'Missing required parameters: service_id, specialist_id/adminId',
                    'booked' => 0,
                    'reserved' => 0,
                    'result' => [
                        'executable' => 0,
                        'selected_specialistId' => 0,
                        'selected_hour' => 0,
                        'selected_minute' => 0,
                        'changes' => new stdClass(),
                        'rus' => 'Missing required parameters',
                    ],
                    'totalTime' => 0,
                    'updateInfo' => [],
                ];
            }
            $priceRaw = isset($_GET['price']) ? trim((string)$_GET['price']) : '';
            $price = $priceRaw !== '' ? (float)$priceRaw : 0.0;
            // Legacy api.php: procedure INSERT only when client+document+bracelet+price.
            // Otherwise soft-reserve terminal (ID_EXECUTOR) — no base_procedures row.
            // Order-only without identity remains /api_termy.php → BookingBook.
            $canWriteProcedure = $clientId > 0 && $documentId !== '' && $braceletId !== '' && $price > 0;
            if (!$canWriteProcedure) {
                $reserved = 0;
                if (class_exists(TerminalsRepository::class, false)) {
                    $reserved = TerminalsRepository::reserveExecutorSlot(
                        $terminalId,
                        $operatorId,
                        $dtStart,
                        $dtStart + $duration,
                        120
                    ) ? 1 : 0;
                }
                return [
                    'currentTime' => $nowHm,
                    'error' => '',
                    'booked' => 0,
                    'reserved' => $reserved,
                    'result' => [
                        'executable' => 1,
                        'selected_specialistId' => (string)$operatorId,
                        'selected_hour' => $hour,
                        'selected_minute' => $minute,
                        'changes' => new stdClass(),
                        'rus' => $reserved
                            ? 'OK'
                            : 'reserve failed',
                    ],
                    'totalTime' => $duration,
                    'updateInfo' => [],
                ];
            }
            // document_id = idSale from prior api1c.php/payment (procedure 1C_ID), not 1C client id.
            // Do not call OnecClient::sale again — funds already reserved by the terminal.
            $onecClientId = trim((string)($_GET['onec_client_id'] ?? $_GET['onecClientId'] ?? ''));
            $bookIn = [
                'product_id' => $serviceId,
                'operator_id' => $operatorId,
                'admin_id' => $adminForProc,
                'terminal_id' => $terminalId,
                'dt_start' => $dtStart,
                'client_id' => $clientId,
                'sale_id' => $documentId,
                'onec_bracelet' => $braceletId,
                'disable_1c' => !empty($_GET['disable1C']),
                'lead_sec' => LikespaConfig::leadSecApi(),
                'interval_sec' => LikespaConfig::slotIntervalSecApi(),
                'price' => $price,
            ];
            if ($onecClientId !== '') {
                $bookIn['onec_client_id'] = $onecClientId;
            }
            $res = TerminalBooking::book($bookIn);
            $ok = !empty($res['ok']);
            $err = $ok ? '' : (string)($res['error'] ?? 'book failed');
            $result = [
                'executable' => $ok ? 1 : 0,
                'selected_specialistId' => (string)$operatorId,
                'selected_hour' => $hour,
                'selected_minute' => $minute,
                'changes' => new stdClass(),
                'rus' => $ok ? 'OK' : $err,
            ];
            if ($ok && isset($res['procedure_id'])) {
                $result['procedure_id'] = (int)$res['procedure_id'];
            }
            return [
                'currentTime' => $nowHm,
                'error' => $err,
                'booked' => $ok ? 1 : 0,
                'reserved' => 0,
                'result' => $result,
                'totalTime' => $ok ? $duration : 0,
                'updateInfo' => [],
            ];
        }
        return self::termyBook(0, 'api');
    }

    /** @return array<string,mixed> */
    private static function myOrders(): array
    {
        $clientId = (int)($_GET['client_id'] ?? 0);
        if ($clientId < 1) {
            return ['error' => 'client_id required', 'orders' => []];
        }
        if (!class_exists(OrdersRepository::class, false)) {
            return ['error' => 'orders unavailable', 'orders' => []];
        }
        $orders = [];
        foreach (OrdersRepository::listFutureByClient($clientId, 100) as $o) {
            $orders[] = [
                'id' => (string)$o['id'],
                'uid' => (string)($o['uid'] ?? ''),
                'dt_event' => (int)$o['dt_event'],
                'id_cosmetolog' => (int)$o['id_cosmetolog'],
                'status' => (string)$o['status'],
                'summ' => (float)$o['summ'],
                'cart' => $o['cart_lines'] ?? [],
            ];
        }
        return ['orders' => $orders];
    }

    /** @return array<string,mixed> */
    private static function cancelOrder(): array
    {
        $orderId = (int)($_GET['order_id'] ?? $_GET['booking_id'] ?? 0);
        $clientId = (int)($_GET['client_id'] ?? 0);
        if ($orderId < 1 || $clientId < 1) {
            return ['error' => 'order_id and client_id required', 'cancelled' => 0];
        }
        if (!class_exists(OrdersRepository::class, false)) {
            return ['error' => 'orders unavailable', 'cancelled' => 0];
        }
        $reason = trim((string)($_GET['reason'] ?? ''));
        $res = OrdersRepository::cancelForClient($orderId, $clientId, $reason);
        return [
            'cancelled' => !empty($res['ok']) ? 1 : 0,
            'error' => empty($res['ok']) ? (string)($res['error'] ?? '') : '',
        ];
    }

    /** @return array<string,mixed> */
    private static function cancelBooking(): array
    {
        $bookingId = (int)($_GET['booking_id'] ?? $_GET['procedure_id'] ?? 0);
        if ($bookingId < 1 || !class_exists(TerminalBooking::class, false)) {
            return ['error' => 'booking_id required', 'cancelled' => 0];
        }
        // Unsale in 1C (same as /t). Legacy oper cancel_booking skipped 1C; that left
        // charged sales in remittances after local cancel → restore asymmetry.
        $res = TerminalBooking::cancel($bookingId, true, !empty($_GET['disable1C']));
        return [
            'cancelled' => !empty($res['ok']) ? 1 : 0,
            'error' => empty($res['ok']) ? (string)($res['error'] ?? '') : '',
        ];
    }

    /** @return array<string,mixed> */
    private static function freeTerminal(): array
    {
        $terminalId = (int)($_GET['terminalID'] ?? $_GET['terminalId'] ?? $_GET['terminalid'] ?? 0);
        if ($terminalId < 1 || !class_exists(TerminalsRepository::class, false)) {
            return ['error' => 'terminalId required', 'result' => 0, 'freed' => 0];
        }
        TerminalsRepository::clearExecutorLock($terminalId);
        return ['result' => 1, 'freed' => 1];
    }

    /** @return array<string,mixed> */
    private static function employeeStatus(): array
    {
        $phone = preg_replace('/\D+/', '', (string)($_GET['phone'] ?? '')) ?? '';
        if ($phone === '' || !class_exists(UsersRepository::class, false)) {
            return ['error' => 'phone required'];
        }
        $users = UsersRepository::list(['q' => $phone, 'limit' => 5, 'offset' => 0]);
        $item = $users['items'][0] ?? null;
        if ($item === null) {
            return ['found' => 0];
        }
        return [
            'found' => 1,
            'id' => (int)$item['id'],
            'name' => (string)($item['name'] ?? ''),
            'login' => (string)($item['login'] ?? ''),
        ];
    }
}
