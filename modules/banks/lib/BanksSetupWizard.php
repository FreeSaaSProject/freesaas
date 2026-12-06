<?php
declare(strict_types=1);

/**
 * Per-provider setup wizard shell. Step catalogs come from bank plugins via
 * EventBus banks.setup.steps (and optional banks.setup.auto_complete).
 * UI: /banks/setup/{provider}.
 */
final class BanksSetupWizard
{
    /**
     * @return list<array{
     *   id:string,title:string,hint:string,links:list<array{label:string,href:string}>,
     *   required:bool,panel:string,
     *   agent_can:list<string>,ask_user:string,browser:list<string>
     * }>
     */
    public static function steps(string $provider): array
    {
        $p = BanksConfig::normalizeProvider($provider);
        if ($p === '') {
            return [];
        }
        $payload = EventBus::emit('banks.setup.steps', [
            'provider' => $p,
            'steps' => [],
        ]);
        $steps = is_array($payload['steps'] ?? null) ? $payload['steps'] : [];
        $out = [];
        foreach ($steps as $row) {
            if (!is_array($row) || empty($row['id'])) {
                continue;
            }
            $out[] = $row;
        }
        return $out;
    }

    /** @return array{done:list<string>,skipped:list<string>} */
    public static function progress(string $provider): array
    {
        $p = BanksConfig::normalizeProvider($provider);
        $raw = trim((string)Config::get('banks', 'setup_' . $p . '_progress', ''));
        $data = $raw !== '' ? json_decode($raw, true) : null;
        if (!is_array($data)) {
            return ['done' => [], 'skipped' => []];
        }
        $done = [];
        foreach ($data['done'] ?? [] as $id) {
            if (is_string($id) && $id !== '') {
                $done[] = $id;
            }
        }
        $skipped = [];
        foreach ($data['skipped'] ?? [] as $id) {
            if (is_string($id) && $id !== '') {
                $skipped[] = $id;
            }
        }
        return ['done' => array_values(array_unique($done)), 'skipped' => array_values(array_unique($skipped))];
    }

    public static function markDone(string $provider, string $stepId): void
    {
        self::mutateProgress($provider, static function (array &$prog) use ($stepId): void {
            $prog['done'][] = $stepId;
            $prog['skipped'] = array_values(array_filter(
                $prog['skipped'],
                static fn (string $id): bool => $id !== $stepId
            ));
        });
    }

    public static function markSkipped(string $provider, string $stepId): void
    {
        self::mutateProgress($provider, static function (array &$prog) use ($stepId): void {
            $prog['skipped'][] = $stepId;
            $prog['done'] = array_values(array_filter(
                $prog['done'],
                static fn (string $id): bool => $id !== $stepId
            ));
        });
    }

    /** @param callable(array{done:list<string>,skipped:list<string>}):void $fn */
    private static function mutateProgress(string $provider, callable $fn): void
    {
        $p = BanksConfig::normalizeProvider($provider);
        if ($p === '') {
            return;
        }
        $prog = self::progress($p);
        $fn($prog);
        $prog['done'] = array_values(array_unique($prog['done']));
        $prog['skipped'] = array_values(array_unique($prog['skipped']));
        Config::set('banks', 'setup_' . $p . '_progress', (string)json_encode($prog, JSON_UNESCAPED_UNICODE));
    }

    public static function isStepComplete(string $provider, string $stepId): bool
    {
        $prog = self::progress($provider);
        if (in_array($stepId, $prog['done'], true) || in_array($stepId, $prog['skipped'], true)) {
            return true;
        }
        return self::autoComplete($provider, $stepId);
    }

    public static function autoComplete(string $provider, string $stepId): bool
    {
        $p = BanksConfig::normalizeProvider($provider);
        $egress = BanksEgressIp::detect();
        $mtls = BanksCertStorage::statusForProvider($p);
        $connected = false;
        foreach (BankConnectionsRepository::listAll() as $row) {
            if ((string)($row['provider'] ?? '') === $p && (string)($row['status'] ?? '') === 'active') {
                $connected = true;
                break;
            }
        }
        // Shared step ids (any plugin may use them).
        switch ($stepId) {
            case 'intro':
                return true;
            case 'egress':
                return !empty($egress['usable']);
            case 'sandbox_tls':
            case 'mtls':
                return !empty($mtls['cert']['readable']) && !empty($mtls['key']['readable']);
            case 'sandbox_creds':
            case 'creds':
            case 'oauth':
            case 'sandbox_or_oauth':
                return BanksConfig::providerConfigured($p);
            case 'connect_sandbox':
            case 'connect':
            case 'connect_prod':
                return $connected;
            case 'prod_integration':
                return false;
        }
        $payload = EventBus::emit('banks.setup.auto_complete', [
            'provider' => $p,
            'step_id' => $stepId,
            'complete' => false,
            'connected' => $connected,
            'egress' => $egress,
            'mtls' => $mtls,
        ]);
        return !empty($payload['complete']);
    }

    /** @return array{status:string,current_step:string,done:list<string>,skipped:list<string>,steps:list<array<string,mixed>>,egress:array} */
    public static function snapshot(string $provider): array
    {
        $p = BanksConfig::normalizeProvider($provider);
        $steps = self::steps($p);
        $prog = self::progress($p);
        $egress = BanksEgressIp::detect();
        $enriched = [];
        $current = '';
        foreach ($steps as $i => $step) {
            $id = (string)$step['id'];
            $done = in_array($id, $prog['done'], true) || self::autoComplete($p, $id);
            $skipped = in_array($id, $prog['skipped'], true);
            $complete = $done || $skipped;
            if ($current === '' && !$complete) {
                $current = $id;
            }
            $enriched[] = array_merge($step, [
                'index' => $i + 1,
                'done' => $done && !$skipped,
                'skipped' => $skipped,
                'complete' => $complete,
                'auto' => self::autoComplete($p, $id),
            ]);
        }
        if ($current === '' && $enriched !== []) {
            $current = (string)$enriched[count($enriched) - 1]['id'];
        }
        $allDone = true;
        foreach ($enriched as $s) {
            if (empty($s['complete']) && !empty($s['required'])) {
                $allDone = false;
                break;
            }
        }
        $connected = false;
        foreach (BankConnectionsRepository::listAll() as $row) {
            if ((string)($row['provider'] ?? '') === $p && (string)($row['status'] ?? '') === 'active') {
                $connected = true;
                break;
            }
        }
        $status = 'not_started';
        if ($connected) {
            $status = 'connected';
        } elseif ($allDone || BanksConfig::providerConfigured($p)) {
            $status = 'ready';
        } elseif ($prog['done'] !== [] || $prog['skipped'] !== []) {
            $status = 'in_progress';
        }
        return [
            'status' => $status,
            'current_step' => $current,
            'done' => $prog['done'],
            'skipped' => $prog['skipped'],
            'steps' => $enriched,
            'egress' => $egress,
            'configured' => BanksConfig::providerConfigured($p),
            'connected' => $connected,
        ];
    }

    /** @return array<string,array{status:string,current_step:string}> */
    public static function allSnapshots(): array
    {
        $out = [];
        foreach (BanksConfig::oauthProviders() as $p) {
            $s = self::snapshot($p);
            $out[$p] = [
                'status' => $s['status'],
                'current_step' => $s['current_step'],
                'configured' => $s['configured'],
                'connected' => $s['connected'],
            ];
        }
        return $out;
    }

    /**
     * Helper for bank plugins to build a step row.
     *
     * @param list<array{label:string,href:string}> $links
     * @param list<string> $agentCan
     * @param list<string> $browser
     * @return array{
     *   id:string,title:string,hint:string,links:list<array{label:string,href:string}>,
     *   required:bool,panel:string,agent_can:list<string>,ask_user:string,browser:list<string>
     * }
     */
    public static function step(
        string $id,
        string $titleKey,
        string $hintKey,
        array $links = [],
        bool $required = true,
        string $panel = '',
        array $agentCan = [],
        string $askUserKey = '',
        array $browser = []
    ): array {
        return [
            'id' => $id,
            'title' => t($titleKey),
            'hint' => t($hintKey),
            'links' => $links,
            'required' => $required,
            'panel' => $panel !== '' ? $panel : $id,
            'agent_can' => $agentCan,
            'ask_user' => $askUserKey !== '' ? t($askUserKey) : '',
            'browser' => $browser,
        ];
    }

    /**
     * Generic OAuth setup (egress → credentials → connect). Used by simple bank plugins.
     *
     * @return list<array<string,mixed>>
     */
    public static function stepsOauthSimple(
        string $credsTitleKey,
        string $credsHintKey,
        string $askUserKey,
        string $panel = 'oauth',
        array $agentCan = ['save_settings']
    ): array {
        return [
            self::step('egress', 'banks.setup.step.egress', 'banks.setup.step.egress_hint', [], true, 'egress',
                ['read_egress'], 'banks.setup.agent.ask.egress', []),
            self::step('oauth', $credsTitleKey, $credsHintKey, [], true, $panel, $agentCan, $askUserKey, []),
            self::step('connect', 'banks.setup.step.connect', 'banks.setup.step.connect_hint', [], true, 'connect',
                ['oauth_start'], 'banks.setup.agent.ask.connect', []),
        ];
    }
}
