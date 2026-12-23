<?php
declare(strict_types=1);

require_once __DIR__ . '/ClinicDemoPlan.php';
require_once __DIR__ . '/ClinicDemoManifest.php';
require_once __DIR__ . '/ClinicDemoRng.php';

/**
 * Makes the funnel of the clinic believable: a paid lead costs ClinicDemoPlan::LEAD_PRICE, so a month's
 * advertising buys a few hundred leads, not a couple of thousand. Visits, revenue and the calendar stay as they are;
 * what changes is who is new:
 *  - advertising of every month is brought to its plan share when it is more than a fifth away from it;
 *  - the cash desk is taken to the bank every week, so the bank account can pay for it;
 *  - leads = advertising / lead price, new clients = leads × conversion;
 *  - new clients are the ones who came several times that month (examination, tests, follow-up);
 *  - every other patient gets one visit of the year before (zero price, no money), so this year they are regulars.
 * Safe to run again: the visits of the year before are rebuilt.
 */
final class ClinicDemoFunnel
{
    private ClinicDemoManifest $m;
    private ClinicDemoRng $rng;

    public function __construct(ClinicDemoManifest $manifest)
    {
        $this->m = $manifest;
        $this->rng = new ClinicDemoRng('funnel', (int)$manifest->get('seed', ClinicDemoPlan::SEED));
    }

    /** @return array<string,mixed> */
    public function run(): array
    {
        $pdo = Database::pdo();
        $from = (int)strtotime(ClinicDemoPlan::preHistoryFrom() . ' 00:00:00');
        $now = ClinicDemoPlan::anchorTs();
        $clients = array_fill_keys($this->m->ids('clients'), true);
        $out = ['ads_scaled' => 0, 'moved_visits' => 0, 'opening_visits' => 0, 'months' => []];
        if ($clients === [] || !ModuleManager::isEnabled('ledger')) {
            return $out + ['skipped' => 'data'];
        }
        $out['ads_scaled'] = $this->alignAds($from, $now);
        $ads = $this->adsByMonth($from, $now);
        $out['deposits'] = $this->depositCash($from, $now);

        $own = $this->m->ids('procedures');
        foreach (array_chunk($own, 1000) as $chunk) {
            $pdo->exec('DELETE FROM base_procedures WHERE ID_EVENT_PARENT = 0 AND DTSTART < ' . $from . ' AND ID IN (' . implode(',', $chunk) . ')');
        }
        $free = array_fill_keys($own, true);

        // ym => client => list of visits; a visit without a calendar event may be handed to another patient.
        $visits = [];
        $sample = [];
        $rows = $pdo->query('SELECT ID, ID_USER, DTSTART, DTEND, ID_OPERATOR, ID_ADMIN, ID_GOOD, ID_TABLE, TYPE, ID_EVENT_PARENT
             FROM base_procedures WHERE ENABLED > 0 AND ID_USER > 0 AND DTSTART >= ' . $from . ' AND DTSTART <= ' . $now . ' ORDER BY DTSTART, ID');
        foreach ($rows as $r) {
            $uid = (int)$r['ID_USER'];
            if (!isset($clients[$uid])) {
                continue;
            }
            $visits[date('Y-m', (int)$r['DTSTART'])][$uid][] = [
                'id' => (int)$r['ID'], 'free' => (int)$r['ID_EVENT_PARENT'] === 0 && isset($free[(int)$r['ID']]),
            ];
            $sample[$uid] = $sample[$uid] ?? $r;
        }
        $other = $pdo->prepare('SELECT COUNT(*) FROM base_calls WHERE DT_CALL >= ? AND DT_CALL < ? AND (CHANNEL IS NULL OR CHANNEL <> ?)');
        $setUser = $pdo->prepare('UPDATE base_procedures SET ID_USER = ? WHERE ID = ?');
        $seen = [];
        $new = [];
        $past = [];
        $plan = [];
        $pdo->beginTransaction();
        try {
            foreach ($visits as $ym => $byClient) {
                $ms = (int)strtotime($ym . '-01 00:00:00');
                $other->execute([$ms, (int)strtotime('first day of next month', $ms), ClinicDemoAcquisition::CHANNEL]);
                $price = $this->between(ClinicDemoPlan::LEAD_PRICE);
                $leads = max(0, (int)floor(($ads[$ym] ?? 0.0) / $price) - (int)$other->fetchColumn());
                $first = array_filter(array_keys($byClient), static fn(int $uid): bool => !isset($seen[$uid]));
                $want = (int)round($leads * $this->between(ClinicDemoPlan::LEAD_CONVERSION));
                // The calendar months share one pool of patients: when first-timers run out, take patients whose
                // earlier visits have no calendar event and hand those visits to regulars of the same months.
                foreach (array_keys($byClient) as $uid) {
                    if (count($first) >= $want) {
                        break;
                    }
                    if (!isset($seen[$uid]) || isset($new[$uid]) || in_array(false, array_column($past[$uid], 'free'), true)) {
                        continue;
                    }
                    foreach ($past[$uid] as $v) {
                        $regulars = array_keys(array_diff_key($visits[$v['ym']], $new, [$uid => true]));
                        $setUser->execute([(int)$this->rng->pick($regulars), $v['id']]);
                        $out['moved_visits']++;
                    }
                    unset($seen[$uid]);
                    $first[] = $uid;
                }
                $want = min(count($first), $want);
                usort($first, static fn(int $a, int $b): int => [count($byClient[$b]), $a] <=> [count($byClient[$a]), $b]);
                $picked = array_slice($first, 0, $want);
                $isNew = array_fill_keys($picked, true);

                // One-visit patients hand their visit over to a newcomer who still lacks one.
                $donors = [];
                foreach ($byClient as $uid => $list) {
                    if (!isset($isNew[$uid]) && count($list) === 1 && $list[0]['free']) {
                        $donors[] = [$uid, $list[0]['id']];
                    }
                }
                $donors = $this->rng->shuffled($donors);
                foreach ($picked as $uid) {
                    $need = (int)$this->rng->weighted(ClinicDemoPlan::NEWCOMER_VISITS) - count($byClient[$uid]);
                    for (; $need > 0 && $donors !== []; $need--) {
                        [$donor, $pid] = array_pop($donors);
                        $setUser->execute([$uid, $pid]);
                        $byClient[$uid][] = ['id' => $pid, 'free' => true];
                        unset($byClient[$donor]);
                        $out['moved_visits']++;
                    }
                    $new[$uid] = true;
                }
                $seen += array_fill_keys(array_keys($byClient), true);
                $visits[$ym] = $byClient;
                foreach ($byClient as $uid => $list) {
                    foreach ($list as $v) {
                        $past[$uid][] = $v + ['ym' => $ym];
                    }
                }
                $plan[$ym] = $leads;
                $out['months'][$ym] = [
                    'ads' => round($ads[$ym] ?? 0.0), 'leads' => $leads, 'new' => count($picked),
                    'repeat' => count($byClient) - count($picked),
                ];
            }
            $this->registerNewcomers(array_keys($new));
            // Patients who gave their only visit away borrow the doctor and the service of someone else.
            $regulars = [];
            $any = array_values($sample);
            foreach (array_keys(array_diff_key($clients, $new)) as $uid) {
                $regulars[$uid] = $sample[$uid] ?? $this->rng->pick($any);
            }
            $out['opening_visits'] = $this->openingVisits($regulars, $from);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        $this->m->kv('funnel.leads', $plan);
        return $out;
    }

    /** @param array{0:float|int,1:float|int} $range */
    private function between(array $range): float
    {
        return $range[0] + ($range[1] - $range[0]) * $this->rng->float();
    }

    /**
     * Advertising of a month far from its plan share is scaled, vendor by vendor.
     */
    private function alignAds(int $from, int $now): int
    {
        $pdo = Database::pdo();
        $ids = $this->adsMoveIds($from, $now);
        $have = $this->adsByMonth($from, $now);
        $share = (float)ClinicDemoPlan::budgetArticles()['ADS']['pct'] / 100.0;
        $fixed = (array)(ClinicDemoPlan::finance()['expenses'] ?? []);
        $types = array_map('intval', (array)$this->m->get('index.move_types', []));
        $income = array_filter([$types['revenue'] ?? 0, $types['revenue_lab'] ?? 0, $types['revenue_dent'] ?? 0]);
        if ($ids === [] || $income === []) {
            return 0;
        }
        $rev = $pdo->prepare('SELECT COALESCE(SUM(SUMM), 0) FROM base_account_moves
             WHERE DELETED = 0 AND DIRECTION > 0 AND ID_TYPE IN (' . implode(',', $income) . ') AND DT >= ? AND DT < ?');
        $upd = $pdo->prepare('UPDATE base_account_moves SET SUMM = ? WHERE ID = ?');
        $n = 0;
        foreach ($have as $ym => $sum) {
            $ms = (int)strtotime($ym . '-01 00:00:00');
            $rev->execute([$ms, (int)strtotime('first day of next month', $ms)]);
            $target = (float)($fixed[$ym]['ads'] ?? (float)$rev->fetchColumn() * $share * $this->between([0.92, 1.08]));
            if ($sum <= 0 || $target <= 0 || abs($sum / $target - 1) <= 0.2) {
                continue;
            }
            foreach ($ids as $id => [$moveYm, $amount]) {
                if ($moveYm === $ym) {
                    $upd->execute([round($amount * $target / $sum, -2), $id]);
                    $n++;
                }
            }
        }
        return $n;
    }

    /**
     * The cash desk goes to the bank every Friday: all expenses are paid from the bank account, which would be
     * overdrawn otherwise. Replaces the transfers seeded before.
     */
    private function depositCash(int $from, int $now): int
    {
        $pdo = Database::pdo();
        $types = (array)$this->m->get('index.move_types', []);
        $type = (int)($types['transfer'] ?? 0);
        $bank = (int)(((array)$this->m->get('index.accounts', []))['bank'] ?? 0);
        $cash = (int)(((array)$this->m->get('index.accounts', []))['cash'] ?? 0);
        if ($type < 1 || $bank < 1 || $cash < 1) {
            return 0;
        }
        foreach (array_chunk($this->m->ids('moves'), 1000) as $chunk) {
            $in = ' AND ID IN (' . implode(',', $chunk) . ')';
            $pdo->exec('DELETE FROM base_account_moves WHERE ID_TYPE = ' . $type . $in);
            $pdo->exec('UPDATE base_account_moves SET SUMM = ' . ClinicDemoPlan::OPENING_CAPITAL . ' WHERE ID_TYPE = ' . (int)($types['capital'] ?? 0) . $in);
        }
        $st = $pdo->prepare('SELECT COALESCE(SUM(DIRECTION * SUMM), 0) FROM base_account_moves
             WHERE ID_ACCOUNT = ? AND DELETED = 0 AND UNCONFIRMED = 0 AND DT <= ?');
        $descr = (string)(ClinicDemoPlan::moneyLabels()['cash_sweep'] ?? 'Cash sweep');
        $n = 0;
        for ($dt = (int)strtotime('friday 19:00', $from); $dt <= $now; $dt = (int)strtotime('+1 week', $dt)) {
            $st->execute([$cash, $dt]);
            $sum = floor(((float)$st->fetchColumn() - ClinicDemoPlan::CASH_FLOAT) / 100) * 100;
            if ($sum < 1000) {
                continue;
            }
            $pair = LedgerMovesRepository::createTransfer($type, $cash, $bank, $sum, $dt, $descr);
            $this->m->add('moves', (int)($pair['from_id'] ?? 0));
            $this->m->add('moves', (int)($pair['to_id'] ?? 0));
            $n++;
        }
        return $n;
    }

    /** @return array<int,array{0:string,1:float}> seeded advertising moves: id => [month, sum] */
    private function adsMoveIds(int $from, int $now): array
    {
        $type = (int)(((array)$this->m->get('index.move_types', []))['ads'] ?? 0);
        $out = [];
        foreach (array_chunk($this->m->ids('moves'), 1000) as $chunk) {
            $st = Database::pdo()->prepare('SELECT ID, DT, SUMM FROM base_account_moves
                 WHERE DELETED = 0 AND DIRECTION < 0 AND ID_TYPE = ? AND DT >= ? AND DT <= ? AND ID IN (' . implode(',', $chunk) . ')');
            $st->execute([$type, $from, $now]);
            foreach ($st as $r) {
                $out[(int)$r['ID']] = [date('Y-m', (int)$r['DT']), (float)$r['SUMM']];
            }
        }
        return $out;
    }

    /** @return array<string,float> */
    private function adsByMonth(int $from, int $now): array
    {
        $out = [];
        foreach ($this->adsMoveIds($from, $now) as [$ym, $sum]) {
            $out[$ym] = ($out[$ym] ?? 0.0) + $sum;
        }
        ksort($out);
        return $out;
    }

    /**
     * A new patient is registered a few days before the first visit.
     *
     * @param list<int> $ids
     */
    private function registerNewcomers(array $ids): void
    {
        foreach (array_chunk($ids, 1000) as $chunk) {
            Database::pdo()->exec(
                'UPDATE base_clients c JOIN (SELECT ID_USER, MIN(DTSTART) AS ts FROM base_procedures
                    WHERE ENABLED > 0 AND ID_USER IN (' . implode(',', $chunk) . ') GROUP BY ID_USER) p ON p.ID_USER = c.id
                    SET c.registered_at = p.ts - (1 + c.id % 4) * 86400'
            );
        }
    }

    /**
     * One visit of the year before (February–November) for every patient of the base.
     *
     * @param array<int,array<string,mixed>> $patients client id => a visit of theirs to copy the doctor and the service from
     */
    private function openingVisits(array $patients, int $from): int
    {
        $pdo = Database::pdo();
        $insert = $pdo->prepare(
            'INSERT INTO base_procedures
             (DTCREATE, DTSTART, DTEND, DTEND_PLAN, ID_OPERATOR, ID_ADMIN, ID_GOOD, ID_TABLE, ID_USER, ID_TERMINAL,
              TYPE, SUMM, SUMM_DEFAULT, NOTICE, ENABLED, TOKEN, ID_EVENT_PARENT, RESTORED)
             VALUES (?,?,?,?,?,?,?,?,?,0,?,0,0,?,1,?,0,0)'
        );
        $since = $pdo->prepare('UPDATE base_clients SET registered_at = ? WHERE id = ?');
        $notice = ClinicDemoPlan::copyStr('opening_visit');
        $first = (int)strtotime('-11 months', $from);
        $last = (int)strtotime('-1 month', $from) - 86400;
        $n = 0;
        foreach ($patients as $uid => $r) {
            do {
                $day = (int)strtotime(date('Y-m-d', $this->rng->int($first, $last)));
            } while (!in_array((int)date('N', $day), ClinicDemoPlan::OPEN_WEEKDAYS, true));
            $start = $day + $this->rng->int(ClinicDemoPlan::SHIFT_FROM_HOUR * 4, ClinicDemoPlan::SHIFT_TO_HOUR * 4 - 4) * 900;
            $end = $start + max(900, (int)$r['DTEND'] - (int)$r['DTSTART']);
            $insert->execute([
                $start - 86400, $start, $end, $end, (int)$r['ID_OPERATOR'], (int)$r['ID_ADMIN'], (int)$r['ID_GOOD'],
                (int)$r['ID_TABLE'], $uid, (int)$r['TYPE'], $notice, md5('opening:' . $uid . ':' . $start),
            ]);
            $this->m->add('procedures', (int)$pdo->lastInsertId());
            $since->execute([$start - $this->rng->int(1, 5) * 86400, $uid]);
            $n++;
        }
        return $n;
    }
}
