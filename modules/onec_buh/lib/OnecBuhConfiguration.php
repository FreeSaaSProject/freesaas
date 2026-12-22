<?php
declare(strict_types=1);

/**
 * 1C configuration plugin "Accounting" (1C:Accounting 3.0 and compatible).
 *
 * DRAFT (names not yet checked against a real base — see onec_bit_umc for the override mechanism).
 * It carries money documents only: no clients, no staff, no counterparties, no payment purposes (free text that can
 * hold names is never requested).
 *
 * Double counting: the clinic's own cash desk normally lives in the medical system (onec_bit_umc) and bank
 * statements may already come through the `banks` module. Income documents and bank documents are therefore OFF by
 * default; turn one on only after deciding which system is the source of truth for that money flow.
 */
final class OnecBuhConfiguration implements OnecConfiguration
{
    public function id(): string
    {
        return 'onec_buh';
    }

    public function labelKey(): string
    {
        return 'onec_buh.module.name';
    }

    public function draft(): bool
    {
        return true;
    }

    public function sniff(array $entitySets): bool
    {
        foreach (['Document_РасходныйКассовыйОрдер', 'Document_ПоступлениеНаРасчетныйСчет'] as $set) {
            if (!in_array($set, $entitySets, true)) {
                return false;
            }
        }

        return true;
    }

    public function entities(): array
    {
        return [
            'expense_cash' => $this->money('Document_РасходныйКассовыйОрдер', 'out', true),
            'expense_bank' => $this->money('Document_СписаниеСРасчетногоСчета', 'out', false),
            'income_cash' => $this->money('Document_ПриходныйКассовыйОрдер', 'in', false),
            'income_bank' => $this->money('Document_ПоступлениеНаРасчетныйСчет', 'in', false),
        ];
    }

    /** @return array<string,mixed> */
    private function money(string $set, string $ledger, bool $default): array
    {
        return [
            'sink' => 'cash_move', 'ledger' => $ledger, 'set' => $set, 'key' => 'Ref_Key', 'default' => $default,
            'cursor' => ['type' => 'datetime', 'field' => 'Date'],
            'fields' => [
                'date' => ['src' => 'Date', 'class' => 'internal', 'pseudo' => 'keep'],
                'amount' => ['src' => 'СуммаДокумента', 'class' => 'financial', 'pseudo' => 'keep'],
                'posted' => ['src' => 'Posted', 'class' => 'internal', 'pseudo' => 'keep'],
                'deletion_mark' => ['src' => 'DeletionMark', 'class' => 'internal', 'pseudo' => 'keep'],
                // Free text, may contain names: documented and never requested.
                'purpose' => ['src' => 'НазначениеПлатежа', 'class' => 'personal', 'pseudo' => 'drop', 'default' => false],
            ],
        ];
    }

    public function map(string $entity, array $f): ?array
    {
        $ext = trim((string)($f['external_id'] ?? ''));
        if ($ext === '' || !isset($this->entities()[$entity])) {
            return null;
        }
        if (!OnecValue::bool($f['posted'] ?? false) || OnecValue::bool($f['deletion_mark'] ?? false)) {
            return null;
        }
        $at = OnecValue::ts($f['date'] ?? null);
        $sum = OnecValue::amount($f['amount'] ?? 0);

        return $at < 1 || $sum <= 0 ? null : ['external_id' => $ext, 'summ' => $sum, 'dt' => $at];
    }

    public function fixtures(): array
    {
        $guid = static fn (int $n): string => sprintf('00000000-0000-4000-9000-%012d', $n);
        $docs = static function (int $base, array $sums) use ($guid): array {
            $out = [];
            foreach ($sums as $i => $sum) {
                $out[] = [
                    'Ref_Key' => $guid($base + $i), 'DeletionMark' => false, 'Posted' => $i !== 3,
                    'Date' => sprintf('2026-05-%02dT09:%02d:00', $i + 1, 10 + $i), 'СуммаДокумента' => $sum,
                    'НазначениеПлатежа' => 'вымышленное назначение платежа',
                ];
            }

            return $out;
        };

        return [
            'Document_РасходныйКассовыйОрдер' => $docs(100, [1200, 800.5, 15000, 300]),
            'Document_СписаниеСРасчетногоСчета' => $docs(200, [50000, 12000]),
            'Document_ПриходныйКассовыйОрдер' => $docs(300, [2500, 4000]),
            'Document_ПоступлениеНаРасчетныйСчет' => $docs(400, [100000]),
        ];
    }
}
