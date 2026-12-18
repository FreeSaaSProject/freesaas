<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    AgentHttp::error('Method not allowed', 405);
    return;
}

$id = (int)(Router::param('id') ?: ($_POST['id'] ?? 0));
$row = MediaAttachmentsRepository::find($id);
if ($row === null) {
    AgentHttp::error(t('media.err.not_found'), 404);
    return;
}
if (!MediaAcl::canUploadOwner((string)$row['owner_table'], (int)$row['owner_id'])) {
    AgentHttp::error(t('media.err.forbidden'), 403);
    return;
}

$in = $_POST;
if ($wantsJson) {
    $raw = file_get_contents('php://input');
    if (is_string($raw) && $raw !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $in = $decoded + $in;
        }
    }
}

$patch = [];
foreach (['alt', 'caption'] as $field) {
    if (!array_key_exists($field, $in)) {
        continue;
    }
    $val = $in[$field];
    if (is_string($val)) {
        $trim = trim($val);
        if ($trim !== '' && ($trim[0] === '{' || $trim[0] === '[')) {
            $json = json_decode($trim, true);
            $val = is_array($json) ? $json : $val;
        }
    }
    $patch[$field] = $val;
}

$updated = MediaAttachmentsRepository::updateMeta($id, $patch);
if ($updated === null) {
    AgentHttp::error(t('media.err.not_found'), 404);
    return;
}

AgentHttp::emit(['ok' => true, 'item' => $updated]);
