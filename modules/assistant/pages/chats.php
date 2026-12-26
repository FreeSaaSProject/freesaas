<?php
declare(strict_types=1);

if (!AssistantChats::enabled()) {
    AgentHttp::error(t('assistant.chats.off'), 404);
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    AgentHttp::emit(['ok' => true, 'items' => AssistantChats::search((string)($_GET['q'] ?? ''))]);
}

$in = json_decode(request_raw_body(), true);
$in = is_array($in) ? $in : $_POST;
$store = AssistantChats::store();
$id = (int)($in['id'] ?? 0);
$out = [];

try {
    switch ((string)($in['op'] ?? '')) {
        case 'chat.update':
            $patch = array_intersect_key($in, array_flip(['title', 'project_id', 'archived', 'pinned', 'egress_allowed', 'profile']));
            foreach (['archived', 'pinned', 'egress_allowed'] as $k) {
                if (isset($patch[$k])) {
                    $patch[$k] = (bool)$patch[$k];
                }
            }
            $store->updateChat($id, $patch);
            $href = AssistantChats::url($id);
            break;
        case 'chat.version':
            $store->switchBranch($id, (int)($in['message_id'] ?? 0));
            $href = AssistantChats::url($id);
            $out['history'] = AssistantChats::uiHistory($id);
            break;
        case 'settings.save':
            AssistantChats::setEgressAll((bool)($in['egress_all'] ?? false));
            $href = '/assistant';
            break;
        case 'chat.delete':
            $store->deleteChat($id);
            $href = '/assistant';
            break;
        case 'project.save':
            $old = $id > 0 ? $store->project($id) : null;
            $id = $store->saveProject(
                $id,
                (string)($in['name'] ?? $old['name'] ?? ''),
                (string)($in['instructions'] ?? $old['instructions'] ?? ''),
                (bool)($in['isolated'] ?? $old['isolated'] ?? false)
            );
            $href = '/assistant?project=' . $id;
            $out['id'] = $id;
            break;
        case 'project.delete':
            $store->deleteProject($id);
            $href = '/assistant';
            break;
        default:
            throw new InvalidArgumentException('Unknown op');
    }
} catch (InvalidArgumentException $e) {
    AgentHttp::error($e->getMessage());
}
AgentHttp::emit(['ok' => true, 'href' => $href] + $out);
