<?php
declare(strict_types=1);

/**
 * Order-mode book: advance row in base_orders (pay later on floor).
 */
final class BookingBook
{
    /**
     * @param array{
     *   phone:string,
     *   client_id?:int,
     *   client_name?:string,
     *   product_ids:list<int>,
     *   cart_lines?:list<array{id:int,name?:string,price?:float,price_original?:float}>,
     *   operator_id:int,
     *   dt_start:int,
     *   comment?:string,
     *   mail?:string,
     *   free_ticket?:int,
     *   source?:string
     * } $input
     * @return array{order_id:int,uid:string,dt_start:int,operator_id:int,summ:float,client_id:int,client_created:bool}
     */
    public static function createOrder(array $input): array
    {
        if (class_exists(AiEmpQaContext::class, false) && AiEmpQaContext::blocksSideEffects()) {
            // Isolated contour: validate shape but do not occupy a real slot.
            AiEmpQaContext::noteBlocked('booking');
            $phone = preg_replace('/\D+/', '', (string)($input['phone'] ?? '')) ?? '';
            $operatorId = (int)($input['operator_id'] ?? 0);
            $dtStart = (int)($input['dt_start'] ?? 0);
            $productIds = array_values(array_filter(array_map('intval', $input['product_ids'] ?? [])));
            if ($phone === '' || $operatorId < 1 || $dtStart < 1 || $productIds === []) {
                throw new InvalidArgumentException(t('booking.err.products'));
            }
            $payload = [
                'ok' => true,
                'dry_run' => true,
                'qa' => true,
                'order_id' => 0,
                'uid' => 'qa-dry-run',
                'dt_start' => $dtStart,
                'operator_id' => $operatorId,
                'summ' => 0.0,
                'client_id' => 0,
                'client_created' => false,
                'product_ids' => $productIds,
                'phone' => $phone,
                'message' => 'qa_booking_simulated',
            ];
            AiEmpQaContext::noteDryRun('booking', $payload, [
                'dt_start' => $dtStart,
                'operator_id' => $operatorId,
                'product_ids' => $productIds,
                'phone' => $phone,
            ]);
            return $payload;
        }
        if (!class_exists(OrdersRepository::class, false) || !Database::tableExists('base_orders')) {
            throw new RuntimeException(t('booking.err.orders'));
        }

        $phone = preg_replace('/\D+/', '', (string)($input['phone'] ?? '')) ?? '';
        if ($phone === '') {
            throw new InvalidArgumentException(t('booking.err.phone'));
        }
        if (strlen($phone) === 11 && $phone[0] === '8') {
            $phone = '7' . substr($phone, 1);
        }
        if (class_exists(ClientsRepository::class, false)) {
            $gateClient = ClientsRepository::findByPhoneDigits($phone);
            if ($gateClient !== null && !ClientsRepository::canBookOnline($gateClient)) {
                throw new RuntimeException(t('booking.err.blocked_online'));
            }
        }
        $clientName = trim((string)($input['client_name'] ?? ''));
        $operatorId = (int)($input['operator_id'] ?? 0);
        if ($operatorId < 1) {
            throw new InvalidArgumentException(t('booking.err.operator'));
        }
        $dtStart = (int)($input['dt_start'] ?? 0);
        if ($dtStart < 1) {
            throw new InvalidArgumentException(t('booking.err.dt_start'));
        }
        // Keep duplicates (qty) for duration; unique only for empty check.
        $productIds = array_values(array_filter(
            array_map('intval', $input['product_ids'] ?? []),
            static fn (int $id): bool => $id > 0
        ));
        if ($productIds === []) {
            throw new InvalidArgumentException(t('booking.err.products'));
        }

        $leadSec = isset($input['lead_sec']) ? max(0, (int)$input['lead_sec']) : null;
        $inputBranch = isset($input['branch_id']) ? (int)$input['branch_id'] : (int)($input['id_branch'] ?? 0);
        if ($inputBranch < 1 && class_exists('BranchContext', false)) {
            $inputBranch = AppRuntime::isStorefront()
                ? BranchContext::storefrontBranchId()
                : (BranchContext::isActive() ? BranchContext::currentBranchId() : 0);
        }
        $assertOpts = [];
        if (isset($input['interval_sec'])) {
            $assertOpts['interval_sec'] = BookingSlots::normalizeIntervalSec(
                (int)$input['interval_sec'],
                BookingSlots::INTERVAL_SEC
            );
        }
        if ($inputBranch > 0) {
            $assertOpts['branch_id'] = $inputBranch;
        }

        $lines = [];
        $summ = 0.0;
        if (!empty($input['cart_lines']) && is_array($input['cart_lines'])) {
            foreach ($input['cart_lines'] as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $id = (int)($row['id'] ?? 0);
                if ($id < 1) {
                    continue;
                }
                $price = (float)($row['price'] ?? 0);
                $priceOrig = (float)($row['price_original'] ?? $price);
                $lines[] = [
                    'id' => $id,
                    'name' => (string)($row['name'] ?? ''),
                    'price' => $price,
                    'price_original' => $priceOrig > 0 ? $priceOrig : $price,
                ];
                $summ += $price;
            }
        }
        if ($lines === []) {
            $products = BookingAvailability::loadProducts($productIds);
            foreach ($products as $p) {
                $full = ProductsRepository::find((int)$p['id']);
                if ($full && $inputBranch > 0 && class_exists('BranchCatalog', false)) {
                    $price = BranchCatalog::effectivePrice($full, $inputBranch, 'price3');
                } else {
                    $price = $full ? (float)($full['price3'] ?? 0) : 0.0;
                    if ($price <= 0 && $full) {
                        $price = (float)($full['price'] ?? 0);
                    }
                }
                $lines[] = [
                    'id' => (int)$p['id'],
                    'name' => (string)$p['name'],
                    'price' => $price,
                    'price_original' => $price,
                ];
                $summ += $price;
            }
        }

        $clientCreated = false;
        $clientId = max(0, (int)($input['client_id'] ?? 0));
        if (class_exists(ClientsRepository::class, false) && Database::tableExists('base_clients')) {
            $client = null;
            if ($clientId > 0) {
                $client = ClientsRepository::find($clientId);
                if ($client !== null) {
                    $telDigits = preg_replace('/\D+/', '', (string)($client['tel'] ?? '')) ?? '';
                    if ($telDigits !== '' && $telDigits !== $phone) {
                        // Stale pick — fall back to phone match / create
                        $client = null;
                        $clientId = 0;
                    }
                } else {
                    $clientId = 0;
                }
            }
            if ($client === null) {
                $client = ClientsRepository::findByTel($phone);
            }
            if ($client === null && strlen($phone) >= 10) {
                // try last-10 match via list
                $tail = substr($phone, -10);
                $found = ClientsRepository::list([
                    'q' => $tail,
                    'enabled' => null,
                    'limit' => 5,
                    'offset' => 0,
                ]);
                foreach ($found['items'] as $row) {
                    $digits = preg_replace('/\D+/', '', (string)($row['tel'] ?? '')) ?? '';
                    if ($digits === $phone || substr($digits, -10) === $tail) {
                        $client = $row;
                        break;
                    }
                }
            }
            if (is_array($client)) {
                $clientId = (int)($client['id'] ?? 0);
                if ($clientName === '') {
                    $clientName = trim((string)($client['name'] ?? ''));
                }
            } else {
                $createName = $clientName !== '' ? $clientName : $phone;
                $clientId = ClientsRepository::create(ClientsRepository::dataFromPost([
                    'tel' => $phone,
                    'name' => $createName,
                    'mail' => (string)($input['mail'] ?? ''),
                    'enabled' => '1',
                ]));
                $clientCreated = true;
            }
        }

        $payload = [
            'phone' => $phone,
            'mail' => (string)($input['mail'] ?? ''),
            'comment' => (string)($input['comment'] ?? ''),
            'cart_lines' => $lines,
            'summ' => round($summ, 2),
            'summ_real' => round($summ, 2),
            'status' => 'cashComplete',
            'dt_event' => $dtStart,
            'id_user' => $clientId,
            'id_cosmetolog' => $operatorId,
            'free_ticket' => !empty($input['free_ticket']) ? 1 : 0,
            'source' => (string)($input['source'] ?? ''),
        ];

        $before = EventBus::emit('booking.book.before', [
            'input' => $input,
            'payload' => $payload,
            'error' => null,
        ]);
        if (!empty($before['error'])) {
            throw new RuntimeException((string)$before['error']);
        }
        if (isset($before['payload']) && is_array($before['payload'])) {
            $payload = $before['payload'];
        }
        $effBranch = max(0, (int)($payload['id_branch'] ?? $inputBranch));
        if ($effBranch > 0) {
            $assertOpts['branch_id'] = $effBranch;
            $payload['id_branch'] = $effBranch;
        }
        $summ = round((float)($payload['summ'] ?? $summ), 2);

        $source = (string)($payload['source'] ?? '');
        $activeLimit = ($source !== 'staff' && empty($input['skip_active_limit']) && class_exists(BookingConfig::class, false))
            ? BookingConfig::maxActiveOrdersPerPhone()
            : 0;

        $runBooked = static function () use ($productIds, $operatorId, $dtStart, $leadSec, $assertOpts, $payload, $effBranch, $activeLimit, $phone, $clientId): ?array {
            if ($activeLimit > 0) {
                $activeCount = OrdersRepository::countActiveUpcomingByPhone($phone, $clientId);
                if ($activeCount >= $activeLimit) {
                    throw new RuntimeException(t('booking.err.active_orders_limit', ['limit' => $activeLimit]));
                }
            }
            $bookFn = static function () use ($productIds, $operatorId, $dtStart, $leadSec, $assertOpts, $payload, $effBranch): array {
                return BookingLock::withOperatorDay(
                    $operatorId,
                    $dtStart,
                    10,
                    static function () use ($productIds, $operatorId, $dtStart, $leadSec, $assertOpts, $payload, $effBranch): array {
                        BookingValidate::assertSlot(
                            $productIds,
                            $operatorId,
                            $dtStart,
                            null,
                            false,
                            $leadSec,
                            null,
                            $assertOpts
                        );
                        if (class_exists('ResourceBooking', false) && ResourceBooking::ready()) {
                            $products = BookingAvailability::loadProducts($productIds);
                            $probe = BookingSlots::check(
                                $products,
                                $operatorId,
                                [],
                                $dtStart,
                                $dtStart + 86400
                            );
                            $duration = max(BookingSlots::INTERVAL_SEC, (int)$probe['totalTime']);
                            ResourceBooking::assertWindow($productIds, $dtStart, $dtStart + $duration, null, $effBranch);
                        }
                        $orderId = OrdersRepository::create($payload);
                        $row = OrdersRepository::find($orderId);
                        if (is_array($row) && class_exists('ResourceBooking', false) && ResourceBooking::ready()) {
                            ResourceBooking::syncOrder($row);
                        }
                        return ['order_id' => $orderId, 'row' => $row];
                    }
                );
            };
            return class_exists('ResourceBooking', false) && ResourceBooking::ready()
                ? ResourceBooking::withDayLock($dtStart, $productIds, 10, $bookFn)
                : $bookFn();
        };

        $locked = $activeLimit > 0
            ? BookingLock::withPhone($phone, 10, $runBooked)
            : $runBooked();
        if ($locked === null) {
            throw new RuntimeException(t('booking.err.lock_busy'));
        }
        $orderId = (int)$locked['order_id'];
        $row = is_array($locked['row'] ?? null) ? $locked['row'] : OrdersRepository::find($orderId);

        EventBus::emit('booking.book.after', [
            'order_id' => $orderId,
            'payload' => $payload,
            'row' => $row,
        ]);

        return [
            'order_id' => $orderId,
            'uid' => (string)($row['uid'] ?? ''),
            'dt_start' => $dtStart,
            'operator_id' => $operatorId,
            'summ' => round($summ, 2),
            'client_id' => $clientId,
            'client_created' => $clientCreated,
        ];
    }
}
