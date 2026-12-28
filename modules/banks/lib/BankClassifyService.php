<?php
declare(strict_types=1);

/** Resolve ledger move type for a bank transaction. */
final class BankClassifyService
{
    /**
     * @param array{purpose?:string,counterparty_name?:string,counterparty_inn?:string,direction?:int,amount?:float,counterparty_account?:string} $tx
     * @param bool $allowLlm When false (bulk file import), use default type only — avoids FastCGI idle timeouts.
     */
    public static function resolve(array $tx, bool $allowLlm = true): int
    {
        $default = BanksConfig::defaultMoveTypeId();

        $typed = self::viaOwnAccountTransfer($tx);
        if ($typed > 0) {
            return $typed;
        }
        $typed = self::viaSimpleRules($tx);
        if ($typed > 0) {
            return $typed;
        }
        $typed = self::viaHistoryCache($tx);
        if ($typed > 0 && AccountMoveTypesRepository::isReportLeaf(AccountMoveTypesRepository::find($typed))) {
            return $typed;
        }

        if ($allowLlm && ModuleManager::isEnabled('llm') && class_exists('LlmClient')) {
            $typed = self::viaLlm($tx);
            if ($typed > 0) {
                return $typed;
            }
        }
        if ($default < 1) {
            $fallback = AccountMoveTypesRepository::firstReportLeafId(-1);
            return $fallback > 0 ? $fallback : 0;
        }
        return $default;
    }

    /**
     * Counterparty account/IBAN matches one of our linked bank accounts → transfer type.
     *
     * @param array<string,mixed> $tx
     */
    private static function viaOwnAccountTransfer(array $tx): int
    {
        $acct = preg_replace('/\D+/', '', (string)($tx['counterparty_account'] ?? '')) ?? '';
        if (strlen($acct) < 8 || !Database::tableExists('base_bank_account_links')) {
            return 0;
        }
        $st = Database::pdo()->prepare(
            "SELECT 1 FROM base_bank_account_links
             WHERE REPLACE(REPLACE(ACCOUNT_NUMBER, ' ', ''), '-', '') = ?
             LIMIT 1"
        );
        $st->execute([$acct]);
        if (!(bool)$st->fetchColumn()) {
            return 0;
        }
        // Prefer a linked-enabled type (pair transfer).
        if (Database::tableExists('base_account_move_types')
            && Database::columnExists('base_account_move_types', 'ID_MOVEMENT_LINKED_ENABLED')
        ) {
            $dir = (int)($tx['direction'] ?? 0);
            $st = Database::pdo()->prepare(
                'SELECT ID FROM base_account_move_types
                 WHERE ENABLED > 0 AND ID_MOVEMENT_LINKED_ENABLED > 0
                   AND (? = 0 OR DIRECTION = 0 OR DIRECTION = ?)
                 ORDER BY ID ASC LIMIT 1'
            );
            $st->execute([$dir, $dir]);
            $id = (int)$st->fetchColumn();
            if ($id > 0) {
                return $id;
            }
        }
        return BanksConfig::defaultMoveTypeId();
    }

    /**
     * Ini rules: banks.classify_rules_json = [{"inn":"7707…","type_id":12},{"purpose_contains":"аренда","type_id":5,"direction":-1}]
     *
     * @param array<string,mixed> $tx
     */
    private static function viaSimpleRules(array $tx): int
    {
        $raw = trim((string)BanksConfig::get('classify_rules_json', ''));
        if ($raw === '') {
            return 0;
        }
        $rules = json_decode($raw, true);
        if (!is_array($rules)) {
            return 0;
        }
        $inn = preg_replace('/\D+/', '', (string)($tx['counterparty_inn'] ?? '')) ?? '';
        $purpose = mb_strtolower(trim((string)($tx['purpose'] ?? '')));
        $name = mb_strtolower(trim((string)($tx['counterparty_name'] ?? '')));
        $dir = (int)($tx['direction'] ?? 0);
        foreach ($rules as $rule) {
            if (!is_array($rule)) {
                continue;
            }
            $typeId = (int)($rule['type_id'] ?? 0);
            if ($typeId < 1) {
                continue;
            }
            if (isset($rule['direction']) && (int)$rule['direction'] !== 0 && (int)$rule['direction'] !== $dir) {
                continue;
            }
            $ruleInn = preg_replace('/\D+/', '', (string)($rule['inn'] ?? '')) ?? '';
            if ($ruleInn !== '' && $inn !== '' && hash_equals($ruleInn, $inn)) {
                return $typeId;
            }
            $needle = mb_strtolower(trim((string)($rule['purpose_contains'] ?? '')));
            if ($needle !== '' && $purpose !== '' && mb_strpos($purpose, $needle) !== false) {
                return $typeId;
            }
            $cp = mb_strtolower(trim((string)($rule['counterparty_contains'] ?? '')));
            if ($cp !== '' && $name !== '' && mb_strpos($name, $cp) !== false) {
                return $typeId;
            }
        }
        return 0;
    }

    /**
     * Reuse last confirmed move type for the same counterparty INN.
     *
     * @param array<string,mixed> $tx
     */
    private static function viaHistoryCache(array $tx): int
    {
        $inn = preg_replace('/\D+/', '', (string)($tx['counterparty_inn'] ?? '')) ?? '';
        if (strlen($inn) < 10 || !Database::tableExists('base_account_moves')) {
            return 0;
        }
        if (!ModuleManager::isEnabled('suppliers') || !class_exists('SuppliersRepository', false)) {
            return 0;
        }
        $supplierId = SuppliersRepository::findIdByInn($inn);
        if ($supplierId < 1) {
            return 0;
        }
        $dir = (int)($tx['direction'] ?? 0);
        $confirmed = Database::columnExists('base_account_moves', 'UNCONFIRMED') ? ' AND m.UNCONFIRMED = 0' : '';
        $st = Database::pdo()->prepare(
            "SELECT m.ID_TYPE FROM base_account_moves m
             WHERE m.DELETED = 0 AND m.ID_SUPPLIER = ? AND m.ID_TYPE > 0
               AND (? = 0 OR m.DIRECTION = ?)
               $confirmed
             ORDER BY m.DT DESC, m.ID DESC
             LIMIT 1"
        );
        $st->execute([$supplierId, $dir, $dir]);
        return (int)$st->fetchColumn();
    }

    /**
     * @param array{purpose?:string,counterparty_name?:string,counterparty_inn?:string,direction?:int,amount?:float} $tx
     */
    private static function viaLlm(array $tx): int
    {
        try {
            $types = AccountMoveTypesRepository::postingNames();
            if ($types === []) {
                return 0;
            }
            $catalog = [];
            foreach ($types as $id => $name) {
                $catalog[] = ['id' => (int)$id, 'name' => (string)$name];
            }
            $messages = [
                [
                    'role' => 'system',
                    'content' => 'You classify bank transactions into ledger move types. '
                        . 'Reply with JSON only: {"type_id":N,"confidence":0..1}. '
                        . 'Pick type_id only from the catalog. If unsure, use confidence < 0.55.',
                ],
                [
                    'role' => 'user',
                    'content' => (string)json_encode([
                        'catalog' => $catalog,
                        'transaction' => [
                            'purpose' => (string)($tx['purpose'] ?? ''),
                            'counterparty_name' => (string)($tx['counterparty_name'] ?? ''),
                            'counterparty_inn' => (string)($tx['counterparty_inn'] ?? ''),
                            'direction' => (int)($tx['direction'] ?? 0),
                            'amount' => (float)($tx['amount'] ?? 0),
                        ],
                    ], JSON_UNESCAPED_UNICODE),
                ],
            ];
            $res = LlmClient::complete($messages, ['temperature' => 0.1, 'max_tokens' => 120, 'json' => true]);
            if (empty($res['ok'])) {
                return 0;
            }
            $parsed = is_array($res['json'] ?? null) ? $res['json'] : [];
            if ($parsed === []) {
                $pj = LlmClient::parseMessageJson($res['text'] ?? '');
                $parsed = !empty($pj['ok']) && is_array($pj['data'] ?? null) ? $pj['data'] : [];
            }
            $typeId = (int)($parsed['type_id'] ?? 0);
            $confidence = (float)($parsed['confidence'] ?? 0);
            if ($typeId < 1 || $confidence < 0.55 || !isset($types[$typeId])) {
                return 0;
            }
            // Promote stable INN hits into classify_rules_json so later syncs skip LLM.
            if ($confidence >= 0.7) {
                self::rememberInnRule($tx, $typeId);
            }
            return $typeId;
        } catch (Throwable $e) {
            return 0;
        }
    }

    /**
     * Persist a high-signal INN → type_id rule after a successful LLM hit.
     * Manual purpose_contains rules stay human-edited; only INN is auto-learned.
     *
     * @param array<string,mixed> $tx
     */
    public static function rememberInnRule(array $tx, int $typeId): void
    {
        if ($typeId < 1) {
            return;
        }
        $inn = preg_replace('/\D+/', '', (string)($tx['counterparty_inn'] ?? '')) ?? '';
        if (strlen($inn) < 10) {
            return;
        }
        $raw = trim((string)BanksConfig::get('classify_rules_json', ''));
        $rules = $raw !== '' ? json_decode($raw, true) : [];
        if (!is_array($rules)) {
            $rules = [];
        }
        foreach ($rules as $rule) {
            if (!is_array($rule)) {
                continue;
            }
            $ruleInn = preg_replace('/\D+/', '', (string)($rule['inn'] ?? '')) ?? '';
            if ($ruleInn !== '' && hash_equals($ruleInn, $inn)) {
                return; // already covered
            }
        }
        $entry = ['inn' => $inn, 'type_id' => $typeId];
        $dir = (int)($tx['direction'] ?? 0);
        if ($dir === 1 || $dir === -1) {
            $entry['direction'] = $dir;
        }
        $rules[] = $entry;
        try {
            Config::set(
                'banks',
                'classify_rules_json',
                (string)json_encode(array_values($rules), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            );
        } catch (Throwable $e) {
            // Non-fatal — classification already succeeded.
        }
    }
}
