<?php
declare(strict_types=1);

/** docs module ini helpers (cfg/modules/docs.ini). */
final class DocsConfig
{
    /**
     * Organization requisites available to templates as {org.key}.
     * vat_nds_kind / vat_price_includes are RF (Russia) tax defaults — not a universal VAT model.
     */
    public const ORG_KEYS = [
        'name', 'short_name', 'brand', 'inn', 'kpp', 'ogrn', 'ogrn_date', 'okpo', 'registrar',
        'license', 'license_date', 'license_issuer', 'license_issuer_address', 'license_scope',
        'address', 'city', 'region', 'region_genitive', 'phone', 'email', 'site', 'domain',
        'director', 'director_genitive', 'director_short', 'director_short_genitive',
        'director_title', 'director_title_genitive', 'director_initials', 'accountant_initials',
        'authority',
        'bank', 'bank_invoice', 'account', 'corr_account', 'bik',
        'signature', 'stamp',
        'vat_nds_kind', 'vat_price_includes',
    ];

    /**
     * RF VAT rate codes (incl. historical 20% for pre-2026 prints).
     * @var list<string>
     */
    public const VAT_NDS_KINDS = [
        'without_nds',
        'nds_0',
        'nds_5',
        'nds_7',
        'nds_10',
        'nds_20',
        'nds_22',
    ];

    public const VAT_NDS_KIND_DEFAULT = 'without_nds';

    /** @var array<string,string>|null */
    private static $orgCache = null;

    /** @return array<string,string> key => value (all ORG_KEYS present) */
    public static function org(): array
    {
        if (self::$orgCache !== null) {
            return self::$orgCache;
        }
        // base64(JSON): values contain quotes («ООО "…"») that plain ini values do not survive.
        $raw = (string)Config::get('docs', 'org', '');
        $decoded = $raw !== '' ? json_decode((string)base64_decode($raw, true), true) : null;
        $out = [];
        foreach (self::ORG_KEYS as $k) {
            $out[$k] = is_array($decoded) && is_scalar($decoded[$k] ?? null) ? trim((string)$decoded[$k]) : '';
        }
        $out['vat_nds_kind'] = self::normalizeVatNdsKind($out['vat_nds_kind']);
        $out['vat_price_includes'] = self::normalizeVatPriceIncludes($out['vat_price_includes']);
        return self::$orgCache = $out;
    }

    /** @param array<string,mixed> $values */
    public static function setOrg(array $values): void
    {
        $out = [];
        foreach (self::ORG_KEYS as $k) {
            $out[$k] = mb_substr(trim((string)($values[$k] ?? '')), 0, 500);
        }
        $out['vat_nds_kind'] = self::normalizeVatNdsKind($out['vat_nds_kind']);
        $out['vat_price_includes'] = self::normalizeVatPriceIncludes($out['vat_price_includes']);
        Config::set('docs', 'org', base64_encode((string)json_encode($out, JSON_UNESCAPED_UNICODE)));
        self::$orgCache = $out;
    }

    public static function normalizeVatNdsKind(string $raw): string
    {
        $raw = trim($raw);
        return in_array($raw, self::VAT_NDS_KINDS, true) ? $raw : self::VAT_NDS_KIND_DEFAULT;
    }

    /** Stored as "1" / "0". Empty → "1" (prices include VAT). */
    public static function normalizeVatPriceIncludes(string $raw): string
    {
        $raw = strtolower(trim($raw));
        if ($raw === '' || in_array($raw, ['1', 'true', 'on', 'yes'], true)) {
            return '1';
        }
        if (in_array($raw, ['0', 'false', 'off', 'no'], true)) {
            return '0';
        }
        return '1';
    }

    /** Human-readable RF VAT label for templates ({org.vat_label}). */
    public static function vatLabel(?string $kind = null): string
    {
        $kind = self::normalizeVatNdsKind($kind ?? self::org()['vat_nds_kind']);
        return t('docs.org.vat_nds_kind.' . $kind);
    }

    /** Optional DaData API key for INN lookup (cfg/modules/docs.ini). */
    public static function dadataApiKey(): string
    {
        return trim((string)Config::get('docs', 'dadata_api_key', ''));
    }

    public static function setDadataApiKey(string $key): void
    {
        Config::set('docs', 'dadata_api_key', trim($key));
    }

    public static function qrArchive(): bool
    {
        $raw = strtolower(trim((string)Config::get('docs', 'qr_archive', '0')));
        return in_array($raw, ['1', 'true', 'on', 'yes'], true);
    }

    public static function setQrArchive(bool $on): void
    {
        Config::set('docs', 'qr_archive', $on ? '1' : '0');
    }

    public static function fillTemplatesEnabled(): bool
    {
        $raw = strtolower(trim((string)Config::get('docs', 'fill_templates', '1')));
        return !in_array($raw, ['0', 'false', 'off', 'no'], true);
    }

    public static function setFillTemplatesEnabled(bool $on): void
    {
        Config::set('docs', 'fill_templates', $on ? '1' : '0');
    }

    /** Medcard kinds: medical staff, or desk print (labels + print buttons only). */
    public static function canSeeKind(string $kind): bool
    {
        if (!DocsDefsRepository::isMedicalKind($kind)) {
            return true;
        }
        return Auth::can('docs.medical') || Auth::can('docs.print');
    }

    public static function canSeeEventDocs(): bool
    {
        if (!Auth::can('docs.view') && !Auth::can('docs.print')) {
            return false;
        }
        return Auth::capability('EVT_DOC_LINKS') || Auth::capability('SUPERADMIN_ACCESS');
    }
}
