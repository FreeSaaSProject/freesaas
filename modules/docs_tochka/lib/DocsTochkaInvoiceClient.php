<?php
declare(strict_types=1);

/**
 * Tochka Invoice REST (ManageInvoiceData) — lives in docs_tochka, not banks_tochka.
 * API base from banks tochka_api_base (default https://enter.tochka.com/uapi).
 */
final class DocsTochkaInvoiceClient
{
    /** Tochka Create Invoice ndsKind values (no historical nds_20). */
    public const NDS_KINDS = ['nds_0', 'nds_5', 'nds_7', 'nds_10', 'nds_22', 'without_nds'];

    public static function apiBase(): string
    {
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
    public static function getInvoice(string $accessToken, string $documentId): array
    {
        return self::request(
            'GET',
            '/invoice/v1.0/bills/' . rawurlencode($documentId),
            $accessToken
        );
    }

    /** @return array{ok:bool,http:int,data:mixed,raw:string,error:string} */
    public static function deleteInvoice(string $accessToken, string $documentId): array
    {
        return self::request(
            'DELETE',
            '/invoice/v1.0/bills/' . rawurlencode($documentId),
            $accessToken
        );
    }

    /** @return array{ok:bool,http:int,data:mixed,raw:string,error:string} */
    public static function paymentStatus(string $accessToken, string $documentId): array
    {
        return self::request(
            'GET',
            '/invoice/v1.0/bills/' . rawurlencode($documentId) . '/payment-status',
            $accessToken
        );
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
        $url = self::apiBase() . $path;
        $headers = [
            'Authorization: Bearer ' . $token,
            'Accept: application/json',
        ];
        return BankHttp::request($method, $url, $headers, $body);
    }
}
