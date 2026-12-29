<?php
declare(strict_types=1);

/**
 * Turns one webhook payload into client + lead deal (CRM) and records the outcome in the journal.
 * Runs without a staff session (public hook), so it never goes through Auth-gated resolvers.
 */
final class IntakeProcessor
{
    private const FIELD_ALIASES = [
        'name' => ['name', 'full_name', 'fio', 'client_name', 'contact_name', 'username'],
        'phone' => ['phone', 'tel', 'telephone', 'mobile', 'phone_number'],
        'email' => ['email', 'mail', 'e-mail', 'email_address'],
        'title' => ['title', 'subject', 'form_name', 'deal_title'],
        'comment' => ['comment', 'message', 'text', 'notes', 'description', 'question'],
        'amount' => ['amount', 'price', 'sum', 'total'],
        'company' => ['company', 'company_name', 'organization'],
        'source' => ['source'],
        'page' => ['page', 'page_url', 'url', 'referer', 'referrer'],
    ];

    /**
     * @param array<string,mixed> $payload
     * @param array<string,mixed> $query URL query (utm_* may arrive there)
     * @return array<string,mixed>
     */
    public static function normalize(array $payload, array $query = []): array
    {
        $pick = static function (string $field) use ($payload): string {
            foreach (self::FIELD_ALIASES[$field] as $key) {
                if (isset($payload[$key]) && is_scalar($payload[$key])) {
                    $v = trim((string)$payload[$key]);
                    if ($v !== '') {
                        return $v;
                    }
                }
            }

            return '';
        };
        $name = $pick('name');
        if ($name === '') {
            $name = trim(implode(' ', array_filter([
                trim((string)($payload['first_name'] ?? '')),
                trim((string)($payload['last_name'] ?? '')),
            ], static fn (string $p): bool => $p !== '')));
        }
        $nested = is_array($payload['utm'] ?? null) ? $payload['utm'] : [];
        $utm = [];
        foreach (['source', 'medium', 'campaign', 'term', 'content'] as $k) {
            $v = $payload['utm_' . $k] ?? $nested[$k] ?? $nested['utm_' . $k] ?? $query['utm_' . $k] ?? '';
            $utm[$k] = is_scalar($v) ? trim((string)$v) : '';
        }

        return [
            'name' => mb_substr($name, 0, 255),
            'phone' => mb_substr($pick('phone'), 0, 64),
            'email' => mb_substr($pick('email'), 0, 128),
            'title' => mb_substr($pick('title'), 0, 255),
            'comment' => mb_substr($pick('comment'), 0, 5000),
            'amount' => (float)str_replace([' ', ','], ['', '.'], $pick('amount')),
            'company' => mb_substr($pick('company'), 0, 255),
            'source' => mb_substr($pick('source'), 0, 64),
            'page' => mb_substr($pick('page'), 0, 500),
            'utm' => $utm,
        ];
    }

    /** Lead pipeline; without an enabled one — the first enabled pipeline, so that a request is not lost. */
    private static function pipelineId(): int
    {
        $id = CrmPipelinesRepository::leadsPipelineId();
        if ($id > 0) {
            return $id;
        }
        foreach (CrmPipelinesRepository::listPipelines(true) as $p) {
            if ((int)($p['id'] ?? 0) > 0) {
                return (int)$p['id'];
            }
        }

        return 0;
    }

    /**
     * @param array<string,mixed> $source base_intake_sources row
     * @param array<string,mixed> $payload raw decoded payload (journaled as received)
     * @param array<string,mixed> $query
     * @return array{ok:bool,status:int,request_id:int,deal_id:int,client_id:int,error:string}
     */
    public static function accept(array $source, array $payload, array $query = []): array
    {
        $sourceId = (int)$source['id'];
        $requestId = IntakeRequestsRepository::create($sourceId, $payload);
        $clientId = 0;
        try {
            if (!class_exists('CrmDealsRepository', false) || !CrmDealsRepository::tableReady()) {
                throw new RuntimeException(t('intake.err.crm_missing'));
            }
            $in = self::normalize($payload, $query);
            $tel = $in['phone'] !== '' ? CrmContactResolver::normalizePhone($in['phone']) : '';
            if ($tel !== '' && strlen($tel) < 10) {
                $tel = '';
            }
            if ($tel === '' && $in['email'] === '') {
                throw new InvalidArgumentException(t('intake.err.contact_required'));
            }
            $clientId = self::findOrCreateClient($in, $tel);

            $pipelineId = self::pipelineId();
            if ($pipelineId < 1) {
                throw new RuntimeException(t('intake.err.no_lead_pipeline'));
            }
            $stageId = CrmPipelinesRepository::stageIdByCode($pipelineId, 'NEW');
            if ($stageId < 1) {
                $stageId = CrmPipelinesRepository::firstStageId($pipelineId);
            }

            $companyId = 0;
            if ($in['company'] !== '') {
                $found = CrmCompaniesRepository::findByName($in['company']);
                $companyId = $found !== null
                    ? (int)$found['id']
                    : CrmCompaniesRepository::create(['name' => $in['company'], 'enabled' => 1]);
                CrmCompaniesRepository::addContact($companyId, $clientId, '');
            }

            $who = $in['name'] !== '' ? $in['name'] : ($tel !== '' ? $tel : $in['email']);
            $dealId = CrmDealsRepository::create([
                'title' => $in['title'] !== '' ? $in['title'] : t('intake.deal.title', ['who' => $who]),
                'pipeline_id' => $pipelineId,
                'stage_id' => $stageId,
                'company_id' => $companyId,
                'amount' => $in['amount'],
                'currency' => 'RUB',
                'source' => $in['source'] !== '' ? $in['source'] : mb_substr('intake:' . (string)$source['code'], 0, 64),
                'utm_source' => mb_substr($in['utm']['source'], 0, 64),
                'utm_medium' => mb_substr($in['utm']['medium'], 0, 64),
                'utm_campaign' => mb_substr($in['utm']['campaign'], 0, 128),
                'responsible_user_id' => 0,
                'notes' => self::notes($in),
            ], [$clientId], $clientId);

            IntakeRequestsRepository::markAccepted($requestId, $dealId, $clientId);
            EventBus::emit('intake.request.accepted', [
                'request_id' => $requestId,
                'source_id' => $sourceId,
                'source_code' => (string)$source['code'],
                'deal_id' => $dealId,
                'client_id' => $clientId,
                'company_id' => $companyId,
                'utm' => $in['utm'],
                'payload' => $payload,
            ]);

            return ['ok' => true, 'status' => 200, 'request_id' => $requestId, 'deal_id' => $dealId, 'client_id' => $clientId, 'error' => ''];
        } catch (InvalidArgumentException $e) {
            IntakeRequestsRepository::markError($requestId, $e->getMessage(), $clientId);

            return ['ok' => false, 'status' => 422, 'request_id' => $requestId, 'deal_id' => 0, 'client_id' => $clientId, 'error' => $e->getMessage()];
        } catch (Throwable $e) {
            IntakeRequestsRepository::markError($requestId, $e->getMessage(), $clientId);

            return ['ok' => false, 'status' => 500, 'request_id' => $requestId, 'deal_id' => 0, 'client_id' => $clientId, 'error' => 'internal_error'];
        }
    }

    /** @param array<string,mixed> $in */
    private static function findOrCreateClient(array $in, string $tel): int
    {
        if ($tel !== '') {
            $row = ClientsRepository::findByPhoneDigits($tel);
            if ($row !== null) {
                return (int)$row['id'];
            }
        }
        if ($in['email'] !== '') {
            $st = Database::pdo()->prepare('SELECT id FROM base_clients WHERE LOWER(mail) = LOWER(?) ORDER BY id LIMIT 1');
            $st->execute([$in['email']]);
            $id = (int)($st->fetchColumn() ?: 0);
            if ($id > 0) {
                return $id;
            }
        }
        // Public input: new contacts start unverified until staff confirm them.
        $data = ClientsRepository::dataFromPost([
            'name' => $in['name'],
            'tel' => $tel,
            'mail' => $in['email'],
            'enabled' => '1',
            'trust_tier' => ClientsRepository::TRUST_UNVERIFIED,
        ]);

        return ClientsRepository::create($data);
    }

    /** @param array<string,mixed> $in */
    private static function notes(array $in): string
    {
        $lines = [];
        if ($in['comment'] !== '') {
            $lines[] = $in['comment'];
        }
        if ($in['page'] !== '') {
            $lines[] = t('intake.note.page') . ': ' . $in['page'];
        }
        foreach (['term', 'content'] as $k) {
            if ($in['utm'][$k] !== '') {
                $lines[] = 'utm_' . $k . ': ' . $in['utm'][$k];
            }
        }

        return implode("\n", $lines);
    }
}
