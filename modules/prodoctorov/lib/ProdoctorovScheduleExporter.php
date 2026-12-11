<?php
declare(strict_types=1);

final class ProdoctorovScheduleExporter
{
    /**
     * ProDoctorov rule: online booking activates when >= 3 doctors and >= 30% of active staff are enabled.
     *
     * @return array{ready:bool,enabled:int,total:int,pct:int}
     */
    public static function readiness(): array
    {
        $staff = UsersRepository::listEnabledStaff();
        $total = count($staff);
        $enabled = count(ProdoctorovRepository::listDoctors(true));
        $pct = $total > 0 ? (int)round(($enabled / $total) * 100) : 0;
        $ready = $enabled >= 3 && $pct >= 30;
        return [
            'ready' => $ready,
            'enabled' => $enabled,
            'total' => $total,
            'pct' => $pct,
        ];
    }

    /**
     * Build and push free slots for the next horizon_days to MedFlex.
     *
     * @return array{ok:bool,mode:string,doctors:int,slots:int,error:string}
     */
    public static function pushSchedule(): array
    {
        $doctors = ProdoctorovRepository::listDoctors(true);
        $horizon = ProdoctorovConfig::horizonDays();
        $stepSec = ProdoctorovConfig::slotStepMin() * 60;
        $clinicId = ProdoctorovConfig::clinicExternalId();

        $schedulePayload = [
            'clinic_id' => $clinicId,
            'generated_at' => gmdate('c'),
            'doctors' => [],
        ];
        $totalSlots = 0;

        foreach ($doctors as $doc) {
            $userId = (int)($doc['USER_ID'] ?? 0);
            $primaryProductId = (int)($doc['PRIMARY_PRODUCT_ID'] ?? 0);
            if ($userId < 1 || $primaryProductId < 1) {
                continue;
            }
            $docSlots = [];
            for ($i = 0; $i < $horizon; $i++) {
                $dateYmd = date('Y-m-d', strtotime('+' . $i . ' day'));
                if (!class_exists(BookingAvailability::class, false)) {
                    break;
                }
                $day = BookingAvailability::forDay(
                    $dateYmd,
                    [$primaryProductId],
                    $userId,
                    null,
                    false,
                    null,
                    null,
                    ['interval_sec' => $stepSec]
                );
                foreach ($day['operators'] ?? [] as $op) {
                    if ((int)($op['id'] ?? 0) !== $userId) {
                        continue;
                    }
                    foreach ($op['slots_detail'] ?? [] as $slot) {
                        $dtStart = (int)($slot['dt_start'] ?? 0);
                        if ($dtStart > 0) {
                            $docSlots[] = [
                                'date' => $dateYmd,
                                'time' => (string)($slot['time'] ?? date('H:i', $dtStart)),
                                'dt_start' => $dtStart,
                            ];
                            $totalSlots++;
                        }
                    }
                }
            }
            $schedulePayload['doctors'][] = [
                'external_id' => (string)($doc['EXTERNAL_ID'] ?? ''),
                'user_id' => $userId,
                'specialty' => (string)($doc['SPECIALTY'] ?? ''),
                'age_min' => (int)($doc['AGE_MIN'] ?? 0),
                'age_max' => (int)($doc['AGE_MAX'] ?? 99),
                'slots' => $docSlots,
            ];
        }

        $res = MedflexClient::pushSchedule($schedulePayload);
        $doctorCount = count($schedulePayload['doctors']);
        ProdoctorovRepository::addLog(
            'push_schedule',
            $res['ok'] ? 'ok' : 'error',
            sprintf('mode=%s doctors=%d slots=%d %s', $res['mode'], $doctorCount, $totalSlots, $res['error'])
        );

        return [
            'ok' => $res['ok'],
            'mode' => $res['mode'],
            'doctors' => $doctorCount,
            'slots' => $totalSlots,
            'error' => $res['error'],
        ];
    }

    /**
     * Push mapped catalog services to MedFlex.
     *
     * @return array{ok:bool,mode:string,services:int,error:string}
     */
    public static function pushServices(): array
    {
        $rows = ProdoctorovRepository::listServices(true);
        $items = [];
        foreach ($rows as $row) {
            $productId = (int)($row['PRODUCT_ID'] ?? 0);
            if ($productId < 1) {
                continue;
            }
            $prod = Database::fetchOne(
                'SELECT ID, NAME, PRICE, TIME FROM base_goods WHERE ID = ? LIMIT 1',
                [$productId]
            );
            if (!is_array($prod)) {
                continue;
            }
            $items[] = [
                'product_id' => $productId,
                'external_id' => (string)($row['EXTERNAL_ID'] ?? ''),
                'name' => (string)($prod['NAME'] ?? ''),
                'price' => (float)($prod['PRICE'] ?? 0),
                'duration_min' => max(5, (int)round(((int)($prod['TIME'] ?? 0)) / 60)),
            ];
        }

        $payload = [
            'clinic_id' => ProdoctorovConfig::clinicExternalId(),
            'services' => $items,
        ];
        $res = MedflexClient::pushServices($payload);
        ProdoctorovRepository::addLog(
            'push_services',
            $res['ok'] ? 'ok' : 'error',
            sprintf('mode=%s services=%d %s', $res['mode'], count($items), $res['error'])
        );

        return [
            'ok' => $res['ok'],
            'mode' => $res['mode'],
            'services' => count($items),
            'error' => $res['error'],
        ];
    }

    /**
     * Sync doctor ratings from MedFlex clinic open token.
     *
     * @return array{ok:bool,mode:string,updated:int,error:string}
     */
    public static function syncDoctorMeta(): array
    {
        $res = MedflexClient::fetchDoctorMeta();
        if (!$res['ok']) {
            ProdoctorovRepository::addLog('sync_meta', 'error', $res['error']);
            return ['ok' => false, 'mode' => $res['mode'], 'updated' => 0, 'error' => $res['error']];
        }

        $updated = 0;
        foreach ($res['items'] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $extId = trim((string)($item['id'] ?? $item['external_id'] ?? ''));
            if ($extId === '') {
                continue;
            }
            $doc = ProdoctorovRepository::getDoctorByExternalId($extId);
            if ($doc === null) {
                continue;
            }
            $rating = isset($item['rating']) && is_numeric($item['rating']) ? (float)$item['rating'] : null;
            $reviewsCount = (int)($item['reviews_count'] ?? 0);
            ProdoctorovRepository::updateDoctorMeta((int)$doc['USER_ID'], $rating, $reviewsCount);
            $updated++;
        }

        ProdoctorovRepository::addLog('sync_meta', 'ok', sprintf('mode=%s updated=%d', $res['mode'], $updated));
        return ['ok' => true, 'mode' => $res['mode'], 'updated' => $updated, 'error' => ''];
    }
}
