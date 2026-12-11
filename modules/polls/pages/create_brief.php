<?php
declare(strict_types=1);

/**
 * POST /polls/create-brief — one call for a ready questionnaire:
 * root poll + questions + options (atomic), then optionally one personal public invite
 * (CRM deal contact via CrmPolls, or a standalone link via PollPublic).
 *
 * JSON only (agents / assistant). The poll is saved before the invite step, so an invite
 * failure returns ok=false together with poll_id.
 */

// Form/bag fields plus a raw JSON body. Not agent_api_json_body(): it caches the first body per request.
$in = $_POST;
$rawJson = json_decode(request_raw_body(), true);
if (is_array($rawJson)) {
    $in = array_merge($rawJson, $_POST);
}

$questions = $in['questions'] ?? [];
if (is_string($questions) && trim($questions) !== '') {
    $decoded = json_decode($questions, true);
    $questions = is_array($decoded) ? $decoded : [];
}
$dealId = (int)($in['send_to_deal_id'] ?? 0);
$createInvite = PollsRepository::truthy($in['create_invite'] ?? false);
$clientId = (int)($in['client_id'] ?? 0);
$inviteText = (string)($in['invite_text'] ?? '');
$expireDays = max(1, min(365, (int)($in['expire_days'] ?? 14)));

$inviteOut = static function (int $inviteId): array {
    $inv = PollInvitesRepository::find($inviteId) ?? [];
    $code = (string)($inv['code'] ?? '');
    return [
        'invite_id' => $inviteId,
        'code' => $code,
        'url' => strlen($code) >= PollPublic::MIN_PUBLIC_CODE_LEN ? PollPublic::url($code) : '',
    ];
};

try {
    if ($dealId > 0 && $createInvite) {
        throw new InvalidArgumentException(t('polls.err.brief_invite_mode'));
    }

    // Check everything the invite step needs before the poll is written.
    $deal = null;
    if ($dealId > 0 || $createInvite) {
        if (!ModuleManager::isEnabled('poll_invites') || !class_exists('PollPublic', false)) {
            throw new RuntimeException(t('polls.err.invites_unavailable'));
        }
        if (!Auth::can('poll_invites.edit')) {
            throw new RuntimeException(t('core.common.forbidden'));
        }
    }
    if ($dealId > 0) {
        if (!ModuleManager::isEnabled('crm') || !class_exists('CrmPolls', false)) {
            throw new RuntimeException(t('crm.err.polls_unavailable'));
        }
        if (!Auth::can('crm.edit')) {
            throw new RuntimeException(t('core.common.forbidden'));
        }
        $deal = CrmDealsRepository::find($dealId);
        if ($deal === null) {
            throw new InvalidArgumentException(t('polls.err.deal_not_found', ['id' => $dealId]));
        }
    }

    $brief = PollsRepository::createWithQuestions([
        'name' => (string)($in['name'] ?? ''),
        'descr_site' => (string)($in['descr_site'] ?? ''),
        'descr_admin' => (string)($in['descr_admin'] ?? ''),
        'enabled' => $in['enabled'] ?? true,
        'questions' => is_array($questions) ? $questions : [],
    ]);
    $pollId = (int)$brief['poll_id'];
    $out = [
        'ok' => true,
        'poll_id' => $pollId,
        'question_ids' => $brief['question_ids'],
        'answer_ids' => $brief['answer_ids'],
    ];

    try {
        if ($deal !== null) {
            $sent = CrmPolls::send($deal, [
                'poll_id' => $pollId,
                'client_id' => $clientId,
                'text' => $inviteText,
                'expire_days' => $expireDays,
            ]);
            $out += $inviteOut((int)$sent['invite_id']);
        } elseif ($createInvite) {
            $inviteId = PollPublic::create([
                'poll_id' => $pollId,
                'client_id' => $clientId,
                'text' => $inviteText,
                'expire_days' => $expireDays,
            ]);
            $out += $inviteOut($inviteId);
        }
    } catch (Throwable $e) {
        AgentHttp::rethrowIfCapture($e);
        AgentHttp::error($e->getMessage(), 400, ['poll_id' => $pollId]);
    }

    AgentHttp::emit($out);
} catch (Throwable $e) {
    AgentHttp::rethrowIfCapture($e);
    AgentHttp::error($e->getMessage(), 400);
}
