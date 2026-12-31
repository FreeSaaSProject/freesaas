#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Group assistant reads a Max photo or PDF the same way the staff bot finds one.
 * No network and no files are stored.
 */
require_once dirname(__DIR__) . '/app/bootstrap.php';

if (!ModuleManager::isEnabled('assistant_groups') || !class_exists('AssistantGroupsBotHandler', false)) {
    echo "SKIP assistant_groups disabled\n";
    exit(0);
}

$failed = 0;
$ok = static function (bool $c, string $m) use (&$failed): void {
    echo ($c ? 'OK   ' : 'FAIL ') . $m . "\n";
    $failed += $c ? 0 : 1;
};

$msg = ['body' => ['text' => '@bot заприходуй', 'attachments' => [
    ['type' => 'image', 'payload' => ['url' => 'https://example.test/a.jpg']],
    ['type' => 'file', 'filename' => 'invoice.pdf', 'payload' => ['url' => 'https://example.test/a.pdf']],
]]];
$staff = ['platform' => 'max', 'raw' => $msg];
$group = ['platform' => 'max', 'raw' => ['update_type' => 'message_created', 'message' => $msg]];
$refs = static fn(array $payload): string => implode(',', array_column(
    AssistantBotFiles::found(['platform' => 'max', 'raw' => AssistantGroupsBotHandler::messageRaw($payload)]),
    'ref'
));
$ok($refs($staff) === 'https://example.test/a.jpg,https://example.test/a.pdf', 'staff webhook raw is the Max message');
$ok($refs($group) === 'https://example.test/a.jpg,https://example.test/a.pdf', 'dedicated group webhook raw is the update');
$ok($refs(['raw' => ['body' => ['text' => 'hi']]]) === '', 'a text without attachments is not a file');
$src = (string)file_get_contents(dirname(__DIR__) . '/modules/assistant_groups/lib/AssistantGroupsBotHandler.php');
$ok(str_contains($src, 'explainNotAllowed') && str_contains($src, 'assistant_groups.bot.not_allowed'),
    'a mention in a group outside the allowlist gets the reason');

if (class_exists('MemFileReader', false) && class_exists('MediaImage', false) && function_exists('imagecreatetruecolor')) {
    $path = (string)tempnam(sys_get_temp_dir(), 'agfile');
    $im = imagecreatetruecolor(8, 8);
    imagejpeg($im, $path);
    $shown = MemFileReader::shown([
        ['path' => $path, 'name' => 'invoice.jpg', 'image' => true, 'pages' => []],
    ], 'заприходуй');
    @unlink($path);
    $types = array_column($shown, 'type');
    $ok(in_array('image_url', $types, true) && str_contains((string)($shown[array_key_last($shown)]['text'] ?? ''), 'заприходуй'),
        'a group turn gets the picture and the task');
} else {
    echo "SKIP picture reader is not loaded\n";
}

exit($failed > 0 ? 1 : 0);
