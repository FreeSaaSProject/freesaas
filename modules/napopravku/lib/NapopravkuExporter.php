<?php
declare(strict_types=1);

final class NapopravkuExporter
{
    /**
     * Push clinics, doctors, and mapped services to NaPopravku RTA API (daily).
     *
     * @return array{ok:bool,mode:string,clinics:int,doctors:int,services:int,error:string}
     */
    public static function pushCatalog(): array
    {
        $clinicExtId = NapopravkuConfig::clinicExternalId();
        $clinicName = NapopravkuConfig::clinicName();
        $clinics = [];
        if ($clinicExtId !== '') {
            $clinics[] = [
                'mis_clinic_id' => $clinicExtId,
                'name' => $clinicName !== '' ? $clinicName : $clinicExtId,
            ];
        }

        $staffNames = [];
        foreach (UsersRepository::listEnabledStaff() as $st) {
            $staffNames[(int)$st['id']] = (string)($st['name'] ?: $st['login']);
        }

        $doctors = [];
        foreach (NapopravkuRepository::listDoctors(true) as $doc) {
            $uid = (int)($doc['USER_ID'] ?? 0);
            if ($uid < 1) {
                continue;
            }
            $doctors[] = [
                'mis_doctor_id' => (string)($doc['EXTERNAL_ID'] !== '' ? $doc['EXTERNAL_ID'] : $uid),
                'mis_clinic_id' => $clinicExtId,
                'name' => $staffNames[$uid] ?? ('#' . $uid),
                'specialty' => (string)($doc['SPECIALTY'] ?? ''),
            ];
        }

        $services = [];
        foreach (NapopravkuRepository::listServices(true) as $row) {
            $pid = (int)($row['PRODUCT_ID'] ?? 0);
            if ($pid < 1) {
                continue;
            }
            $prod = Database::fetchOne(
                'SELECT ID, NAME, PRICE, TIME FROM base_goods WHERE ID = ? LIMIT 1',
                [$pid]
            );
            if (!is_array($prod)) {
                continue;
            }
            $services[] = [
                'mis_service_id' => (string)($row['EXTERNAL_ID'] !== '' ? $row['EXTERNAL_ID'] : $pid),
                'mis_clinic_id' => $clinicExtId,
                'name' => (string)($prod['NAME'] ?? ''),
                'price' => (float)($prod['PRICE'] ?? 0),
                'duration' => max(5, (int)round(((int)($prod['TIME'] ?? 0)) / 60)),
            ];
        }

        $r1 = NapopravkuRtaClient::pushClinics(['clinics' => $clinics]);
        $r2 = $r1['ok'] ? NapopravkuRtaClient::pushDoctors(['doctors' => $doctors]) : $r1;
        $r3 = $r2['ok'] ? NapopravkuRtaClient::pushServices(['services' => $services]) : $r2;

        $ok = $r1['ok'] && $r2['ok'] && $r3['ok'];
        $err = $ok ? '' : ($r3['error'] ?: ($r2['error'] ?: $r1['error']));
        $mode = $r3['mode'];

        NapopravkuRepository::addLog(
            'push_catalog',
            $ok ? 'ok' : 'error',
            sprintf('mode=%s clinics=%d doctors=%d services=%d %s', $mode, count($clinics), count($doctors), count($services), $err)
        );

        return [
            'ok' => $ok,
            'mode' => $mode,
            'clinics' => count($clinics),
            'doctors' => count($doctors),
            'services' => count($services),
            'error' => $err,
        ];
    }

    /**
     * Build and push free slots for horizon_days (default 30) to NaPopravku RTA API.
     *
     * @return array{ok:bool,mode:string,doctors:int,slots:int,error:string}
     */
    public static function pushSchedule(): array
    {
        $doctors = NapopravkuRepository::listDoctors(true);
        $horizon = NapopravkuConfig::horizonDays();
        $stepMin = NapopravkuConfig::slotStepMin();
        $stepSec = $stepMin * 60;
        $clinicExtId = NapopravkuConfig::clinicExternalId();

        $doctorSlots = [];
        $totalSlots = 0;

        foreach ($doctors as $doc) {
            $userId = (int)($doc['USER_ID'] ?? 0);
            $primaryProductId = (int)($doc['PRIMARY_PRODUCT_ID'] ?? 0);
            if ($userId < 1 || $primaryProductId < 1) {
                continue;
            }
            $slots = [];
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
                            $slots[] = [
                                'date' => $dateYmd,
                                'from' => (string)($slot['time'] ?? date('H:i', $dtStart)),
                                'to' => date('H:i', $dtStart + $stepSec),
                                'duration' => $stepMin,
                            ];
                            $totalSlots++;
                        }
                    }
                }
            }
            $doctorSlots[] = [
                'mis_clinic_id' => $clinicExtId,
                'mis_doctor_id' => (string)($doc['EXTERNAL_ID'] !== '' ? $doc['EXTERNAL_ID'] : $userId),
                'slots' => $slots,
            ];
        }

        $res = NapopravkuRtaClient::pushSlots([
            'generated_at' => gmdate('c'),
            'doctors' => $doctorSlots,
        ]);

        $doctorCount = count($doctorSlots);
        NapopravkuRepository::addLog(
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
}
