<?php
declare(strict_types=1);

$id = (int)Router::param('id');
$wantsJson = AgentHttp::wantsJson();
$row = ClientsRepository::find($id);
if ($row === null) {
    if ($wantsJson) {
        AgentHttp::error(t('clients.err.not_found', ['id' => $id]), 404);
    }
    flash(t('clients.err.not_found', ['id' => $id]), 'error');
    redirect('/clients');
}
if (!ClientsRepository::canAccessClient($id)) {
    if ($wantsJson) {
        AgentHttp::error(t('clients.err.forbidden_day'), 403);
    }
    flash(t('clients.err.forbidden_day'), 'error');
    redirect('/clients');
}

$in = class_exists('AgentOps', false) ? AgentOps::requestInput() : $_POST;
if (!$wantsJson && class_exists('Csrf', false) && !Csrf::verify()) {
    Csrf::deny('csrf');
}
$email = (string)($in['email'] ?? $in['mail'] ?? '');

$res = ClientEmailVerification::send($id, $email);
if (empty($res['ok'])) {
    if ($wantsJson) {
        AgentHttp::error((string)($res['error'] ?? t('clients.verify.err.email')), 400);
    }
    flash((string)($res['error'] ?? t('clients.verify.err.email')), 'error');
    redirect('/clients/' . $id);
}

// Tip the linked messenger chat when possible.
if (class_exists('BotSend', false) && class_exists('ClientMessengerHandoff', false)) {
    try {
        BotSend::enqueue([
            'audience' => 'client',
            'client_id' => $id,
            'purpose' => ClientMessengerHandoff::PURPOSE,
            'text' => t('bots.messenger.verify_sent', [
                'email' => (string)($res['email'] ?? $email),
            ]),
            'name' => 'verify_email_hint',
        ]);
    } catch (Throwable $e) {
        // non-fatal
    }
}

if ($wantsJson) {
    AgentHttp::emit([
        'ok' => true,
        'client_id' => $id,
        'verification_id' => (int)($res['verification_id'] ?? 0),
        'email' => (string)($res['email'] ?? ''),
        'domain' => (string)($res['domain'] ?? ''),
        'expires_at' => (int)($res['expires_at'] ?? 0),
        'message' => t('clients.verify.sent'),
    ]);
    return;
}

flash(t('clients.verify.sent'), 'ok');
redirect('/clients/' . $id);
