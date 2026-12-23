<?php
declare(strict_types=1);

require_once __DIR__ . '/ClinicDemoPlan.php';
require_once __DIR__ . '/ClinicDemoManifest.php';
require_once __DIR__ . '/ClinicDemoRng.php';
require_once __DIR__ . '/ClinicDemoFunnel.php';

/**
 * Acquisition stage: promo sources, the inquiry journal and first-touch tags, ROMI on ads moves.
 * ClinicDemoFunnel decides first who is new and how many leads the month's advertising bought. Every new patient's
 * first visit is preceded by a «booked» inquiry in the same month; lost inquiries fill the month up to its leads.
 * Soft stage: needs the acquisition module (skipped by the orchestrator otherwise).
 */
final class ClinicDemoAcquisition
{
    public const CHANNEL = 'clinic_demo';

    private ClinicDemoManifest $m;
    private ClinicDemoRng $rng;

    public function __construct(ClinicDemoManifest $manifest)
    {
        $this->m = $manifest;
        $this->rng = new ClinicDemoRng('acquisition', (int)$manifest->get('seed', ClinicDemoPlan::SEED));
    }

    /** @return array<string,mixed> */
    public function run(): array
    {
        $out = ['sources' => 0, 'calls_booked' => 0, 'calls_lost' => 0, 'clients_sourced' => 0, 'romi_moves' => 0];
        $out['funnel'] = (new ClinicDemoFunnel($this->m))->run();
        $this->rng = new ClinicDemoRng('acquisition', (int)$this->m->get('seed', ClinicDemoPlan::SEED));
        $sources = $this->ensureSources();
        $out['sources'] = count($sources);
        [$out['calls_booked'], $out['calls_lost']] = $this->seedCalls();
        $out['clients_sourced'] = $this->tagClientSources($sources);
        if (ModuleManager::isEnabled('ledger')) {
            $out['romi_moves'] = $this->tagAdsMoves($sources);
        }
        return $out;
    }

    /** @return list<array{id:int,weight:int}> in ClinicDemoPlan::acquisitionSources() order */
    private function ensureSources(): array
    {
        require_once base_path('modules/acquisition/lib/PromoSourcesRepository.php');
        if (!PromoSourcesRepository::tableReady()) {
            return [];
        }
        $out = [];
        $index = [];
        foreach (ClinicDemoPlan::acquisitionSources() as $row) {
            $name = (string)$row['name'];
            $st = Database::pdo()->prepare('SELECT ID FROM base_promo_sources WHERE NAME = ? LIMIT 1');
            $st->execute([$name]);
            $id = (int)$st->fetchColumn();
            if ($id < 1) {
                $id = PromoSourcesRepository::save(null, [
                    'name' => $name,
                    'description' => (string)($row['description'] ?? ''),
                    'contacts' => '',
                    'result' => '',
                    'enabled' => 1,
                    'src_enabled' => 1,
                ]);
                $this->m->add('promo_sources', $id);
            }
            $out[] = ['id' => $id, 'weight' => (int)$row['weight']];
            $index[$name] = $id;
        }
        $this->m->set('index.promo_sources', $index);
        return $out;
    }

    /**
     * A «booked» inquiry 1–4 days before each new patient's first visit (clamped into that month), plus lost
     * inquiries up to the leads of the month. Inquiries of an earlier run are replaced.
     *
     * @return array{0:int,1:int}
     */
    private function seedCalls(): array
    {
        require_once base_path('modules/acquisition/lib/CallsRepository.php');
        if (!CallsRepository::tableReady()) {
            return [0, 0];
        }
        $pdo = Database::pdo();
        $now = ClinicDemoPlan::anchorTs();
        $yearStart = (int)strtotime(ClinicDemoPlan::preHistoryFrom() . ' 00:00:00');
        foreach (array_chunk($this->m->ids('calls'), 1000) as $chunk) {
            $pdo->exec('DELETE FROM base_calls WHERE ID IN (' . implode(',', $chunk) . ')');
        }
        $this->m->forget('calls');
        $clients = $this->m->ids('clients');
        if ($clients === []) {
            return [0, 0];
        }
        $staff = (array)$this->m->get('index.staff', []);
        $admins = array_values(array_filter(array_map('intval', [
            $staff['admin1'] ?? 0, $staff['admin2'] ?? 0, $staff['admin3'] ?? 0,
        ])));
        if ($admins === []) {
            $admins = [1];
        }
        $request = ClinicDemoPlan::copyStr('acquisition_call_request');
        $labels = CallsRepository::resultLabels();

        $firsts = [];
        foreach (array_chunk($clients, 1000) as $chunk) {
            $rows = $pdo->query(
                'SELECT p.ID_USER, MIN(p.DTSTART) AS first_ts, c.TEL
                   FROM base_procedures p JOIN base_clients c ON c.ID = p.ID_USER
                  WHERE p.ENABLED > 0 AND p.ID_USER IN (' . implode(',', array_map('intval', $chunk)) . ')
                  GROUP BY p.ID_USER, c.TEL'
            )->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($rows as $r) {
                if ((int)$r['first_ts'] >= $yearStart && (int)$r['first_ts'] <= $now) {
                    $firsts[] = ['id' => (int)$r['ID_USER'], 'ts' => (int)$r['first_ts'], 'tel' => (string)$r['TEL']];
                }
            }
        }
        usort($firsts, static function (array $a, array $b): int {
            return $a['ts'] <=> $b['ts'];
        });

        $booked = 0;
        $lost = 0;
        $byMonth = [];
        $pdo->beginTransaction();
        try {
            foreach ($firsts as $f) {
                $monthStart = (int)strtotime(date('Y-m-01 00:00:00', $f['ts']));
                $dt = $f['ts'] - $this->rng->int(1, 4) * 86400 - $this->rng->int(1, 6) * 3600;
                if ($dt < $monthStart) {
                    $dt = $monthStart + $this->rng->int(0, max(0, $f['ts'] - $monthStart - 60));
                }
                $this->m->add('calls', CallsRepository::create([
                    'admin_id' => $admins[$this->rng->int(0, count($admins) - 1)],
                    'client_id' => $f['id'],
                    'client_kind' => CallsRepository::KIND_PRIMARY,
                    'result_id' => CallsRepository::RESULT_BOOKED,
                    'dt_call' => $dt,
                    'dt_filled' => $dt + 300,
                    'phone' => $f['tel'],
                    'direction' => CallsRepository::TYPE_IN,
                    'channel' => self::CHANNEL,
                    'request' => $request,
                    'result_text' => (string)($labels[CallsRepository::RESULT_BOOKED] ?? ''),
                ]));
                $booked++;
                $ym = date('Y-m', $f['ts']);
                $byMonth[$ym] = ($byMonth[$ym] ?? 0) + 1;
            }

            $lostResults = [
                CallsRepository::RESULT_LOST => 55,
                CallsRepository::RESULT_NO_ANSWER => 30,
                CallsRepository::RESULT_NA => 10,
                CallsRepository::RESULT_UNMARKED => 5,
            ];
            $leads = (array)$this->m->get('funnel.leads', []);
            foreach ($byMonth as $ym => $n) {
                $extra = max(0, (int)($leads[$ym] ?? round($n / 0.64)) - $n);
                $ms = (int)strtotime($ym . '-01 00:00:00');
                $me = min($now, (int)strtotime('first day of next month', $ms)) - 1;
                for ($k = 0; $k < $extra; $k++) {
                    $day = $ms + $this->rng->int(0, max(0, $me - $ms));
                    $dt = min($me, (int)strtotime(date('Y-m-d', $day) . sprintf(' %02d:%02d:00', $this->rng->int(9, 19), $this->rng->int(0, 59))));
                    $result = (int)($this->rng->weighted($lostResults) ?? '0');
                    $this->m->add('calls', CallsRepository::create([
                        'admin_id' => $admins[$this->rng->int(0, count($admins) - 1)],
                        'client_id' => 0,
                        'client_kind' => CallsRepository::KIND_PRIMARY,
                        'result_id' => $result,
                        'dt_call' => $dt,
                        'dt_filled' => $result > 0 ? $dt + 300 : 0,
                        'phone' => '79' . sprintf('%09d', $this->rng->int(100000000, 999999999)),
                        'direction' => CallsRepository::TYPE_IN,
                        'channel' => self::CHANNEL,
                        'request' => $request,
                        'result_text' => $result > 0 ? (string)($labels[$result] ?? '') : '',
                    ]));
                    $lost++;
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return [$booked, $lost];
    }

    /** @param list<array{id:int,weight:int}> $sources */
    private function tagClientSources(array $sources): int
    {
        if ($sources === [] || !Database::columnExists('base_clients', 'source_id')) {
            return 0;
        }
        $weights = [];
        foreach ($sources as $s) {
            $weights[(string)$s['id']] = $s['weight'];
        }
        $upd = Database::pdo()->prepare('UPDATE base_clients SET source_id = ? WHERE ID = ? AND (source_id IS NULL OR source_id = 0)');
        $n = 0;
        foreach ($this->m->ids('clients') as $cid) {
            $upd->execute([(int)$this->rng->weighted($weights), (int)$cid]);
            $n += $upd->rowCount();
        }
        return $n;
    }

    /**
     * ROMI: seeded ads vendor moves get the promo source of their channel (ClinicDemoPlan::adsVendorSources()).
     *
     * @param list<array{id:int,weight:int}> $sources
     */
    private function tagAdsMoves(array $sources): int
    {
        $typeId = (int)(((array)$this->m->get('index.move_types', []))['ads'] ?? 0);
        $moves = $this->m->ids('moves');
        if ($typeId < 1 || $moves === [] || !Database::columnExists('base_account_moves', 'ID_SOURCE')) {
            return 0;
        }
        $n = 0;
        foreach (ClinicDemoPlan::adsVendorSources() as $needle => $idx) {
            $sourceId = (int)($sources[$idx]['id'] ?? 0);
            if ($sourceId < 1) {
                continue;
            }
            foreach (array_chunk($moves, 1000) as $chunk) {
                $st = Database::pdo()->prepare(
                    'UPDATE base_account_moves SET ID_SOURCE = ?
                      WHERE ID_TYPE = ? AND DESCR LIKE ? AND ID IN (' . implode(',', array_map('intval', $chunk)) . ')'
                );
                $st->execute([$sourceId, $typeId, '%' . $needle . '%']);
                $n += $st->rowCount();
            }
        }
        return $n;
    }
}
