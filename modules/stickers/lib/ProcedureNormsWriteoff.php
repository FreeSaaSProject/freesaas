<?php
declare(strict_types=1);

/**
 * Auto-writeoff consumables from norms when a procedure is created.
 *
 * Restores the legacy clinic behaviour: tech-card (`base_good_defaults` via ID_PROC =
 * catalog product id) → sticker outs on an act linked to the journal procedure.
 * Off by default (`stickers.procedure_auto_writeoff=0`).
 */
final class ProcedureNormsWriteoff
{
    public static function isEnabled(): bool
    {
        return (int)Config::get('stickers', 'procedure_auto_writeoff', '0') === 1;
    }

    public static function setEnabled(bool $on): void
    {
        Config::set('stickers', 'procedure_auto_writeoff', $on ? '1' : '0');
    }

    /**
     * EventBus `procedures.created` listener.
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public static function onProcedureCreated(array $payload): array
    {
        if (!self::isEnabled()) {
            return $payload;
        }
        $procId = (int)($payload['id'] ?? 0);
        if ($procId < 1) {
            return $payload;
        }
        $userId = Auth::userId();
        if ($userId < 1) {
            $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
            $userId = (int)($data['id_admin'] ?? $data['id_operator'] ?? 0);
        }
        if ($userId < 1) {
            return $payload;
        }
        try {
            $payload['norms_writeoff'] = self::run($procId, $userId);
        } catch (Throwable $e) {
            // Never fail procedure create because of stock.
            $payload['norms_writeoff'] = [
                'ok' => false,
                'error' => $e->getMessage(),
            ];
        }
        return $payload;
    }

    /**
     * @return array{
     *   ok:bool,
     *   skipped?:string,
     *   act_id?:int,
     *   lines?:list<array<string,mixed>>,
     *   shortfalls?:list<array<string,mixed>>
     * }
     */
    public static function run(int $procId, int $userId): array
    {
        if ($procId < 1 || $userId < 1) {
            return ['ok' => false, 'skipped' => 'params'];
        }
        if (!ModuleManager::isEnabled('norms') || !Database::tableExists('base_good_defaults')) {
            return ['ok' => true, 'skipped' => 'norms_off'];
        }
        if (!Database::tableExists('base_acts2_out') || !Database::tableExists('base_good_sticker_ins')) {
            return ['ok' => true, 'skipped' => 'stickers_schema'];
        }
        if (!class_exists('ProceduresRepository', false)) {
            return ['ok' => true, 'skipped' => 'procedures'];
        }
        $proc = ProceduresRepository::find($procId);
        if (!$proc) {
            return ['ok' => false, 'skipped' => 'proc_missing'];
        }
        if ((int)($proc['enabled'] ?? 1) !== 1) {
            return ['ok' => true, 'skipped' => 'disabled'];
        }
        $productId = (int)($proc['id_good'] ?? 0);
        if ($productId < 1) {
            return ['ok' => true, 'skipped' => 'no_product'];
        }

        // Idempotent: one auto-act per procedure.
        $existing = Acts2OutRepository::findIdByProc($procId);
        if ($existing > 0) {
            return ['ok' => true, 'skipped' => 'already', 'act_id' => $existing];
        }

        if (!class_exists('NormsRepository', false)) {
            require_once base_path('modules/norms/lib/NormsRepository.php');
        }
        $items = NormsRepository::list(['id_proc' => $productId, 'limit' => 500, 'offset' => 0])['items'] ?? [];
        if ($items === []) {
            return ['ok' => true, 'skipped' => 'no_norms'];
        }

        $branchId = (int)($proc['id_branch'] ?? 0);
        $stockId = 0;
        if (class_exists('StocksRepository', false)) {
            $stockId = (int)(StocksRepository::defaultForStaff($userId, $branchId) ?? 0);
        }
        if ($stockId < 1) {
            return ['ok' => false, 'skipped' => 'no_stock'];
        }

        $actId = Acts2OutRepository::create([
            'id_event' => 0,
            'id_proc' => $procId,
            'id_good' => $productId,
            'id_stock' => $stockId,
            'descr' => t('stickers.writeoff.auto_proc_descr', ['id' => $procId]),
        ], $userId);

        $lines = [];
        $shortfalls = [];
        foreach ($items as $norm) {
            $goodId = (int)($norm['id_good'] ?? 0);
            $need = (float)($norm['qtyu2'] ?? $norm['qtyu'] ?? 0);
            if ($goodId < 1 || $need <= 0) {
                continue;
            }
            $r = self::consumeFifo($userId, $actId, $stockId, $goodId, $need, $procId);
            $lines[] = [
                'id_good' => $goodId,
                'need' => $need,
                'written' => $r['written'],
                'outs' => $r['outs'],
            ];
            if ($r['written'] + 0.0001 < $need) {
                $shortfalls[] = [
                    'id_good' => $goodId,
                    'need' => $need,
                    'written' => $r['written'],
                ];
            }
        }

        return [
            'ok' => true,
            'act_id' => $actId,
            'lines' => $lines,
            'shortfalls' => $shortfalls,
        ];
    }

    /**
     * FIFO deplete open stickers for good+stock into $actId.
     *
     * @return array{written:float,outs:list<int>}
     */
    private static function consumeFifo(
        int $userId,
        int $actId,
        int $stockId,
        int $goodId,
        float $need,
        int $procId
    ): array {
        $written = 0.0;
        $outs = [];
        $stickers = StickerInsRepository::listOpenFifo($goodId, $stockId);
        foreach ($stickers as $row) {
            if ($written + 0.0001 >= $need) {
                break;
            }
            // Soft-activate in manual mode (same as StickerWriteoff::execute).
            if ((int)$row['dt_print'] < 1) {
                if (!StickerActivation::manualAllowed()) {
                    continue;
                }
                Database::pdo()->prepare(
                    'UPDATE base_good_sticker_ins SET DT_PRINT = ? WHERE ID = ? AND DT_PRINT = 0'
                )->execute([time(), (int)$row['id']]);
                $row['dt_print'] = time();
            }
            $left = StickerInsRepository::remaining($row);
            if ($left <= 0) {
                continue;
            }
            $take = min($left, $need - $written);
            $r = StickerWriteoff::execute($userId, (int)$row['id'], [
                'amount' => $take,
                'act_id' => $actId,
                'skip_perm' => true,
                'descr' => t('stickers.writeoff.auto_proc_line', [
                    'proc' => $procId,
                    'qty' => $take,
                ]),
            ]);
            if (empty($r['success'])) {
                continue;
            }
            $written += $take;
            if (!empty($r['details']['out_id'])) {
                $outs[] = (int)$r['details']['out_id'];
            }
        }
        return ['written' => round($written, 3), 'outs' => $outs];
    }
}
