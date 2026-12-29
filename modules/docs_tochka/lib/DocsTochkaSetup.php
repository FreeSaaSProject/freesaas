<?php
declare(strict_types=1);

/** Setup wizard state for the Tochka invoice bridge. */
final class DocsTochkaSetup
{
    public static function canManage(): bool
    {
        return Auth::can('docs_tochka.manage') && Auth::capability('SUPERADMIN_ACCESS');
    }

    /** @return list<array<string,mixed>> */
    public static function connections(): array
    {
        if (!class_exists('BankConnectionsRepository', false)) {
            return [];
        }
        $out = [];
        foreach (BankConnectionsRepository::listAll() as $row) {
            if ((string)($row['provider'] ?? '') === 'tochka' && (string)($row['status'] ?? '') === 'active') {
                $out[] = $row;
            }
        }
        return $out;
    }

    /** @return array<string,mixed>|null */
    public static function connection(): ?array
    {
        if (!class_exists('BankConnectionsRepository', false)) {
            return null;
        }
        $want = DocsTochkaConfig::connectionId();
        if ($want > 0) {
            $conn = BankConnectionsRepository::find($want);
            if ($conn !== null && (string)$conn['provider'] === 'tochka') {
                return $conn;
            }
        }
        return BankConnectionsRepository::findActiveByProvider('tochka');
    }

    /** Cheap readiness check for the invoice card: no network calls. */
    public static function looksReady(): bool
    {
        if (DocsTochkaConfig::customerCode() === '' || DocsTochkaConfig::accountId() === '') {
            return false;
        }
        $jwt = DocsTochkaConfig::invoiceJwt();
        $conn = $jwt === '' ? self::connection() : null;
        if ($jwt === '' && $conn === null) {
            return false;
        }
        return DocsTochkaConfig::permissionState(self::fingerprint($conn)) !== 'missing';
    }

    /** @param array<string,mixed>|null $conn */
    public static function fingerprint(?array $conn): string
    {
        $jwt = DocsTochkaConfig::invoiceJwt();
        $src = $jwt !== '' ? 'jwt:' . $jwt : 'conn:' . (int)($conn['id'] ?? 0) . ':' . (string)($conn['consent_id'] ?? '');
        return substr(hash('sha256', $src . '|' . DocsTochkaConfig::customerCode()), 0, 16);
    }

    public static function rememberPermission(string $state): void
    {
        $conn = DocsTochkaConfig::invoiceJwt() === '' ? self::connection() : null;
        DocsTochkaConfig::rememberPermission(self::fingerprint($conn), $state);
    }

    /**
     * @param array<string,mixed>|null $conn
     * @param string $probeCode customer code used when no account is chosen yet
     * @return array{state:string,error:string} state: granted|missing|unknown
     */
    public static function permission(?array $conn, string $token, string $probeCode = ''): array
    {
        $perm = DocsTochkaInvoiceClient::PERMISSION;
        $code = DocsTochkaConfig::customerCode();
        if (DocsTochkaInvoiceClient::sandbox()) {
            return ['state' => 'granted', 'error' => ''];
        }
        $jwt = DocsTochkaConfig::invoiceJwt();
        if ($jwt !== '') {
            $result = self::jwtPermission($jwt, $code);
        } else {
            try {
                $granted = TochkaClient::grantedPermissions((string)($conn['consent_id'] ?? ''), $token);
                $list = $granted['permissions'];
                $byCustomer = $granted['by_customer'];
                if ($code !== '' && isset($byCustomer[$code])) {
                    $list = $byCustomer[$code];
                } elseif ($byCustomer !== []) {
                    $list = array_merge(...array_values($byCustomer));
                }
                $result = ['state' => in_array($perm, $list, true) ? 'granted' : 'missing', 'error' => ''];
            } catch (Throwable $e) {
                $result = ['state' => 'unknown', 'error' => $e->getMessage()];
            }
        }
        $probeCode = $code !== '' ? $code : $probeCode;
        if ($result['state'] !== 'granted' && $probeCode !== '') {
            $probe = DocsTochkaInvoiceClient::probeAccess($token, $probeCode);
            if ($probe !== '') {
                return ['state' => $probe, 'error' => ''];
            }
        }
        if ($result['state'] === 'unknown') {
            $seen = DocsTochkaConfig::permissionState(self::fingerprint($jwt === '' ? $conn : null));
            if ($seen !== '') {
                return ['state' => $seen, 'error' => ''];
            }
        }
        return $result;
    }

    /** @return array{state:string,error:string} */
    private static function jwtPermission(string $jwt, string $code): array
    {
        $perm = DocsTochkaInvoiceClient::PERMISSION;
        $parts = explode('.', $jwt);
        if (count($parts) === 3) {
            $claims = json_decode((string)base64_decode(strtr($parts[1], '-_', '+/')), true);
            if (is_array($claims)) {
                $exp = (int)($claims['exp'] ?? 0);
                if ($exp > 0 && $exp < time()) {
                    return ['state' => 'missing', 'error' => t('docs_tochka.err.jwt_expired')];
                }
                $found = self::findPermissions($claims);
                if ($found !== []) {
                    return ['state' => in_array($perm, $found, true) ? 'granted' : 'missing', 'error' => ''];
                }
            }
        }
        $res = DocsTochkaInvoiceClient::consents($jwt);
        $rows = $res['ok'] && is_array($res['data']['Data']['Consent'] ?? null) ? $res['data']['Data']['Consent'] : [];
        $list = [];
        foreach ($rows as $row) {
            if (!is_array($row) || (string)($row['status'] ?? '') !== 'Authorised' || ($row['isValid'] ?? true) === false) {
                continue;
            }
            $rowCode = (string)($row['customerCode'] ?? '');
            if ($code !== '' && $rowCode !== '' && $rowCode !== $code) {
                continue;
            }
            foreach (is_array($row['permissions'] ?? null) ? $row['permissions'] : [] as $p) {
                $list[] = (string)$p;
            }
        }
        if ($list === []) {
            return ['state' => 'unknown', 'error' => $res['ok'] ? '' : $res['error']];
        }
        return ['state' => in_array($perm, $list, true) ? 'granted' : 'missing', 'error' => ''];
    }

    /** @param array<mixed> $claims @return list<string> */
    private static function findPermissions(array $claims): array
    {
        $out = [];
        array_walk_recursive($claims, static function ($v) use (&$out): void {
            if (is_string($v) && preg_match('/^(Read|Edit|Create|Make|Manage)[A-Z][A-Za-z0-9]+$/', $v)) {
                $out[] = $v;
            }
        });
        return $out;
    }

    /**
     * Settlement accounts available to the current credential.
     * @param array<string,mixed> $auth
     * @return array{items:list<array{account_id:string,customer_code:string,company:string,inn:string,number:string,name:string}>,error:string}
     */
    public static function accounts(array $auth): array
    {
        $raw = [];
        $customers = [];
        $error = '';
        if (!empty($auth['ok'])) {
            $token = (string)$auth['token'];
            $acc = DocsTochkaInvoiceClient::accounts($token);
            if ($acc['ok']) {
                $raw = is_array($acc['data']['Data']['Account'] ?? null) ? $acc['data']['Data']['Account'] : [];
                $cust = DocsTochkaInvoiceClient::customers($token);
                foreach ($cust['ok'] && is_array($cust['data']['Data']['Customer'] ?? null) ? $cust['data']['Data']['Customer'] : [] as $c) {
                    if (is_array($c) && isset($c['customerCode'])) {
                        $customers[(string)$c['customerCode']] = $c;
                    }
                }
            } else {
                $error = $acc['error'];
            }
        }
        $connectionId = (int)($auth['connection_id'] ?? 0);
        if ($raw === [] && $connectionId > 0 && class_exists('BankAccountLinksRepository', false)) {
            foreach (BankAccountLinksRepository::forConnection($connectionId) as $link) {
                $meta = is_string($link['meta'] ?? null) ? json_decode($link['meta'], true) : ($link['meta'] ?? null);
                if (is_array($meta)) {
                    $meta['accountId'] = $meta['accountId'] ?? (string)$link['external_account_id'];
                    $raw[] = $meta;
                }
            }
        }

        $sandbox = DocsTochkaInvoiceClient::sandbox();
        $items = [];
        foreach ($raw as $a) {
            if (!is_array($a)) {
                continue;
            }
            $id = trim((string)($a['accountId'] ?? ''));
            $code = trim((string)($a['customerCode'] ?? ''));
            if ($id === '' || $code === '') {
                continue;
            }
            $c = $customers[$code] ?? [];
            $type = (string)($c['customerType'] ?? $a['accountType'] ?? 'Business');
            if (!$sandbox && $type !== 'Business') {
                continue;
            }
            if ((string)($a['currency'] ?? 'RUB') !== 'RUB' || (string)($a['status'] ?? 'Enabled') !== 'Enabled') {
                continue;
            }
            $sub = (string)($a['accountSubType'] ?? 'CurrentAccount');
            if (!in_array($sub, ['CurrentAccount', 'Special'], true)) {
                continue;
            }
            $details = is_array($a['accountDetails'] ?? null) ? ($a['accountDetails'][0] ?? $a['accountDetails']) : [];
            $items[] = [
                'account_id' => $id,
                'customer_code' => $code,
                'company' => trim((string)($c['shortName'] ?? $c['fullName'] ?? '')),
                'inn' => trim((string)($c['taxCode'] ?? '')),
                'number' => explode('/', $id)[0],
                'name' => is_array($details) ? trim((string)($details['name'] ?? '')) : '',
            ];
        }
        return ['items' => $items, 'error' => $error];
    }

    /** @param array{account_id:string,customer_code:string,company:string,inn:string,number:string,name:string} $a */
    public static function accountLabel(array $a): string
    {
        $who = $a['company'] !== '' ? $a['company'] : ($a['name'] !== '' ? $a['name'] : $a['customer_code']);
        if ($a['inn'] !== '') {
            $who .= ' (' . t('docs_tochka.wizard.inn', ['inn' => $a['inn']]) . ')';
        }
        return $who . ' · ' . $a['number'];
    }

    /** @param list<array<string,string>> $items */
    public static function suggestedAccount(array $items): string
    {
        $current = DocsTochkaConfig::accountId();
        foreach ($items as $a) {
            if ($current !== '' && $a['account_id'] === $current) {
                return $current;
            }
        }
        if (count($items) === 1) {
            return $items[0]['account_id'];
        }
        $org = DocsConfig::org();
        $orgAccount = preg_replace('/\D+/', '', (string)$org['account']) ?? '';
        $orgInn = preg_replace('/\D+/', '', (string)$org['inn']) ?? '';
        foreach ($items as $a) {
            if ($orgAccount !== '' && $a['number'] === $orgAccount) {
                return $a['account_id'];
            }
        }
        $sameInn = array_values(array_filter($items, static fn(array $a): bool => $orgInn !== '' && $a['inn'] === $orgInn));
        return count($sameInn) === 1 ? $sameInn[0]['account_id'] : '';
    }

    public static function selectAccount(string $accountId): void
    {
        $auth = DocsTochkaPush::resolveAuth();
        foreach (self::accounts($auth)['items'] as $a) {
            if ($a['account_id'] === $accountId) {
                $values = ['account_id' => $a['account_id'], 'customer_code' => $a['customer_code']];
                if ((int)($auth['connection_id'] ?? 0) > 0) {
                    $values['connection_id'] = (int)$auth['connection_id'];
                }
                DocsTochkaConfig::save($values);
                return;
            }
        }
        throw new InvalidArgumentException(t('docs_tochka.err.account_unknown'));
    }

    /** Save the only available account when nothing is chosen yet. */
    public static function autoSelectAccount(): void
    {
        if (DocsTochkaConfig::accountId() !== '' && DocsTochkaConfig::customerCode() !== '') {
            return;
        }
        $auth = DocsTochkaPush::resolveAuth();
        if (empty($auth['ok'])) {
            return;
        }
        $items = self::accounts($auth)['items'];
        if (count($items) !== 1) {
            return;
        }
        $values = ['account_id' => $items[0]['account_id'], 'customer_code' => $items[0]['customer_code']];
        if ((int)($auth['connection_id'] ?? 0) > 0) {
            $values['connection_id'] = (int)$auth['connection_id'];
        }
        DocsTochkaConfig::save($values);
    }

    /** @return array<string,mixed> */
    public static function snapshot(): array
    {
        $cfg = DocsTochkaConfig::public();
        $conn = self::connection();
        $auth = DocsTochkaPush::resolveAuth();
        $authOk = !empty($auth['ok']);
        $issues = [];

        $tableReady = DocsTochkaInvoicesRepository::ready();
        if (!$tableReady) {
            $issues[] = t('docs_tochka.status.issue_table');
        }
        if (!ModuleManager::isEnabled('docs')) {
            $issues[] = t('docs_tochka.status.issue_docs');
        }
        if (!ModuleManager::isEnabled('banks_tochka')) {
            $issues[] = t('docs_tochka.status.issue_banks_tochka');
        }

        $steps = [];
        $connError = $authOk ? '' : (string)($auth['error'] ?? t('docs_tochka.err.connection'));
        if (!$authOk) {
            $issues[] = $connError;
        }
        $steps[] = self::step('connection', $authOk ? 'done' : 'todo', $connError);

        $accounts = $authOk ? self::accounts($auth) : ['items' => [], 'error' => ''];
        $permission = $authOk
            ? self::permission($conn, (string)$auth['token'], (string)($accounts['items'][0]['customer_code'] ?? ''))
            : ['state' => 'unknown', 'error' => ''];
        if ($authOk && $permission['state'] !== 'unknown') {
            self::rememberPermission($permission['state']);
        }
        if ($permission['state'] === 'missing') {
            $issues[] = $permission['error'] !== '' ? $permission['error'] : t('docs_tochka.status.issue_permission');
        }
        $permStatus = !$authOk ? 'wait' : match ($permission['state']) {
            'granted' => 'done',
            'missing' => 'todo',
            default => 'warn',
        };
        $steps[] = self::step('permission', $permStatus, $permission['error']);

        $accountSet = $cfg['customer_code'] !== '' && $cfg['account_id'] !== '';
        if (!$accountSet) {
            $issues[] = t('docs_tochka.status.issue_account');
        }
        $selected = null;
        foreach ($accounts['items'] as $a) {
            if ($a['account_id'] === $cfg['account_id'] && $a['customer_code'] === $cfg['customer_code']) {
                $selected = $a;
            }
        }
        $accountStatus = $accountSet ? 'done' : ($authOk ? 'todo' : 'wait');
        $accountNote = $accounts['error'];
        if ($accountSet && $selected === null && $accounts['items'] !== [] && $accounts['error'] === '') {
            $accountStatus = 'warn';
            $accountNote = t('docs_tochka.err.account_unknown');
        }
        $steps[] = self::step('account', $accountStatus, $accountNote);

        $def = DocsDefsRepository::firstOfKind('invoice');
        $actDef = DocsDefsRepository::firstOfKind('act');
        if ($def === null) {
            $issues[] = t('docs_tochka.status.issue_template');
        }
        $org = DocsConfig::org();
        $orgInn = preg_replace('/\D+/', '', (string)$org['inn']) ?? '';
        $innMismatch = $selected !== null && $selected['inn'] !== '' && $orgInn !== '' && $selected['inn'] !== $orgInn;
        $steps[] = self::step('documents', $def === null ? 'todo' : ($innMismatch ? 'warn' : 'done'), '');

        $ready = $issues === [];
        $steps[] = self::step('ready', $ready ? 'done' : 'wait', '');

        return [
            'ok' => $ready,
            'settings' => $cfg,
            'auth_ok' => $authOk,
            'auth_mode' => $cfg['invoice_jwt_set'] ? 'jwt' : 'oauth',
            'connection_id' => (int)($auth['connection_id'] ?? 0),
            'connection_label' => (string)($conn['label'] ?? ''),
            'can_reauth' => $conn !== null && !$cfg['invoice_jwt_set'] && !DocsTochkaInvoiceClient::sandbox(),
            'permission' => $permission['state'],
            'table_ready' => $tableReady,
            'steps' => $steps,
            'accounts' => $accounts['items'],
            'suggested_account_id' => self::suggestedAccount($accounts['items']),
            'selected_account' => $selected,
            'documents' => [
                'template_id' => (int)($def['id'] ?? 0),
                'template_name' => (string)($def['name'] ?? ''),
                'act_template_id' => (int)($actDef['id'] ?? 0),
                'act_template_name' => (string)($actDef['name'] ?? ''),
                'vat' => DocsConfig::vatLabel(DocsTochkaInvoiceClient::mapNdsKind((string)$org['vat_nds_kind'])),
                'crm' => ModuleManager::isEnabled('crm'),
                'inn_mismatch' => $innMismatch,
            ],
            'issues' => $issues,
            'notes' => [
                t('docs_tochka.status.note_edo'),
                t('docs_tochka.status.note_buyer'),
            ],
        ];
    }

    /** @return array{id:string,title:string,status:string,note:string} */
    private static function step(string $id, string $status, string $note): array
    {
        return ['id' => $id, 'title' => t('docs_tochka.wizard.' . $id . '.title'), 'status' => $status, 'note' => $note];
    }
}
