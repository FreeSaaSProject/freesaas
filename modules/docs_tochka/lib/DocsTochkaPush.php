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
            return ['ok' => false, 'error' => t('docs_tochka.err.config'), 'setup' => true];
        }

        $auth = self::resolveAuth();
        if (!$auth['ok']) {
            return $auth + ['setup' => true];
        }
        /** @var string $token */
        $token = $auth['token'];
        $connectionId = (int)$auth['connection_id'];

        $doc = self::prepare($instance);
        if (!$doc['ok']) {
            return $doc;
        }
        $warning = $doc['warning'];
        $ndsKind = $doc['nds_kind'];
        $payload = $doc['payload'];
        $secondSide = $doc['second_side'];
        $positions = $doc['positions'];
        $totalAmount = $doc['total_amount'];
        $totalNds = $doc['total_nds'];

        $number = trim((string)($payload['invoice_no'] ?? ''));
        if ($number === '') {
            $number = (string)(int)$instance['id'];
        }
        $basedOn = trim((string)($payload['basis'] ?? ''));

        $existing = DocsTochkaInvoicesRepository::findByInstance($instanceId);
        if ($existing !== null && trim((string)$existing['document_id']) !== '') {
            // API: no edit — delete then recreate.
            $del = DocsTochkaInvoiceClient::deleteInvoice($token, self::linkCustomer($existing), (string)$existing['document_id']);
            if ($del['ok'] && ($del['data']['Data']['result'] ?? true) === false) {
                $del['ok'] = false;
                $del['error'] = t('docs_tochka.err.delete_refused');
            }
            if (!$del['ok'] && $del['http'] !== 404) {
                $fail = self::apiFailure($del, 'docs_tochka.err.delete');
                DocsTochkaInvoicesRepository::upsert(['id_instance' => $instanceId, 'last_error' => $fail['error']]);
                return $fail;
            }
            DocsTochkaInvoicesRepository::upsert([
                'id_instance' => $instanceId,
                'document_id' => '',
                'payment_status' => '',
            ]);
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
        $date = trim((string)($payload['invoice_date'] ?? ''));
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $inv['date'] = $date;
        } elseif ((int)($instance['dt_create'] ?? 0) > 0) {
            $inv['date'] = date('Y-m-d', (int)$instance['dt_create']);
        }
        unset($inv);

        $res = DocsTochkaInvoiceClient::createInvoice($token, $body);
        if (!$res['ok']) {
            $fail = self::apiFailure($res);
            $err = $fail['error'];
            DocsTochkaInvoicesRepository::upsert([
                'id_instance' => $instanceId,
                'id_connection' => $connectionId,
                'status' => 'error',
                'nds_kind' => $ndsKind,
                'last_error' => $err,
                'meta' => ['http' => $res['http'], 'raw' => mb_substr($res['raw'], 0, 2000)],
            ]);
            return $fail;
        }
        DocsTochkaSetup::rememberPermission('granted');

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
            'meta' => ['create' => $res['data'], 'customer_code' => $customerCode],
        ]);

        $link = DocsTochkaInvoicesRepository::findByInstance($instanceId);
        $out = ['ok' => true, 'link' => $link ?: []];
        if ($warning !== '') {
            $out['warning'] = $warning;
        }
        return $out;
    }

    /**
     * Buyer and positions shared by invoices and closing documents.
     * @param array<string,mixed> $instance
     * @return array<string,mixed>
     */
    private static function prepare(array $instance): array
    {
        $org = DocsConfig::org();
        $ndsRaw = (string)($org['vat_nds_kind'] ?? DocsConfig::VAT_NDS_KIND_DEFAULT);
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
        return [
            'ok' => true,
            'warning' => $ndsRaw === 'nds_20' ? t('docs_tochka.warn.nds_20') : '',
            'nds_kind' => $ndsKind,
            'payload' => $payload,
            'second_side' => $secondSide,
            'positions' => $positions,
            'total_amount' => round($totalAmount, 2),
            'total_nds' => round($totalNds, 2),
        ];
    }

    /**
     * Create an act or UPD in Tochka from an act, or from an invoice already issued there.
     * @return array<string,mixed>
     */
    public static function closing(int $instanceId, string $kind): array
    {
        if (!in_array($kind, DocsTochkaClosingRepository::KINDS, true)) {
            return ['ok' => false, 'error' => t('docs_tochka.err.action')];
        }
        if (!DocsTochkaClosingRepository::ready()) {
            return ['ok' => false, 'error' => t('docs_tochka.status.issue_table')];
        }
        $instance = $instanceId > 0 ? DocsInstancesRepository::find($instanceId) : null;
        if ($instance === null) {
            return ['ok' => false, 'error' => t('docs_tochka.err.instance')];
        }
        $source = (string)($instance['kind'] ?? '');
        if (!in_array($source, ['invoice', 'act'], true)) {
            return ['ok' => false, 'error' => t('docs_tochka.err.closing_kind')];
        }
        if ((string)($instance['status'] ?? '') === 'void') {
            return ['ok' => false, 'error' => t('docs_tochka.err.void')];
        }
        $customerCode = DocsTochkaConfig::customerCode();
        $accountId = DocsTochkaConfig::accountId();
        if ($customerCode === '' || $accountId === '') {
            return ['ok' => false, 'error' => t('docs_tochka.err.config'), 'setup' => true];
        }
        $parent = '';
        if ($source === 'invoice') {
            $link = DocsTochkaInvoicesRepository::findByInstance($instanceId);
            $parent = $link !== null ? trim((string)$link['document_id']) : '';
            if ($parent === '') {
                return ['ok' => false, 'error' => t('docs_tochka.err.no_link')];
            }
            if (self::linkCustomer($link) !== $customerCode) {
                $parent = '';
            }
        }
        $auth = self::resolveAuth();
        if (!$auth['ok']) {
            return $auth + ['setup' => true];
        }
        $token = (string)$auth['token'];
        $doc = self::prepare($instance);
        if (!$doc['ok']) {
            return $doc;
        }
        $payload = $doc['payload'];
        $number = trim((string)($payload[$source . '_no'] ?? ''));
        if ($number === '') {
            $number = (string)$instanceId;
        }
        $existing = DocsTochkaClosingRepository::find($instanceId, $kind);
        $date = $source === 'act'
            ? trim((string)($payload['act_date'] ?? ''))
            : (string)($existing['doc_date'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $date = $source === 'act' && (int)($instance['dt_create'] ?? 0) > 0
                ? date('Y-m-d', (int)$instance['dt_create'])
                : date('Y-m-d');
        }
        $content = [
            'Positions' => $doc['positions'],
            'date' => $date,
            'totalAmount' => $doc['total_amount'],
            'totalNds' => $doc['total_nds'],
            'number' => $number,
        ];
        $basedOn = trim((string)($payload['basis'] ?? ''));
        if ($basedOn !== '') {
            $content['basedOn'] = $basedOn;
        }
        if ($kind === 'upd') {
            $content['function'] = $doc['nds_kind'] === 'without_nds' ? 'dop' : 'schfdop';
        }
        $body = [
            'accountId' => $accountId,
            'customerCode' => $customerCode,
            'SecondSide' => $doc['second_side'],
            'Content' => [$kind === 'upd' ? 'Upd' : 'Act' => $content],
        ];
        if ($parent !== '') {
            $body['documentId'] = $parent;
        }

        if ($existing !== null) {
            $del = DocsTochkaInvoiceClient::deleteClosing($token, (string)$existing['customer_code'], (string)$existing['document_id']);
            if ($del['ok'] && ($del['data']['Data']['result'] ?? true) === false) {
                $del['ok'] = false;
                $del['error'] = t('docs_tochka.err.delete_refused');
            }
            if (!$del['ok'] && $del['http'] !== 404) {
                return self::apiFailure($del, 'docs_tochka.err.closing_delete');
            }
            DocsTochkaClosingRepository::delete($instanceId, $kind);
        }

        $res = DocsTochkaInvoiceClient::createClosing($token, $body);
        if (!$res['ok']) {
            return self::apiFailure($res);
        }
        DocsTochkaSetup::rememberPermission('granted');
        $documentId = (string)($res['data']['Data']['documentId'] ?? '');
        if ($documentId === '') {
            return ['ok' => false, 'error' => t('docs_tochka.err.no_document_id')];
        }
        DocsTochkaClosingRepository::save($instanceId, $kind, [
            'document_id' => $documentId,
            'parent_document_id' => $parent,
            'customer_code' => $customerCode,
            'doc_number' => $number,
            'doc_date' => $date,
            'total_amount' => $doc['total_amount'],
        ]);
        $out = ['ok' => true, 'closing' => DocsTochkaClosingRepository::find($instanceId, $kind) ?: []];
        if ($doc['warning'] !== '') {
            $out['warning'] = $doc['warning'];
        }
        return $out;
    }

    /**
     * PDF of the invoice or of a closing document created for the instance.
     * @return array<string,mixed>
     */
    public static function pdf(int $instanceId, string $kind): array
    {
        if ($kind === 'invoice') {
            $link = DocsTochkaInvoicesRepository::findByInstance($instanceId);
            $documentId = $link !== null ? trim((string)$link['document_id']) : '';
            $customerCode = $link !== null ? self::linkCustomer($link) : '';
        } elseif (in_array($kind, DocsTochkaClosingRepository::KINDS, true)) {
            $row = DocsTochkaClosingRepository::find($instanceId, $kind);
            $documentId = $row !== null ? trim((string)$row['document_id']) : '';
            $customerCode = $row !== null ? (string)$row['customer_code'] : '';
        } else {
            return ['ok' => false, 'error' => t('docs_tochka.err.action')];
        }
        if ($documentId === '' || $customerCode === '') {
            return ['ok' => false, 'error' => t('docs_tochka.err.no_pdf')];
        }
        $auth = self::resolveAuth();
        if (!$auth['ok']) {
            return $auth + ['setup' => true];
        }
        $res = DocsTochkaInvoiceClient::file((string)$auth['token'], $customerCode, $documentId, $kind !== 'invoice');
        if (!$res['ok']) {
            return self::apiFailure($res);
        }
        if (strncmp($res['raw'], '%PDF', 4) !== 0) {
            return ['ok' => false, 'error' => t('docs_tochka.err.pdf_invalid')];
        }
        return ['ok' => true, 'pdf' => $res['raw'], 'filename' => 'tochka-' . $kind . '-' . $instanceId . '.pdf'];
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
            return $auth + ['setup' => true];
        }
        $customerCode = self::linkCustomer($link);
        if ($customerCode === '') {
            return ['ok' => false, 'error' => t('docs_tochka.err.config'), 'setup' => true];
        }
        $res = DocsTochkaInvoiceClient::paymentStatus($auth['token'], $customerCode, (string)$link['document_id']);
        if (!$res['ok']) {
            $fail = self::apiFailure($res);
            DocsTochkaInvoicesRepository::upsert([
                'id_instance' => $instanceId,
                'last_error' => $fail['error'],
            ]);
            return $fail;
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
            'meta' => ['payment' => $res['data'], 'customer_code' => $customerCode],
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
        $conn = DocsTochkaSetup::connection();
        $connectionId = (int)($conn['id'] ?? 0);
        if ($connectionId < 1) {
            return ['ok' => false, 'error' => t('docs_tochka.err.connection')];
        }
        try {
            $token = BankOAuth::accessToken($connectionId);
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'connection_id' => $connectionId];
        }
        return ['ok' => true, 'token' => $token, 'connection_id' => $connectionId];
    }

    /** @param array<string,mixed> $link */
    private static function linkCustomer(array $link): string
    {
        $meta = json_decode((string)($link['meta_json'] ?? ''), true);
        $code = is_array($meta) ? trim((string)($meta['customer_code'] ?? '')) : '';
        return $code !== '' ? $code : DocsTochkaConfig::customerCode();
    }

    /**
     * @param array{ok:bool,http:int,data:mixed,raw:string,error:string} $res
     * @return array{ok:bool,error:string,setup?:bool}
     */
    private static function apiFailure(array $res, string $prefix = 'docs_tochka.err.api'): array
    {
        if ($res['http'] === 403) {
            DocsTochkaSetup::rememberPermission('missing');
            return ['ok' => false, 'error' => t('docs_tochka.err.forbidden'), 'setup' => true];
        }
        $detail = $res['error'] !== '' ? $res['error'] : mb_substr($res['raw'], 0, 240);
        return ['ok' => false, 'error' => t($prefix) . ': ' . $detail];
    }

    /** @param array<string,mixed> $res */
    public static function finish(int $instanceId, array $res, string $okMessage): void
    {
        if (!empty($res['ok'])) {
            $_SESSION['docs_tochka_card'] = ['id' => $instanceId, 'ok' => true, 'message' => $okMessage];
            redirect('/documents/' . $instanceId . '/edit');
        }
        $error = (string)($res['error'] ?? t('docs_tochka.err.api'));
        if (!empty($res['setup']) && Auth::can('docs_tochka.view')) {
            flash_set('error', $error);
            redirect('/docs-tochka/status');
        }
        $_SESSION['docs_tochka_card'] = ['id' => $instanceId, 'ok' => false, 'message' => $error];
        redirect('/documents/' . $instanceId . '/edit');
    }

    /** @return array{id:int,ok:bool,message:string}|null */
    public static function takeCardMessage(int $instanceId): ?array
    {
        $msg = $_SESSION['docs_tochka_card'] ?? null;
        if (!is_array($msg) || (int)($msg['id'] ?? 0) !== $instanceId) {
            return null;
        }
        unset($_SESSION['docs_tochka_card']);
        return $msg;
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
