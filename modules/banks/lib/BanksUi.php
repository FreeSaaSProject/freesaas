<?php
declare(strict_types=1);

/** Shared HTML snippets for bank plugin settings / wizard forms. */
final class BanksUi
{
    /** @param array<string,string> $cfg */
    public static function secretKeepLabel(array $cfg, string $key): string
    {
        $masked = (string)($cfg[$key . '_masked'] ?? '—');
        return t('banks.settings.secret_keep') . ' — ' . t('banks.settings.current', ['masked' => $masked]);
    }

    /** @param array<string,string> $cfg */
    public static function redirectFieldHtml(string $provider, array $cfg): string
    {
        $name = $provider . '_redirect_uri';
        $value = (string)($cfg[$name] ?? '');
        $suggested = (string)($cfg[$name . '_suggested'] ?? BanksConfig::oauthRedirectUri($provider));
        if ($value === '' && $suggested !== '') {
            $value = $suggested;
        }
        $html = '<label>' . e(t('banks.settings.redirect_uri'))
            . '<input name="' . e($name) . '" value="' . e($value) . '" readonly class="banks-redirect-uri" onclick="this.select()">'
            . '<span class="muted">' . e(t('banks.settings.redirect_uri_hint')) . '</span>';
        if ($suggested !== '' && $value !== $suggested) {
            $html .= '<span class="muted">' . e(t('banks.settings.redirect_uri_auto')) . ': '
                . '<code class="banks-redirect-code">' . e($suggested) . '</code></span>';
        }
        $html .= '</label>';
        return $html;
    }

    public static function redirectReadonlyHtml(string $provider): string
    {
        return '<label>' . e(t('banks.settings.redirect_uri'))
            . '<input readonly class="banks-redirect-uri" value="'
            . e(BanksConfig::effectiveRedirectUri($provider))
            . '" onclick="this.select()">'
            . '<span class="muted">' . e(t('banks.settings.redirect_uri_hint')) . '</span></label>';
    }

    /**
     * Generic OAuth client_id / secret / redirect fields.
     *
     * @param array<string,string> $cfg
     */
    public static function oauthCredsFieldsHtml(string $provider, array $cfg): string
    {
        $idKey = $provider . '_client_id';
        $secretKey = $provider . '_client_secret';
        return '<label>' . e(t('banks.settings.client_id'))
            . '<input name="' . e($idKey) . '" value="' . e((string)($cfg[$idKey] ?? '')) . '"></label>'
            . '<label>' . e(t('banks.settings.client_secret'))
            . '<input type="password" name="' . e($secretKey) . '" value="" autocomplete="new-password">'
            . '<span class="muted">' . e(self::secretKeepLabel($cfg, $secretKey)) . '</span></label>'
            . self::redirectFieldHtml($provider, $cfg);
    }

    /**
     * Extra plugin keys declared in the registry (sandbox checkbox, scope).
     *
     * @param array<string,string> $cfg
     */
    public static function registryExtraFieldsHtml(string $provider, array $cfg): string
    {
        $p = strtolower(trim($provider));
        if ($p === '' || !class_exists('BankProviders', false)) {
            return '';
        }
        $meta = BankProviders::meta($p);
        if ($meta === null) {
            return '';
        }
        $html = '';
        $module = (string)($meta['module'] ?? '');
        foreach ($meta['checkbox_keys'] ?? [] as $key) {
            $key = (string)$key;
            if ($key === '' || strpos($key, $p . '_') !== 0) {
                continue;
            }
            $suffix = substr($key, strlen($p) + 1);
            $pluginKey = $module !== '' ? ($module . '.settings.' . $suffix) : '';
            $label = $pluginKey !== '' ? t($pluginKey) : $key;
            if ($pluginKey === '' || $label === $pluginKey) {
                $hubKey = 'banks.settings.' . $suffix;
                $hubLabel = t($hubKey);
                $label = $hubLabel !== $hubKey ? $hubLabel : $key;
            }
            $checked = (($cfg[$key] ?? '0') === '1') ? ' checked' : '';
            $html .= '<label class="check"><input type="checkbox" name="' . e($key) . '" value="1"'
                . $checked . '> ' . e($label) . '</label>';
        }
        $scopeKey = $p . '_scope';
        $keys = is_array($meta['settings_keys'] ?? null) ? $meta['settings_keys'] : [];
        if (in_array($scopeKey, $keys, true)) {
            $html .= '<label>' . e(t('banks.settings.scope'))
                . '<input name="' . e($scopeKey) . '" value="' . e((string)($cfg[$scopeKey] ?? '')) . '"></label>';
        }
        return $html;
    }

    public static function settingsFormOpen(string $tab, bool $multipart = false): string
    {
        $enc = $multipart ? ' enctype="multipart/form-data"' : '';
        return '<form method="post" class="form-grid form-wide banks-settings-form"' . $enc
            . ' action="/banks/settings?tab=' . e(urlencode($tab)) . '">'
            . '<input type="hidden" name="banks_settings_tab" value="' . e($tab) . '">';
    }

    public static function settingsFormClose(): string
    {
        return '<div class="page-actions">'
            . '<button class="btn-primary" type="submit">' . e(t('core.common.save')) . '</button>'
            . '<a class="btn-secondary" href="/banks">' . e(t('core.common.cancel')) . '</a>'
            . '</div></form>';
    }

    public static function wizardSaveOpen(string $stepId, bool $multipart = false): string
    {
        $enc = $multipart ? ' enctype="multipart/form-data"' : '';
        return '<form method="post" class="form-grid"' . $enc . '>'
            . '<input type="hidden" name="wizard_action" value="save_step">'
            . '<input type="hidden" name="step_id" value="' . e($stepId) . '">';
    }

    public static function wizardSaveClose(string $extraButtons = ''): string
    {
        return '<div class="page-actions">'
            . '<button type="submit" class="btn-primary">' . e(t('core.common.save')) . '</button>'
            . $extraButtons
            . '</div></form>';
    }

    /**
     * File inputs for mTLS cert/key/ca. Field names: `{provider}_mtls_{kind}_file`.
     *
     * @param array<string,array{path?:string,exists?:bool,readable?:bool,bytes?:int}> $status
     * @param list<string> $kinds
     */
    public static function mtlsFileFieldsHtml(string $provider, array $status, array $kinds = ['cert', 'key', 'ca']): string
    {
        $labels = [
            'cert' => t('banks.settings.mtls_cert'),
            'key' => t('banks.settings.mtls_key'),
            'ca' => t('banks.settings.mtls_ca'),
        ];
        $html = '';
        foreach ($kinds as $kind) {
            $kind = (string)$kind;
            $st = is_array($status[$kind] ?? null) ? $status[$kind] : [];
            $html .= '<label>' . e($labels[$kind] ?? $kind)
                . '<input type="file" name="' . e($provider . '_mtls_' . $kind . '_file')
                . '" accept=".cer,.crt,.pem,.key,.p12,.pfx">';
            if (!empty($st['readable'])) {
                $html .= '<span class="muted">' . e(t('banks.settings.mtls_on_disk')) . ': '
                    . e(basename((string)($st['path'] ?? '')));
                if (isset($st['bytes'])) {
                    $html .= ' (' . (int)$st['bytes'] . ' ' . e(t('banks.settings.mtls_bytes')) . ')';
                }
                $html .= '</span>';
            } else {
                $html .= '<span class="muted">' . e(t('banks.settings.mtls_missing')) . '</span>';
            }
            $html .= '</label>';
        }
        return $html;
    }
}
