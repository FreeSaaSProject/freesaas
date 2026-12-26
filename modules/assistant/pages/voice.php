<?php
declare(strict_types=1);

if (!AssistantVoice::enabled()) {
    AgentHttp::error(t('assistant.voice.err.off'), 404);
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        AgentHttp::emit(['ok' => true, 'job' => AssistantVoice::upload(is_array($_FILES['audio'] ?? null) ? $_FILES['audio'] : [])]);
    } catch (InvalidArgumentException $e) {
        AgentHttp::error($e->getMessage());
    }
    return;
}
$status = AssistantVoice::status((string)($_GET['job'] ?? ''));
if ($status === null) {
    AgentHttp::error(t('assistant.chats.err.not_found'), 404);
}
AgentHttp::emit(['ok' => true] + $status);
