<?php
declare(strict_types=1);

/**
 * Surface A (/agent/terminals/*) — agent_token diagnose helpers.
 */
final class TerminalsAgentOps
{
    public static function register(): void
    {
        $ops = [
            '/agent/terminals/onec-map-diag' => [
                'GET',
                'terminals.onec_map.diag',
                'onecMapDiag',
                'Diagnose ticket↔client map vs same-day procedures/fullstats; query day=YYYY-MM-DD',
                ['day'],
            ],
            '/agent/terminals/tickets-reimport' => [
                'POST',
                'terminals.tickets.reimport',
                'ticketsReimport',
                'Re-import club_workload_detail day range into fullstats + phone→map glue; body/query from,to (max 31 days). Uses same 1C call as cron tickets.',
                ['from', 'to'],
            ],
        ];
        foreach ($ops as $path => [$method, $opId, $handler, $descr, $params]) {
            $meta = ['description' => $descr];
            if ($method === 'GET') {
                $meta['query'] = $params;
            } else {
                $meta['body'] = $params;
            }
            AgentOps::registerModuleOp(
                $method,
                $path,
                $opId,
                [self::class, $handler],
                $meta
            );
            ModuleManager::registerRoute($path, [
                'module' => 'terminals',
                'public' => true,
                'csrf' => false,
                'methods' => [$method],
                'handler' => static function (): void {
                    require_once base_path('app/agent_http.php');
                },
            ]);
        }
    }

    /** @return array<string,mixed> */
    public static function onecMapDiag(): array
    {
        $day = trim((string)($_GET['day'] ?? ''));
        if ($day === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
            $day = date('Y-m-d');
        }
        $fromTs = (int)strtotime($day . ' 00:00:00');
        $toTs = $fromTs + 86400;
        $pdo = Database::pdo();

        $mapReady = ClientOnecMapRepository::tableReady();
        $hasFs = Database::tableExists('base_fullstats');
        $hasProc = Database::tableExists('base_procedures');

        $out = [
            'ok' => true,
            'day' => $day,
            'map_ready' => $mapReady,
            'http' => 200,
        ];

        if ($mapReady) {
            $st = $pdo->query(
                'SELECT source, COUNT(*) AS c, MAX(last_seen) AS max_seen
                 FROM base_client_onec_map GROUP BY source ORDER BY c DESC'
            );
            $sources = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $sources[] = [
                    'source' => (string)$row['source'],
                    'count' => (int)$row['c'],
                    'max_seen' => (int)$row['max_seen'],
                    'max_seen_h' => $row['max_seen'] ? date('Y-m-d H:i:s', (int)$row['max_seen']) : '',
                ];
            }
            $out['map_sources'] = $sources;
            $out['map_total'] = (int)$pdo->query('SELECT COUNT(*) FROM base_client_onec_map')->fetchColumn();
            $st = $pdo->prepare(
                'SELECT COUNT(*) FROM base_client_onec_map WHERE last_seen >= ? AND last_seen < ?'
            );
            $st->execute([$fromTs, $toTs]);
            $out['map_touched_day'] = (int)$st->fetchColumn();

            $st = $pdo->prepare(
                'SELECT source, COUNT(*) AS c FROM base_client_onec_map
                 WHERE last_seen >= ? AND last_seen < ? GROUP BY source'
            );
            $st->execute([$fromTs, $toTs]);
            $out['map_touched_day_by_source'] = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }

        if ($hasFs) {
            $st = $pdo->prepare(
                'SELECT COUNT(*) FROM base_fullstats WHERE DTSTART >= ? AND DTSTART < ?'
            );
            $st->execute([$fromTs, $toTs]);
            $out['visits_day'] = (int)$st->fetchColumn();
            $st = $pdo->prepare(
                'SELECT COUNT(*) FROM base_fullstats f
                 INNER JOIN base_client_onec_map m ON m.onec_id = f.ID1C_USER
                 WHERE f.DTSTART >= ? AND f.DTSTART < ? AND f.ID1C_USER <> \'\''
            );
            $st->execute([$fromTs, $toTs]);
            $out['visits_day_in_map'] = (int)$st->fetchColumn();
        } else {
            $out['visits_day'] = null;
        }

        if ($hasProc) {
            $st = $pdo->prepare(
                'SELECT COUNT(*) FROM base_procedures
                 WHERE DTSTART >= ? AND DTSTART < ? AND ENABLED > 0 AND RESTORED < 1'
            );
            $st->execute([$fromTs, $toTs]);
            $out['procedures_day'] = (int)$st->fetchColumn();
            $st = $pdo->prepare(
                'SELECT COUNT(DISTINCT ID_USER) FROM base_procedures
                 WHERE DTSTART >= ? AND DTSTART < ? AND ENABLED > 0 AND RESTORED < 1'
            );
            $st->execute([$fromTs, $toTs]);
            $out['procedure_clients_day'] = (int)$st->fetchColumn();
            $st = $pdo->prepare(
                'SELECT COUNT(DISTINCT p.ID_USER) FROM base_procedures p
                 INNER JOIN base_client_onec_map m ON m.client_id = p.ID_USER
                 WHERE p.DTSTART >= ? AND p.DTSTART < ? AND p.ENABLED > 0 AND p.RESTORED < 1'
            );
            $st->execute([$fromTs, $toTs]);
            $out['procedure_clients_in_map'] = (int)$st->fetchColumn();
        } else {
            $out['procedures_day'] = null;
        }

        if ($mapReady && $hasFs && $hasProc) {
            $list = ClientOnecMapRepository::listVisitsWithServices([
                'day' => $day,
                'limit' => 5,
                'offset' => 0,
            ]);
            $out['list_visits_with_services'] = (int)$list['total'];
            $out['list_sample'] = $list['items'];

            // Clients with procedure today whose map.onec_id also appears in today's fullstats.
            $st = $pdo->prepare(
                'SELECT COUNT(*) FROM (
                    SELECT m.client_id
                    FROM base_procedures p
                    INNER JOIN base_client_onec_map m ON m.client_id = p.ID_USER
                    INNER JOIN base_fullstats f ON f.ID1C_USER = m.onec_id
                      AND f.DTSTART >= ? AND f.DTSTART < ?
                    WHERE p.DTSTART >= ? AND p.DTSTART < ?
                      AND p.ENABLED > 0 AND p.RESTORED < 1
                    GROUP BY m.client_id
                 ) x'
            );
            $st->execute([$fromTs, $toTs, $fromTs, $toTs]);
            $out['clients_proc_and_visit_via_map'] = (int)$st->fetchColumn();

            // Sample: today's procedure clients — map onec_id vs whether that id is in today's visits.
            $st = $pdo->prepare(
                'SELECT p.ID_USER AS client_id, m.onec_id, m.source,
                        (SELECT COUNT(*) FROM base_fullstats f
                          WHERE f.DTSTART >= ? AND f.DTSTART < ?
                            AND f.ID1C_USER = m.onec_id) AS visits_with_map_onec,
                        (SELECT f.ID1C_USER FROM base_fullstats f
                          WHERE f.DTSTART >= ? AND f.DTSTART < ?
                            AND f.ID1C_USER <> \'\'
                          ORDER BY f.DTSTART DESC LIMIT 1) AS sample_visit_onec
                 FROM base_procedures p
                 INNER JOIN base_client_onec_map m ON m.client_id = p.ID_USER
                 WHERE p.DTSTART >= ? AND p.DTSTART < ?
                   AND p.ENABLED > 0 AND p.RESTORED < 1
                 GROUP BY p.ID_USER, m.onec_id, m.source
                 ORDER BY p.ID_USER
                 LIMIT 20'
            );
            $st->execute([$fromTs, $toTs, $fromTs, $toTs, $fromTs, $toTs]);
            $out['proc_clients_map_vs_visits'] = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];

            // Booking writes today: do their onec_ids appear in fullstats today?
            $st = $pdo->prepare(
                'SELECT m.onec_id, m.client_id, m.source,
                        FROM_UNIXTIME(m.last_seen) AS last_seen_h,
                        (SELECT COUNT(*) FROM base_fullstats f
                          WHERE f.DTSTART >= ? AND f.DTSTART < ?
                            AND f.ID1C_USER = m.onec_id) AS visits_hit
                 FROM base_client_onec_map m
                 WHERE m.last_seen >= ? AND m.last_seen < ?
                   AND m.source IN (\'booking\', \'floor\')
                 ORDER BY m.last_seen DESC
                 LIMIT 20'
            );
            $st->execute([$fromTs, $toTs, $fromTs, $toTs]);
            $out['live_writes_vs_visits'] = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];

            // How many distinct ID1C_USER today vs map keys overlap size already known.
            $st = $pdo->prepare(
                'SELECT LEFT(ID1C_USER, 12) AS prefix, COUNT(*) AS c
                 FROM base_fullstats
                 WHERE DTSTART >= ? AND DTSTART < ? AND ID1C_USER <> \'\'
                 GROUP BY LEFT(ID1C_USER, 12)
                 ORDER BY c DESC LIMIT 5'
            );
            $st->execute([$fromTs, $toTs]);
            $out['visit_onec_prefixes'] = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];

            $st = $pdo->prepare(
                'SELECT LEFT(onec_id, 12) AS prefix, source, COUNT(*) AS c
                 FROM base_client_onec_map
                 WHERE last_seen >= ? AND last_seen < ?
                 GROUP BY LEFT(onec_id, 12), source
                 ORDER BY c DESC LIMIT 10'
            );
            $st->execute([$fromTs, $toTs]);
            $out['map_onec_prefixes_touched'] = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];

            // Which map sources actually join today's visits?
            $st = $pdo->prepare(
                'SELECT m.source, COUNT(DISTINCT f.ID) AS visits, COUNT(DISTINCT m.client_id) AS clients
                 FROM base_fullstats f
                 INNER JOIN base_client_onec_map m ON m.onec_id = f.ID1C_USER
                 WHERE f.DTSTART >= ? AND f.DTSTART < ? AND f.ID1C_USER <> \'\'
                 GROUP BY m.source'
            );
            $st->execute([$fromTs, $toTs]);
            $out['visits_in_map_by_source'] = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];

            // Booking onec_ids: ever seen in fullstats?
            $st = $pdo->prepare(
                'SELECT m.onec_id, m.client_id,
                        (SELECT COUNT(*) FROM base_fullstats f WHERE f.ID1C_USER = m.onec_id) AS visits_ever,
                        (SELECT MAX(f.DTSTART) FROM base_fullstats f WHERE f.ID1C_USER = m.onec_id) AS last_visit_ts
                 FROM base_client_onec_map m
                 WHERE m.last_seen >= ? AND m.last_seen < ?
                   AND m.source = \'booking\'
                 ORDER BY m.last_seen DESC
                 LIMIT 10'
            );
            $st->execute([$fromTs, $toTs]);
            $rows = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $row['last_visit_h'] = !empty($row['last_visit_ts'])
                    ? date('Y-m-d H:i:s', (int)$row['last_visit_ts'])
                    : '';
                $rows[] = $row;
            }
            $out['booking_vs_fullstats_ever'] = $rows;
        }

        $out['writers'] = [
            'floor_identity' => 'TerminalFloor::ensureGuestIdentity → remember(source=floor)',
            'bindings_bind' => 'ClientOnecBindingsRepository::bind → remember(source=floor)',
            'booking' => 'TerminalBooking after procedure insert → remember(source=booking) if onec_client_id set',
            'not_on' => 'procedure insert alone / calendar CRUD / 1C sync without floor onec id',
        ];
        $out['hint'] = 'List is empty unless fullstats visit.ID1C_USER matches map.onec_id AND that client has an enabled procedure the same day. Creating a procedure does not write the map by itself.';

        return $out;
    }

    /**
     * Historical backfill: same path as cron terminals.tickets (1× workload per day) + visit_phone map links.
     *
     * @return array<string,mixed>
     */
    public static function ticketsReimport(): array
    {
        $in = AgentOps::requestInput();
        $from = trim((string)($in['from'] ?? $_GET['from'] ?? ''));
        $to = trim((string)($in['to'] ?? $_GET['to'] ?? ''));
        if ($from === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
            return ['ok' => false, 'error' => 'from=YYYY-MM-DD required', 'http' => 400];
        }
        if ($to === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            $to = $from;
        }
        if ($from > $to) {
            return ['ok' => false, 'error' => 'from > to', 'http' => 400];
        }
        $a = strtotime($from . ' 12:00:00');
        $b = strtotime($to . ' 12:00:00');
        if ($a === false || $b === false) {
            return ['ok' => false, 'error' => 'invalid dates', 'http' => 400];
        }
        $days = (int)floor(($b - $a) / 86400) + 1;
        if ($days > 31) {
            return ['ok' => false, 'error' => 'max 31 days per call; split the range', 'http' => 400, 'days' => $days];
        }
        if (!TerminalsConfig::syncEnabled() || !TerminalsConfig::onecLive()) {
            return [
                'ok' => false,
                'error' => 'tickets sync/1C not live',
                'http' => 503,
            ];
        }

        $daysOut = [];
        $imported = 0;
        $linked = 0;
        $failed = 0;
        $day = $from;
        while ($day <= $to) {
            $res = TicketsImporter::importDay($day);
            $row = [
                'day' => $day,
                'ok' => !empty($res['ok']),
                'imported' => (int)($res['imported'] ?? 0),
                'skipped' => (int)($res['skipped'] ?? 0),
                'linked' => (int)($res['linked'] ?? 0),
                'message' => (string)($res['message'] ?? $res['error'] ?? ''),
            ];
            $daysOut[] = $row;
            if (!empty($res['ok'])) {
                $imported += $row['imported'];
                $linked += $row['linked'];
            } else {
                $failed++;
            }
            $next = date('Y-m-d', strtotime($day . ' +1 day') ?: time());
            if ($next === $day) {
                break;
            }
            $day = $next;
        }

        $guestCodes = 0;
        $visitorLinks = 0;
        if (class_exists('ClientOnecMapRepository', false)) {
            try {
                $guestCodes = ClientOnecMapRepository::backfillVisitorCodesFromOnec(60);
                $visitorLinks = ClientOnecMapRepository::linkMappedGuestsByVisitorCode();
            } catch (Throwable $e) {
                // Soft.
            }
        }

        return [
            'ok' => $failed === 0,
            'from' => $from,
            'to' => $to,
            'days' => $days,
            'imported' => $imported,
            'linked' => $linked,
            'guest_codes_filled' => $guestCodes,
            'visitor_links' => $visitorLinks,
            'failed' => $failed,
            'day_results' => $daysOut,
            'hint' => 'Re-import fills CLIENT_PHONE + CLIENT_VISITOR_CODE; phone→CRM and visitor_code→ticket map links. Workload = same 1C call as cron; guest code backfill uses client_by_id sparingly.',
            'http' => $failed === 0 ? 200 : 502,
        ];
    }
}
