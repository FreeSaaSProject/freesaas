<?php
declare(strict_types=1);

/**
 * Quick counterparty creation from the moves list and the move card.
 * Prefill comes from `ledger.moves.counterparties` (bank statements).
 */
final class LedgerSupplierQuick
{
    private const NAME_MAX = 40;

    public static function allowed(): bool
    {
        return ModuleManager::isEnabled('suppliers')
            && class_exists('SuppliersRepository', false)
            && Auth::can('ledger.edit')
            && Auth::can('suppliers.edit');
    }

    /**
     * @param array<int,string> $descrByMove
     * @return array<int,array{name:string,ur_name:string,inn:string,existing_id:int,existing_name:string}>
     */
    public static function drafts(array $descrByMove): array
    {
        if ($descrByMove === []) {
            return [];
        }
        $payload = EventBus::emit('ledger.moves.counterparties', ['moves' => $descrByMove, 'by_id' => []]);
        $byId = is_array($payload['by_id'] ?? null) ? $payload['by_id'] : [];
        $index = null;
        $out = [];
        foreach ($byId as $mid => $cp) {
            if (!is_array($cp) || !isset($descrByMove[(int)$mid])) {
                continue;
            }
            $full = self::clean((string)($cp['name'] ?? ''));
            $inn = self::innKey((string)($cp['inn'] ?? ''));
            if ($full === '' && $inn === '') {
                continue;
            }
            $existing = null;
            if ($inn !== '') {
                $index ??= self::innIndex();
                $hits = $index[$inn] ?? [];
                $existing = count($hits) === 1 ? $hits[0] : null;
            }
            $out[(int)$mid] = [
                'name' => self::shortName($full),
                'ur_name' => mb_substr($full, 0, 255),
                'inn' => $inn,
                'existing_id' => $existing !== null ? $existing['id'] : 0,
                'existing_name' => $existing !== null ? $existing['name'] : '',
            ];
        }
        return $out;
    }

    /**
     * Create a counterparty (or reuse the one with the same tax id) and optionally set it on the move.
     *
     * @param array<string,mixed> $in
     * @return array{supplier_id:int,name:string,created:bool,attached:bool}
     */
    public static function create(array $in): array
    {
        if (!self::allowed()) {
            throw new InvalidArgumentException(t('ledger.err.forbidden'));
        }
        $moveId = max(0, (int)($in['move_id'] ?? 0));
        $attach = $moveId > 0 && (int)($in['attach'] ?? 1) > 0;
        $move = null;
        if ($moveId > 0) {
            $move = LedgerMovesRepository::find($moveId);
            if ($move === null || (int)$move['deleted'] > 0) {
                throw new InvalidArgumentException(t('ledger.moves.err.not_found', ['id' => $moveId]));
            }
            LedgerAccountAcl::assertCanWrite((int)$move['account_id']);
            PeriodLockGuard::assertMoveWritable($move);
            if (LedgerMovesRepository::isTransferMove($move)) {
                throw new InvalidArgumentException(t('ledger.moves.err.use_transfer_form'));
            }
            if ($attach) {
                $type = AccountMoveTypesRepository::find((int)$move['type_id']);
                if (!$type || empty($type['supplier_enabled'])) {
                    throw new InvalidArgumentException(t('ledger.moves.err.supplier_not_needed'));
                }
                if ((int)$move['supplier_id'] > 0) {
                    throw new InvalidArgumentException(t('ledger.supplier_quick.err.already_set'));
                }
            }
        }

        $draft = $move !== null ? (self::drafts([$moveId => (string)$move['descr']])[$moveId] ?? null) : null;
        $name = self::clean((string)($in['name'] ?? ($draft['name'] ?? '')));
        $inn = self::innKey((string)($in['inn'] ?? ($draft['inn'] ?? '')));
        $urName = $draft !== null && $draft['ur_name'] !== '' && $draft['inn'] === $inn ? $draft['ur_name'] : $name;

        $hits = $inn !== '' ? (self::innIndex()[$inn] ?? []) : [];
        if (count($hits) > 1) {
            throw new InvalidArgumentException(t('ledger.supplier_quick.err.ambiguous', ['inn' => $inn]));
        }
        $created = $hits === [];
        if ($created) {
            $data = SuppliersRepository::dataFromPost([
                'name' => $name,
                'ur_name' => $urName,
                'inn' => $inn,
                'enabled' => 1,
            ]);
            $supplierId = SuppliersRepository::create($data);
        } else {
            $supplierId = $hits[0]['id'];
            $name = $hits[0]['name'];
        }
        if ($attach) {
            LedgerMovesRepository::setSupplierId($moveId, $supplierId);
        }
        return ['supplier_id' => $supplierId, 'name' => $name, 'created' => $created, 'attached' => $attach];
    }

    /** Fit a legal name into the short supplier name: abbreviate the legal form, then cut. */
    public static function shortName(string $name): string
    {
        $name = self::clean($name);
        if (mb_strlen($name) <= self::NAME_MAX) {
            return $name;
        }
        $forms = [];
        foreach (I18n::words('ledger.words.legal_forms') as $pair) {
            [$long, $short] = array_pad(explode('=', $pair, 2), 2, '');
            if (trim($long) !== '' && trim($short) !== '') {
                $forms[trim($long)] = trim($short);
            }
        }
        uksort($forms, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        foreach ($forms as $long => $short) {
            $body = str_replace(' ', '\s+', preg_quote((string)$long, '/'));
            $re = preg_match('/\p{Han}/u', (string)$long) === 1 ? '/' . $body . '/u' : '/(?<!\p{L})' . $body . '(?!\p{L})/iu';
            $name = (string)preg_replace_callback($re, static fn (): string => $short, $name);
        }
        return rtrim(mb_substr($name, 0, self::NAME_MAX));
    }

    /** @return array<string,list<array{id:int,name:string}>> enabled suppliers win over disabled ones */
    private static function innIndex(): array
    {
        $on = [];
        $off = [];
        foreach (SuppliersRepository::list(['limit' => 0, 'order' => 'ID ASC'])['items'] as $r) {
            $key = self::innKey((string)($r['inn'] ?? ''));
            if ($key === '') {
                continue;
            }
            $hit = ['id' => (int)$r['id'], 'name' => (string)$r['name']];
            if ((int)$r['enabled'] === 1) {
                $on[$key][] = $hit;
            } else {
                $off[$key][] = $hit;
            }
        }
        return $on + $off;
    }

    private static function innKey(string $inn): string
    {
        $key = (string)preg_replace('/[\s\-]+/u', '', trim($inn));
        return trim($key, '0') === '' ? '' : mb_substr($key, 0, 40);
    }

    private static function clean(string $s): string
    {
        return trim((string)preg_replace('/\s+/u', ' ', $s));
    }
}
