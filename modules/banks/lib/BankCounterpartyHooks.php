<?php
declare(strict_types=1);

/** Counterparty name and tax id of bank-imported moves for ledger quick-create. */
final class BankCounterpartyHooks
{
    public static function register(): void
    {
        EventBus::on('ledger.moves.counterparties', [self::class, 'onCounterparties']);
    }

    /** @param mixed $payload @return mixed */
    public static function onCounterparties($payload)
    {
        if (!is_array($payload) || !is_array($payload['moves'] ?? null) || $payload['moves'] === []) {
            return $payload;
        }
        $moves = $payload['moves'];
        $byId = is_array($payload['by_id'] ?? null) ? $payload['by_id'] : [];
        foreach (BankTxMapRepository::counterpartiesByMoveIds(array_keys($moves)) as $mid => $cp) {
            if ($cp['name'] === '' && $cp['inn'] === '') {
                $cp = self::fromDescr((string)($moves[$mid] ?? ''));
            }
            if ($cp['name'] !== '' || $cp['inn'] !== '') {
                $byId[$mid] = $cp;
            }
        }
        $payload['by_id'] = $byId;
        return $payload;
    }

    /**
     * Reverse of the ingest description: `[bank:x] — Name (INN 123) — purpose`.
     * Only the form with a tax id is recognised: without it the first part may be the purpose.
     *
     * @return array{name:string,inn:string}
     */
    public static function fromDescr(string $descr): array
    {
        static $re = null;
        if ($re === null) {
            $labels = [];
            foreach (I18n::texts('banks.descr.inn') as $text) {
                $label = trim(str_replace('{inn}', '', $text));
                if ($label !== '') {
                    $labels[$label] = preg_quote($label, '/');
                }
            }
            $re = $labels === [] ? '' : '/^(.+?)\s*\((?:' . implode('|', $labels) . ')\s*([0-9A-Za-z]+)\)(?=\s+—|\s*$)/su';
        }
        $none = ['name' => '', 'inn' => ''];
        if ($re === '') {
            return $none;
        }
        $descr = (string)preg_replace('/^\[bank:[^\]]+\]\s*—\s*/u', '', trim($descr));
        if (preg_match($re, $descr, $m) !== 1) {
            return $none;
        }
        return ['name' => trim($m[1]), 'inn' => $m[2]];
    }
}
