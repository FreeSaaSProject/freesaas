<?php
declare(strict_types=1);

/** Build Tochka invoice from a docs instance and store documentId. */
final class DocsTochkaPush
{
    /**
     * @return array{ok:bool,error?:string,warning?:string,link?:array<string,mixed>}
     */
    public static function push(int $instanceId): array
    {
        if ($instanceId < 1) {
            return ['ok' => false, 'error' => t('docs_tochka.err.instance')];
        }
        $instance = DocsInstancesRepository::find($instanceId);
        if ($instance === null) {
            return ['ok' => false, 'error' => t('docs_tochka.err.instance')];
        }
        if ((string)($instance['kind'] ?? '') !== 'invoice') {
            return ['ok' => false, 'error' => t('docs_tochka.err.kind')];
        }
        if ((string)($instance['status'] ?? '') === 'void') {
            return ['ok' => false, 'error' => t('docs_tochka.err.void')];
        }

        $customerCode = DocsTochkaConfig::customerCode();
        $accountId = DocsTochkaConfig::accountId();
        if ($customerCode === '' || $accountId === '') {
            return ['ok' => false, 'error' => t('docs_tochka.err.config')];
        }

        $auth = self::resolveAuth();
        if (!$auth['ok']) {
            return $auth;
        }
        /** @var string $token */
        $token = $auth['token'];
        $connectionId = (int)$auth['connection_id'];

        $org = DocsConfig::org();
        $ndsRaw = (string)($org['vat_nds_kind'] ?? DocsConfig::VAT_NDS_KIND_DEFAULT);
        $warning = $ndsRaw === 'nds_20' ? t('docs_tochka.warn.nds_20') : '';
        $ndsKind = DocsTochkaInvoiceClient::mapNdsKind($ndsRaw);

        $payload = is_array($instance['payload'] ?? null) ? $instance['payload'] : [];
        $items = DocsSchema::normalizeItems($payload['items'] ?? []);
        if ($items === []) {
            return ['ok' => false, 'error' => t('docs_tochka.err.items')];
        }

        $secondSide = self::secondSide($instance);
        if ($secondSide === null) {
            return ['ok' => false, 'error' => t('docs_tochka.err.buyer')];
        }

        $positions = [];
        $totalAmount = 0.0;
        $totalNds = 0.0;
        foreach ($items as $it) {
            $sum = (float)$it['sum'];
            $nds = self::ndsFromGross($sum, $ndsKind);
            $positions[] = [
                'positionName' => (string)$it['name'],
                'unitCode' => self::unitCode((string)$it['unit']),
                'ndsKind' => $ndsKind,
                'price' => (float)$it['price'],
                'quantity' => (float)$it['qty'],
                'totalAmount' => $sum,
                'totalNds' => $nds,
            ];
            $totalAmount += $sum;
            $totalNds += $nds;
        }
        $totalAmount = round($totalAmount, 2);
        $totalNds = round($totalNds, 2);

        $number = trim((string)($payload['invoice_no'] ?? ''));
        if ($number === '') {
            $number = (string)(int)$instance['id'];
        }
        $basedOn = trim((string)($payload['basis'] ?? ''));

        $existing = DocsTochkaInvoicesRepository::findByInstance($instanceId);
        if ($existing !== null && trim((string)$existing['document_id']) !== '') {
            // API: no edit — delete then recreate.
            DocsTochkaInvoiceClient::deleteInvoice($token, (string)$existing['document_id']);
        }

        $body = [
            'accountId' => $accountId,
            'customerCode' => $customerCode,
            'SecondSide' => $secondSide,
            'Content' => [
                'Invoice' => [
                    'Positions' => $positions,
                    'totalAmount' => $totalAmount,
                    'totalNds' => $totalNds,
                    'number' => $number,
                    'basedOn' => $basedOn !== '' ? $basedOn : null,
                    'comment' => trim((string)($payload['vat_note'] ?? '')) ?: null,
                ],
            ],
        ];
        // Drop nulls in Invoice
        $inv = &$body['Content']['Invoice'];
        foreach (['basedOn', 'comment'] as $k) {
            if ($inv[$k] === null) {
                unset($inv[$k]);
            }
        }
        unset($inv);

        $res = DocsTochkaInvoiceClient::createInvoice($token, $body);
        if (!$res['ok']) {
            $err = t('docs_tochka.err.api') . ': ' . ($res['error'] !== '' ? $res['error'] : mb_substr($res['raw'], 0, 240));
            DocsTochkaInvoicesRepository::upsert([
                'id_instance' => $instanceId,
                'id_connection' => $connectionId,
                'status' => 'error',
                'nds_kind' => $ndsKind,
                'last_error' => $err,
                'meta' => ['http' => $res['http'], 'raw' => mb_substr($res['raw'], 0, 2000)],
            ]);
            return ['ok' => false, 'error' => $err];
        }

        $documentId = (string)(
            $res['data']['Data']['documentId']
            ?? $res['data']['Data']['DocumentId']
            ?? $res['data']['documentId']
            ?? ''
        );
        if ($documentId === '') {
            return ['ok' => false, 'error' => t('docs_tochka.err.no_document_id')];
        }

        DocsTochkaInvoicesRepository::upsert([
            'id_instance' => $instanceId,
            'id_connection' => $connectionId,
            'document_id' => $documentId,
            'status' => 'created',
            'payment_status' => '',
            'nds_kind' => $ndsKind,
            'total_amount' => $totalAmount,
            'total_nds' => $totalNds,
            'last_error' => '',
            'meta' => ['create' => $res['data']],
        ]);

        $link = DocsTochkaInvoicesRepository::findByInstance($instanceId);
        $out = ['ok' => true, 'link' => $link ?: []];
        if ($warning !== '') {
            $out['warning'] = $warning;
        }
        return $out;
    }

    /**
     * @return array{ok:bool,error?:string,link?:array<string,mixed>}
     */
    public static function refresh(int $instanceId): array
    {
        $link = DocsTochkaInvoicesRepository::findByInstance($instanceId);
        if ($link === null || trim((string)$link['document_id']) === '') {
            return ['ok' => false, 'error' => t('docs_tochka.err.no_link')];
        }
        $auth = self::resolveAuth();
        if (!$auth['ok']) {
            return $auth;
        }
        $res = DocsTochkaInvoiceClient::paymentStatus($auth['token'], (string)$link['document_id']);
        if (!$res['ok']) {
            $err = t('docs_tochka.err.api') . ': ' . ($res['error'] !== '' ? $res['error'] : mb_substr($res['raw'], 0, 240));
            DocsTochkaInvoicesRepository::upsert([
                'id_instance' => $instanceId,
                'last_error' => $err,
            ]);
            return ['ok' => false, 'error' => $err];
        }
        $pay = (string)(
            $res['data']['Data']['paymentStatus']
            ?? $res['data']['Data']['status']
            ?? $res['data']['paymentStatus']
            ?? ''
        );
        DocsTochkaInvoicesRepository::upsert([
            'id_instance' => $instanceId,
            'payment_status' => $pay,
            'status' => $pay !== '' ? $pay : (string)$link['status'],
            'last_error' => '',
            'meta' => ['payment' => $res['data']],
        ]);
        return ['ok' => true, 'link' => DocsTochkaInvoicesRepository::findByInstance($instanceId) ?: []];
    }

    /**
     * @return array{ok:bool,token?:string,connection_id?:int,error?:string}
     */
    public static function resolveAuth(): array
    {
        $jwt = DocsTochkaConfig::invoiceJwt();
        if ($jwt !== '') {
            return ['ok' => true, 'token' => $jwt, 'connection_id' => 0];
        }
        if (!class_exists('BankConnectionsRepository', false) || !class_exists('BankOAuth', false)) {
            return ['ok' => false, 'error' => t('docs_tochka.err.banks')];
        }
        $want = DocsTochkaConfig::connectionId();
        $conn = null;
        if ($want > 0) {
            $conn = BankConnectionsRepository::find($want, true);
        }
        if ($conn === null) {
            $conn = BankConnectionsRepository::findActiveByProvider('tochka');
        }
        if ($conn === null) {
            foreach (BankConnectionsRepository::listAll() as $row) {
                if ((string)($row['provider'] ?? '') === 'tochka' && (string)($row['status'] ?? '') === 'active') {
                    $conn = $row;
                    break;
                }
            }
        }
        $connectionId = (int)($conn['id'] ?? 0);
        if ($connectionId < 1) {
            return ['ok' => false, 'error' => t('docs_tochka.err.connection')];
        }
        try {
            $token = BankOAuth::accessToken($connectionId);
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
        return ['ok' => true, 'token' => $token, 'connection_id' => $connectionId];
    }

    /** @return array<string,mixed>|null */
    private static function secondSide(array $instance): ?array
    {
        $companyId = (int)($instance['id_company'] ?? 0);
        $dealId = (int)($instance['id_deal'] ?? 0);
        $name = '';
        $inn = '';
        $kpp = '';
        $address = '';

        if ($companyId < 1 && $dealId > 0 && Database::tableExists('base_crm_deals')) {
            $st = Database::pdo()->prepare('SELECT company_id FROM base_crm_deals WHERE id = ? LIMIT 1');
            $st->execute([$dealId]);
            $companyId = (int)$st->fetchColumn();
        }
        if ($companyId > 0 && Database::tableExists('base_crm_companies')) {
            $cols = 'name, inn, address';
            if (Database::columnExists('base_crm_companies', 'kpp')) {
                $cols .= ', kpp';
            }
            $st = Database::pdo()->prepare('SELECT ' . $cols . ' FROM base_crm_companies WHERE id = ? LIMIT 1');
            $st->execute([$companyId]);
            $c = $st->fetch(PDO::FETCH_ASSOC);
            if (is_array($c)) {
                $name = trim((string)($c['name'] ?? ''));
                $inn = preg_replace('/\D+/', '', (string)($c['inn'] ?? '')) ?? '';
                $kpp = preg_replace('/\D+/', '', (string)($c['kpp'] ?? '')) ?? '';
                $address = trim((string)($c['address'] ?? ''));
            }
        }
        if ($inn === '' || strlen($inn) < 10) {
            return null;
        }
        $type = strlen($inn) === 12 ? 'ip' : 'company';
        $out = [
            'taxCode' => $inn,
            'type' => $type,
            'secondSideName' => $name !== '' ? $name : $inn,
        ];
        if ($kpp !== '') {
            $out['kpp'] = $kpp;
        }
        if ($address !== '') {
            $out['legalAddress'] = $address;
        }
        return $out;
    }

    private static function ndsFromGross(float $gross, string $ndsKind): float
    {
        $rate = match ($ndsKind) {
            'nds_0', 'without_nds' => 0.0,
            'nds_5' => 5.0,
            'nds_7' => 7.0,
            'nds_10' => 10.0,
            'nds_22' => 22.0,
            default => 0.0,
        };
        if ($rate <= 0) {
            return 0.0;
        }
        return round($gross * $rate / (100.0 + $rate), 2);
    }

    private static function unitCode(string $unit): string
    {
        $u = mb_strtolower(trim($unit));
        $map = [
            'шт' => 'шт.', 'шт.' => 'шт.', 'pcs' => 'шт.',
            'усл' => 'усл.ед.', 'усл.ед.' => 'усл.ед.', 'услуга' => 'услуга.',
            'ч' => 'ч.', 'час' => 'ч.',
            'кг' => 'кг.', 'м' => 'м.',
        ];
        if (isset($map[$u])) {
            return $map[$u];
        }
        return 'усл.ед.';
    }
}
