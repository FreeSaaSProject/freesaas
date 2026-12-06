<?php
declare(strict_types=1);

/** Alfa UL: setup wizard steps + hub integration cards (sandbox/prod). */
final class BanksAlfaUlHub
{
    /**
     * @param mixed $payload
     * @return mixed
     */
    public static function onSetupSteps($payload)
    {
        if (!is_array($payload) || (string)($payload['provider'] ?? '') !== 'alfa_ul') {
            return $payload;
        }
        if (!empty($payload['steps']) && is_array($payload['steps'])) {
            return $payload;
        }
        $sandbox = 'https://developers.alfabank.ru/selfservice/sandbox/accounts';
        $prod = 'https://developers.alfabank.ru/selfservice/prod/accounts';
        $payload['steps'] = [
            BanksSetupWizard::step('intro', 'banks.setup.alfa.intro', 'banks.setup.alfa.intro_hint', [
                ['label' => 'Sandbox H2H', 'href' => $sandbox],
                ['label' => 'Prod', 'href' => $prod],
            ], false, 'intro', ['mark_done'], 'banks.setup.agent.ask.alfa_intro', [$sandbox, $prod]),
            BanksSetupWizard::step('egress', 'banks.setup.step.egress', 'banks.setup.step.egress_hint', [], true, 'egress',
                ['read_egress'], 'banks.setup.agent.ask.egress', []),
            BanksSetupWizard::step('sandbox_tls', 'banks.setup.alfa.sandbox_tls', 'banks.setup.alfa.sandbox_tls_hint', [], true, 'sandbox_tls',
                ['upload_cert', 'upload_key'], 'banks.setup.agent.ask.alfa_tls', []),
            BanksSetupWizard::step('sandbox_creds', 'banks.setup.alfa.sandbox_creds', 'banks.setup.alfa.sandbox_creds_hint', [
                ['label' => 'H2H sandbox', 'href' => $sandbox],
            ], true, 'sandbox_creds',
                ['save_settings', 'probe'], 'banks.setup.agent.ask.alfa_sandbox_creds', [$sandbox]),
            BanksSetupWizard::step('connect_sandbox', 'banks.setup.alfa.connect_sandbox', 'banks.setup.alfa.connect_sandbox_hint', [], true, 'connect',
                ['oauth_start'], 'banks.setup.agent.ask.connect', []),
            BanksSetupWizard::step('prod_integration', 'banks.setup.alfa.prod_integration', 'banks.setup.alfa.prod_integration_hint', [
                ['label' => 'Create H2H (prod)', 'href' => $prod],
            ], false, 'prod_integration',
                ['read_redirect_uri', 'mark_done'], 'banks.setup.agent.ask.alfa_prod_integration', [$prod]),
            BanksSetupWizard::step('prod_csr', 'banks.setup.alfa.prod_csr', 'banks.setup.alfa.prod_csr_hint', [
                ['label' => 'TLS docs', 'href' => 'https://developers.alfabank.ru/products/alfa-api/documentation/articles/selfservice/articles/tls/tls'],
            ], false, 'prod_csr',
                ['csr_generate'], 'banks.setup.agent.ask.alfa_csr', [$prod]),
            BanksSetupWizard::step('prod_cert', 'banks.setup.alfa.prod_cert', 'banks.setup.alfa.prod_cert_hint', [], false, 'prod_cert',
                ['upload_cert', 'save_settings'], 'banks.setup.agent.ask.alfa_prod_cert', [$prod]),
            BanksSetupWizard::step('connect_prod', 'banks.setup.alfa.connect_prod', 'banks.setup.alfa.connect_prod_hint', [], false, 'connect',
                ['oauth_start'], 'banks.setup.agent.ask.connect', []),
        ];
        return $payload;
    }

    /**
     * @param mixed $payload
     * @return mixed
     */
    public static function onSetupAutoComplete($payload)
    {
        if (!is_array($payload) || (string)($payload['provider'] ?? '') !== 'alfa_ul') {
            return $payload;
        }
        $stepId = (string)($payload['step_id'] ?? '');
        $mtls = is_array($payload['mtls'] ?? null) ? $payload['mtls'] : [];
        if ($stepId === 'prod_csr' && class_exists('BanksAlfaCsr', false)) {
            $csr = BanksAlfaCsr::csrStatus();
            $payload['complete'] = !empty($csr['readable']);
            return $payload;
        }
        if ($stepId === 'prod_cert') {
            $payload['complete'] = !empty($mtls['cert']['readable'])
                && (int)BanksConfig::get('alfa_ul_sandbox', 0) !== 1
                && BanksConfig::providerConfigured('alfa_ul');
            return $payload;
        }
        return $payload;
    }

    /**
     * Hub cards for sandbox/prod integrations.
     *
     * @param mixed $payload
     * @return mixed
     */
    public static function onHubPanels($payload)
    {
        if (!is_array($payload) || !BanksIntegrationRepository::ready()) {
            return $payload;
        }
        BanksIntegrationRepository::ensureAlfaUlSlots();
        $cards = [];
        foreach (BanksIntegrationRepository::listByProvider('alfa_ul') as $ai) {
            $aid = (int)($ai['id'] ?? 0);
            if ($aid < 1) {
                continue;
            }
            $cards[] = [
                'label' => (string)($ai['label'] ?? ''),
                'env' => (string)($ai['env'] ?? ''),
                'status' => (string)($ai['status'] ?? ''),
                'settings_href' => '/banks/integrations/' . $aid,
                'connect_href' => '/banks/oauth/alfa_ul/start?integration_id=' . $aid,
            ];
        }
        if ($cards === []) {
            return $payload;
        }
        $panels = is_array($payload['panels'] ?? null) ? $payload['panels'] : [];
        $panels[] = [
            'id' => 'alfa_ul_integrations',
            'title' => t('banks.int.alfa_heading'),
            'lede' => t('banks.int.alfa_lede'),
            'cards' => $cards,
        ];
        $payload['panels'] = $panels;
        return $payload;
    }

    /**
     * Treat any configured sandbox/prod integration as providerConfigured.
     *
     * @param mixed $payload
     * @return mixed
     */
    public static function onProviderConfigured($payload)
    {
        if (!is_array($payload) || (string)($payload['provider'] ?? '') !== 'alfa_ul') {
            return $payload;
        }
        if (!empty($payload['configured'])) {
            return $payload;
        }
        if (!BanksIntegrationRepository::ready()) {
            return $payload;
        }
        BanksIntegrationRepository::ensureAlfaUlSlots();
        foreach (BanksIntegrationRepository::listByProvider('alfa_ul') as $ai) {
            $full = BanksIntegrationRepository::find((int)$ai['id'], true);
            if ($full && BanksIntegrationRepository::isConfigured($full)) {
                $payload['configured'] = true;
                break;
            }
        }
        return $payload;
    }
}
