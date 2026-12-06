<?php
declare(strict_types=1);

/**
 * Overdraft policy of debit (accumulating) funds + the `funds.overdraft` extension event.
 *
 * An expense DPS of a mapped type (base_fund_type_map) is auto-posted to its fund as CAPUSE
 * (FundsLedgerHooks::applyForMove). When the fund does not hold enough, the policy
 * `overdraft_mode` (cfg/modules/funds.ini, [funds]) decides what the DPS form does:
 *   allow (default) — nothing changes: no hints, no errors;
 *   warn            — the live preview shows the fund balance and the shortfall;
 *   block           — saving the DPS is rejected unless a `funds.overdraft` subscriber sets `handled`.
 *
 * Balance math is the fund balance of FundMovementsRepository (same numbers as the statement and the overdrawn notice).
 */
final class FundsOverdraft
{
    public const SECTION = 'funds';
    public const MODE_ALLOW = 'allow';
    public const MODE_WARN = 'warn';
    public const MODE_BLOCK = 'block';
    /** @var list<string> */
    public const MODES = [self::MODE_ALLOW, self::MODE_WARN, self::MODE_BLOCK];
    /** Shortfall at or below this is ignored (rounding noise). */
    public const EPS = 0.005;

    public static function mode(): string
    {
        $m = strtolower(trim((string)Config::get(self::SECTION, 'overdraft_mode', self::MODE_ALLOW)));
        return in_array($m, self::MODES, true) ? $m : self::MODE_ALLOW;
    }

    /** @return array<string,mixed> */
    public static function formValues(): array
    {
        return [
            'overdraft_mode' => self::mode(),
            'overdraft_modes' => self::MODES,
        ];
    }

    /**
     * Persist settings; only keys present in $post are changed.
     *
     * @param array<string,mixed> $post
     * @throws InvalidArgumentException on an unknown mode (nothing is written)
     */
    public static function saveFromPost(array $post): void
    {
        if (!array_key_exists('overdraft_mode', $post)) {
            return;
        }
        $mode = strtolower(trim((string)$post['overdraft_mode']));
        if (!in_array($mode, self::MODES, true)) {
            throw new InvalidArgumentException(t('funds.settings.err.mode'));
        }
        Config::set(self::SECTION, 'overdraft_mode', $mode);
    }

    /** Debit leaf fund that can be overdrawn (same scope as FundsStatement::overdrawn()). */
    private static function tracked(int $fundId): bool
    {
        if ($fundId < 1) {
            return false;
        }
        $fund = FundsRepository::allRows()[$fundId] ?? null;
        return $fund !== null && (int)$fund['type'] === 2 && !FundsRepository::isGroup($fundId);
    }

    /**
     * How an expense DPS would hit its fund.
     *
     * $move: account_id, type_id, direction, summ, dt (+ optional fund_movement_id, linked_id).
     * $existing: the saved ledger row when editing. Returns null when the move never touches a tracked fund
     * (income, unmapped type, group/credit fund, transfer leg, manual fund link).
     *
     * balance  = fund balance available to this move (its own auto CAPUSE excluded);
     * shortfall = uncovered part of the move (0..summ);
     * worsens  = false for an edit that does not increase the amount already taken from the same fund.
     *
     * @param array<string,mixed> $move
     * @param array<string,mixed>|null $existing
     * @return array{fund_id:int,balance:float,shortfall:float,worsens:bool,move:array<string,mixed>}|null
     */
    public static function assess(array $move, ?array $existing = null): ?array
    {
        if (!FundTypeMapRepository::tableReady() || !Database::tableExists('base_fund_movements')) {
            return null;
        }
        if ((int)($move['direction'] ?? 0) >= 0) {
            return null;
        }
        $summ = round(abs((float)($move['summ'] ?? 0)), 2);
        if ($summ <= 0) {
            return null;
        }
        if ((int)($move['linked_id'] ?? 0) > 0 || ($existing !== null
            && ((int)($existing['linked_id'] ?? 0) > 0 || (int)($existing['deleted'] ?? 0) > 0))
        ) {
            return null;
        }
        // An unconfirmed DPS posts no CAPUSE, so it cannot overdraw the fund.
        $unconfirmed = array_key_exists('unconfirmed', $move) ? (int)$move['unconfirmed'] : (int)($existing['unconfirmed'] ?? 0);
        if ($unconfirmed > 0 && Database::columnExists('base_account_moves', 'UNCONFIRMED')) {
            return null;
        }
        $fundId = FundTypeMapRepository::fundForType((int)($move['type_id'] ?? 0));
        if (!self::tracked($fundId)) {
            return null;
        }
        $fmId = array_key_exists('fund_movement_id', $move)
            ? (int)$move['fund_movement_id']
            : (int)($existing['fund_movement_id'] ?? 0);
        $own = $fmId > 0 ? FundMovementsRepository::find($fmId) : null;
        if ($own !== null && (int)$own['src'] !== FundMovementsRepository::SRC_DPS) {
            return null; // a manual fund link wins: no auto CAPUSE is posted
        }
        $prev = $own !== null && (int)$own['fund_id'] === $fundId ? round((float)$own['summ'], 2) : 0.0;
        $balance = round(FundMovementsRepository::fundBalance($fundId) + $prev, 2);
        $shortfall = round(min($summ, max(0.0, $summ - $balance)), 2);
        return [
            'fund_id' => $fundId,
            'balance' => $balance,
            'shortfall' => $shortfall,
            'worsens' => !($prev > 0 && $summ <= $prev + self::EPS),
            'move' => [
                'account_id' => (int)($move['account_id'] ?? 0),
                'type_id' => (int)($move['type_id'] ?? 0),
                'direction' => -1,
                'summ' => $summ,
                'dt' => (int)($move['dt'] ?? 0),
            ],
        ];
    }

    /**
     * Publish `funds.overdraft`.
     *
     * @param array{fund_id:int,balance:float,shortfall:float,move:array<string,mixed>} $a
     * @return array{handled:bool,lines:list<string>,html:list<string>,error:string}
     */
    private static function emit(string $phase, array $a, int $dpsId): array
    {
        $payload = [
            'phase' => $phase,
            'fund_id' => (int)$a['fund_id'],
            'shortfall' => (float)$a['shortfall'],
            'balance' => (float)$a['balance'],
            'dps_id' => max(0, $dpsId),
            'mode' => self::mode(),
            'move' => $a['move'],
            'handled' => false,
            'lines' => [],
            'html' => [],
            'error' => '',
        ];
        $out = EventBus::emit('funds.overdraft', $payload);
        $out = is_array($out) ? $out : $payload;
        $lines = [];
        foreach ((array)($out['lines'] ?? []) as $l) {
            if (is_string($l) && $l !== '') {
                $lines[] = $l;
            }
        }
        $html = [];
        foreach ((array)($out['html'] ?? []) as $h) {
            if (is_string($h) && $h !== '') {
                $html[] = $h;
            }
        }
        return [
            'handled' => !empty($out['handled']),
            'lines' => $lines,
            'html' => $html,
            'error' => trim((string)($out['error'] ?? '')),
        ];
    }

    private static function fundName(int $fundId): string
    {
        return (string)(FundsRepository::allRows()[$fundId]['name'] ?? ('#' . $fundId));
    }

    /**
     * Subscriber of `ledger.moves.preview`: phase `preview`.
     *
     * @param mixed $payload @return mixed
     */
    public static function onPreview($payload)
    {
        if (!is_array($payload) || !is_array($payload['data'] ?? null) || !Auth::can('funds.view')) {
            return $payload;
        }
        $existing = is_array($payload['existing'] ?? null) ? $payload['existing'] : null;
        $a = self::assess($payload['data'], $existing);
        if ($a === null) {
            return $payload;
        }
        $mode = self::mode();
        $short = $a['worsens'] ? $a['shortfall'] : 0.0;
        $a['shortfall'] = $short;
        $ev = self::emit('preview', $a, (int)($payload['id'] ?? 0));
        $over = $short > self::EPS;
        $chunks = [];
        if ($mode !== self::MODE_ALLOW) {
            $chunks[] = '<div class="ledger-preview-line">' . te('funds.overdraft.preview.balance', [
                'fund' => self::fundName($a['fund_id']),
                'balance' => FundMovementsRepository::fmt($a['balance']),
            ]) . '</div>';
            if ($over) {
                $blocking = $mode === self::MODE_BLOCK && !$ev['handled'];
                $text = t($blocking ? 'funds.overdraft.preview.blocked' : 'funds.overdraft.preview.short', [
                    'short' => FundMovementsRepository::fmt($short),
                ]);
                $chunks[] = '<div class="ledger-preview-line' . ($blocking ? ' is-blocking' : '') . '">' . e($text) . '</div>';
                $payload['warnings'] = array_merge(is_array($payload['warnings'] ?? null) ? $payload['warnings'] : [], [$text]);
            }
        }
        foreach ($ev['lines'] as $line) {
            $chunks[] = '<div class="ledger-preview-line">' . e($line) . '</div>';
        }
        foreach ($ev['html'] as $h) {
            $chunks[] = $h;
        }
        $payload['html'] = array_merge(is_array($payload['html'] ?? null) ? $payload['html'] : [], $chunks);
        return $payload;
    }

    /**
     * Subscriber of `ledger.moves.validate`: phase `validate` (only when the DPS would overdraw the fund).
     *
     * @param mixed $payload @return mixed
     */
    public static function onValidate($payload)
    {
        if (!is_array($payload) || !is_array($payload['data'] ?? null) || trim((string)($payload['error'] ?? '')) !== '') {
            return $payload;
        }
        $existing = is_array($payload['existing'] ?? null) ? $payload['existing'] : null;
        $a = self::assess($payload['data'], $existing);
        if ($a === null || !$a['worsens'] || $a['shortfall'] <= self::EPS) {
            return $payload;
        }
        $ev = self::emit('validate', $a, (int)($payload['move_id'] ?? 0));
        if ($ev['error'] !== '') {
            $payload['error'] = $ev['error'];
            return $payload;
        }
        if (self::mode() === self::MODE_BLOCK && !$ev['handled']) {
            $payload['error'] = t('funds.overdraft.err.block', [
                'fund' => self::fundName($a['fund_id']),
                'balance' => FundMovementsRepository::fmt($a['balance']),
                'short' => FundMovementsRepository::fmt($a['shortfall']),
            ]);
        }
        return $payload;
    }

    /**
     * Phase `posted`: called right after an auto CAPUSE was written (before `funds.movement.recorded`),
     * publishes when the fund is below zero. Informational — never blocks, never throws.
     *
     * @param array<string,mixed> $row ledger move row
     */
    public static function announcePosted(array $row, int $fundId, float $summ, bool $worsens = true): void
    {
        if (!$worsens || !self::tracked($fundId)) {
            return;
        }
        try {
            $after = round(FundMovementsRepository::fundBalance($fundId), 2);
            if ($after >= -self::EPS) {
                return;
            }
            $summ = round($summ, 2);
            self::emit('posted', [
                'fund_id' => $fundId,
                'balance' => $after,
                'shortfall' => round(min($summ, -$after), 2),
                'move' => [
                    'account_id' => (int)($row['account_id'] ?? 0),
                    'type_id' => (int)($row['type_id'] ?? 0),
                    'direction' => -1,
                    'summ' => $summ,
                    'dt' => (int)($row['dt'] ?? 0),
                ],
            ], (int)($row['id'] ?? 0));
        } catch (Throwable $e) {
            error_log('funds.overdraft posted: ' . $e->getMessage());
        }
    }
}
