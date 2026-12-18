<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    AgentHttp::error('Method not allowed', 405);
    return;
}

$ownerTable = trim((string)($_POST['owner_table'] ?? MediaOwners::LIBRARY));
$ownerId = (int)($_POST['owner_id'] ?? 0);
$kind = trim((string)($_POST['kind'] ?? ''));
$visibility = trim((string)($_POST['visibility'] ?? ''));
$file = $_FILES['file'] ?? null;
$b64 = (string)($_POST['content_base64'] ?? '');
$filename = trim((string)($_POST['filename'] ?? 'upload.jpg'));

if ($kind === '') {
    $kinds = MediaOwners::kindsFor(MediaOwners::normalizeTable($ownerTable));
    $kind = $kinds[0] ?? 'other';
}

$opts = [];
if ($visibility !== '') {
    $opts['visibility'] = $visibility;
}
$decodeField = static function (mixed $val): mixed {
    if (!is_string($val)) {
        return $val;
    }
    $trim = trim($val);
    if ($trim !== '' && ($trim[0] === '{' || $trim[0] === '[')) {
        $json = json_decode($trim, true);
        if (is_array($json)) {
            return $json;
        }
    }

    return $val;
};
if (isset($_POST['alt'])) {
    $opts['alt'] = $decodeField($_POST['alt']);
}
if (isset($_POST['caption'])) {
    $opts['caption'] = $decodeField($_POST['caption']);
}

try {
    if (!function_exists('imagecreatefromjpeg')) {
        throw new RuntimeException(t('media.err.gd_required'));
    }
    if (is_array($file) && (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $row = MediaUpload::fromUpload($ownerTable, $ownerId, $kind, $file, $opts);
    } elseif ($b64 !== '') {
        $row = MediaUpload::fromBase64($ownerTable, $ownerId, $kind, $b64, $filename, $opts);
    } else {
        throw new InvalidArgumentException(t('media.err.upload_empty'));
    }
    if ($wantsJson || !empty($_POST['ajax'])) {
        AgentHttp::emit([
            'ok' => true,
            'item' => $row,
            'public_url' => $row['public_url'] ?? null,
            'thumb_url' => $row['thumb_url'] ?? null,
            'message' => t('media.flash.uploaded'),
        ]);
        return;
    }
    $ret = trim((string)($_POST['ret'] ?? ''));
    if ($ret !== '' && strpos($ret, '/') === 0) {
        redirect($ret);
        return;
    }
    redirect('/media?owner_table=' . rawurlencode($ownerTable) . '&owner_id=' . $ownerId);
} catch (Throwable $e) {
    if ($wantsJson || !empty($_POST['ajax'])) {
        AgentHttp::error($e->getMessage(), 400);
        return;
    }
    http_response_code(400);
    echo $e->getMessage();
}
