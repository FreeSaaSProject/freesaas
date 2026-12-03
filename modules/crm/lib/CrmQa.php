<?php
declare(strict_types=1);

/**
 * QA sandbox dry-run for CRM writes (ai_employees). No base_crm_* mutations.
 */
final class CrmQa
{
    public static function active(): bool
    {
        return class_exists(AiEmpQaContext::class, false) && AiEmpQaContext::blocksSideEffects();
    }

    /**
     * Build + record a dry-run payload and throw so page handlers can emit JSON without DB writes.
     *
     * @param array<string,mixed> $extra
     * @throws CrmQaDryRunException
     */
    public static function refuseWrite(string $kind, array $extra = []): void
    {
        if (!self::active()) {
            return;
        }
        $payload = array_merge([
            'ok' => true,
            'dry_run' => true,
            'qa' => true,
            'id' => 0,
            'message' => 'qa_crm_simulated',
            'kind' => $kind,
        ], $extra);
        if (class_exists(AiEmpQaContext::class, false)) {
            AiEmpQaContext::noteBlocked($kind);
            $due = (int)($extra['next_action_at'] ?? 0);
            $deferredId = '';
            if ($due > 0) {
                $deferredId = AiEmpQaContext::noteDeferred([
                    'kind' => 'crm_next_action',
                    'due_at' => $due,
                    'summary' => (string)($extra['summary'] ?? $extra['subject'] ?? $kind),
                    'payload' => [
                        'deal_id' => (int)($extra['deal_id'] ?? 0),
                        'company_id' => (int)($extra['company_id'] ?? 0),
                        'client_id' => (int)($extra['client_id'] ?? 0),
                    ],
                    'idempotency_key' => trim((string)($extra['idempotency_key'] ?? '')),
                ]);
                if ($deferredId !== '') {
                    $payload['deferred_id'] = $deferredId;
                }
            }
            AiEmpQaContext::noteDryRun($kind, $payload, [
                'kind' => $kind,
                'deal_id' => (int)($extra['deal_id'] ?? 0),
                'company_id' => (int)($extra['company_id'] ?? 0),
                'client_id' => (int)($extra['client_id'] ?? 0),
                'next_action_at' => $due,
            ]);
        }
        throw new CrmQaDryRunException($payload);
    }
}

/** Carries the JSON body agents should see for a simulated CRM write. */
final class CrmQaDryRunException extends RuntimeException
{
    /** @var array<string,mixed> */
    public array $payload;

    /** @param array<string,mixed> $payload */
    public function __construct(array $payload)
    {
        $this->payload = $payload;
        parent::__construct((string)($payload['message'] ?? 'qa_crm_simulated'));
    }
}
