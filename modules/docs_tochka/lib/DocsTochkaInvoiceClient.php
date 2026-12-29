<?php
declare(strict_types=1);

/**
 * Tochka Invoice REST (ManageInvoiceData) — lives in docs_tochka, not banks_tochka.
 * API base from banks tochka_api_base (default https://enter.tochka.com/uapi).
 */
final class DocsTochkaInvoiceClient
{
    public const PERMISSION = 'ManageInvoiceData';

    /** Tochka Create Invoice ndsKind values (no historical nds_20). */
    public const NDS_KINDS = ['nds_0', 'nds_5', 'nds_7', 'nds_10', 'nds_22', 'without_nds'];

    public static function sandbox(): bool
    {
        return class_exists('BanksConfig', false) && !empty(BanksConfig::providerCreds('tochka')['sandbox']);
    }

    public static function apiBase(): string
    {
        if (self::sandbox()) {
            return 'https://enter.tochka.com/sandbox/v2';
        }
        if (class_exists('BanksConfig', false)) {
            $c = BanksConfig::providerCreds('tochka');
            return rtrim((string)($c['api_base'] ?? 'https://enter.tochka.com/uapi'), '/');
        }
        return 'https://enter.tochka.com/uapi';
    }

    /** Map docs org vat_nds_kind → Tochka ndsKind (nds_20 → nds_22). */
    public static function mapNdsKind(string $kind): string
    {
        $kind = DocsConfig::normalizeVatNdsKind($kind);
        if ($kind === 'nds_20') {
            return 'nds_22';
        }
        return in_array($kind, self::NDS_KINDS, true) ? $kind : 'without_nds';
    }

    /**
     * @param array<string,mixed> $body Data payload (without outer Data wrapper if already wrapped)
     * @return array{ok:bool,http:int,data:mixed,raw:string,error:string}
     */
    public static function createInvoice(string $accessToken, array $body): array
    {
        return self::request('POST', '/invoice/v1.0/bills', $accessToken, ['Data' => $body]);
    }

    /** @return array{ok:bool,http:int,data:mixed,raw:string,error:string} */
    public static function deleteInvoice(string $accessToken, string $customerCode, string $documentId): array
    {
        return self::request('DELETE', self::billPath($customerCode, $documentId), $accessToken);
    }

    /** @return array{ok:bool,http:int,data:mixed,raw:string,error:string} */
    public static function paymentStatus(string $accessToken, string $customerCode, string $documentId): array
    {
        return self::request('GET', self::billPath($customerCode, $documentId) . '/payment-status', $accessToken);
    }

    /**
     * @param array<string,mixed> $body
     * @return array{ok:bool,http:int,data:mixed,raw:string,error:string}
     */
    public static function createClosing(string $accessToken, array $body): array
    {
        return self::request('POST', '/invoice/v1.0/closing-documents', $accessToken, ['Data' => $body]);
    }

    /** @return array{ok:bool,http:int,data:mixed,raw:string,error:string} */
    public static function deleteClosing(string $accessToken, string $customerCode, string $documentId): array
    {
        return self::request('DELETE', self::closingPath($customerCode, $documentId), $accessToken);
    }

    /** @return array{ok:bool,http:int,data:mixed,raw:string,error:string} */
    public static function file(string $accessToken, string $customerCode, string $documentId, bool $closing): array
    {
        $path = $closing ? self::closingPath($customerCode, $documentId) : self::billPath($customerCode, $documentId);
        return self::request('GET', $path . '/file', $accessToken);
    }

    /**
     * Read-only access probe: asks for a document that does not exist.
     * @return string granted|missing|'' when the answer is inconclusive
     */
    public static function probeAccess(string $accessToken, string $customerCode): string
    {
        $res = self::paymentStatus($accessToken, $customerCode, '00000000-0000-0000-0000-000000000000');
        if ($res['ok']) {
            return 'granted';
        }
        $data = is_array($res['data']) ? $res['data'] : [];
        $detail = strtolower(self::errorDetail($data));
        if ($res['http'] === 403 && strpos($detail, 'forbidden by consent') !== false) {
            return 'missing';
        }
        if ($res['http'] === 404 && is_array($data['Errors'] ?? null)) {
            return 'granted';
        }
        return '';
    }

    /** @return array{ok:bool,http:int,data:mixed,raw:string,error:string} */
    public static function customers(string $accessToken): array
    {
        return self::request('GET', '/open-banking/v1.0/customers', $accessToken);
    }

    /** @return array{ok:bool,http:int,data:mixed,raw:string,error:string} */
    public static function accounts(string $accessToken): array
    {
        return self::request('GET', '/open-banking/v1.0/accounts', $accessToken);
    }

    /** @return array{ok:bool,http:int,data:mixed,raw:string,error:string} */
    public static function consents(string $accessToken): array
    {
        return self::request('GET', '/consent/v1.0/consents', $accessToken);
    }

    private static function closingPath(string $customerCode, string $documentId): string
    {
        return '/invoice/v1.0/closing-documents/' . rawurlencode($customerCode) . '/' . rawurlencode($documentId);
    }

    private static function billPath(string $customerCode, string $documentId): string
    {
        return '/invoice/v1.0/bills/' . rawurlencode($customerCode) . '/' . rawurlencode($documentId);
    }

    /**
     * @param array<string,mixed>|null $body
     * @return array{ok:bool,http:int,data:mixed,raw:string,error:string}
     */
    private static function request(string $method, string $path, string $token, ?array $body = null): array
    {
        if (!class_exists('BankHttp', false)) {
            return ['ok' => false, 'http' => 0, 'data' => null, 'raw' => '', 'error' => 'BankHttp missing'];
        }
        if (self::sandbox()) {
            $token = 'sandbox.jwt.token';
        }
        $url = self::apiBase() . $path;
        $headers = [
            'Authorization: Bearer ' . $token,
            'Accept: application/json',
        ];
        $res = BankHttp::request($method, $url, $headers, $body);
        if (!$res['ok'] && is_array($res['data'])) {
            $detail = self::errorDetail($res['data']);
            if ($detail !== '') {
                $res['error'] = $detail . ' (' . $res['error'] . ')';
            }
        }
        return $res;
    }

    /** @param array<string,mixed> $data */
    private static function errorDetail(array $data): string
    {
        $parts = [];
        foreach (is_array($data['Errors'] ?? null) ? $data['Errors'] : [] as $err) {
            $msg = is_array($err) ? trim((string)($err['message'] ?? '')) : '';
            if ($msg !== '') {
                $parts[] = $msg;
            }
        }
        if ($parts === [] && is_string($data['message'] ?? null)) {
            $parts[] = trim($data['message']);
        }
        return mb_substr(implode('; ', array_unique($parts)), 0, 300);
    }
}
