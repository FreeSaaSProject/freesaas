<?php
declare(strict_types=1);

/**
 * Telegram + Max HTTP transport (oper-compatible behaviour, class API).
 */
final class BotClient
{
    public const TG_API = 'https://api.telegram.org';
    public const MAX_API = 'https://platform-api2.max.ru';
    public const MESSAGE_MAX = 4000;
    /** Telegram caption limit for sendPhoto / sendMediaGroup / sendVideo. */
    public const CAPTION_MAX = 1024;
    /** Telegram album size cap used by sendWithImages. */
    public const ALBUM_MAX = 10;

    /** @var bool When true, sendMessage acts as sendUiMessage (webhook inbound session). */
    private static bool $uiActive = false;
    private static string $uiAudience = '';
    private static ?string $uiMessageId = null;

    /**
     * Scope webhook handling: any sendMessage from plugins (even old code) replaces prior UI.
     * Drain / voice workers must not call this — they keep history.
     */
    public static function beginUiSession(string $audience, ?string $messageId = null): void
    {
        self::$uiActive = true;
        self::$uiAudience = trim($audience);
        $mid = $messageId !== null ? trim($messageId) : '';
        self::$uiMessageId = ($mid !== '' && $mid !== '0') ? $mid : null;
    }

    public static function endUiSession(): void
    {
        self::$uiActive = false;
        self::$uiAudience = '';
        self::$uiMessageId = null;
    }

    private static function takeSessionMessageId(): ?string
    {
        $mid = self::$uiMessageId;
        self::$uiMessageId = null;
        return $mid;
    }

    /**
     * @param array<string,mixed>|null $replyMarkup Telegram-style inline_keyboard
     * @param string $parseMode Telegram parse_mode (HTML|Markdown|MarkdownV2) or empty
     * @return array{ok:bool,data:?array,error:string}
     */
    public static function sendMessage(
        string $platform,
        string $token,
        string $chatId,
        string $text,
        ?array $replyMarkup = null,
        string $parseMode = ''
    ): array {
        $platform = strtolower(trim($platform));
        $token = trim($token);
        $chatId = trim($chatId);
        if ($token === '' || $chatId === '') {
            return ['ok' => false, 'data' => null, 'error' => 'missing token or chat id'];
        }
        if (self::$uiActive) {
            return self::sendUiMessage(
                $platform,
                $token,
                $chatId,
                $text,
                $replyMarkup,
                $parseMode,
                self::takeSessionMessageId(),
                self::$uiAudience
            );
        }
        return self::sendKeepMessage($platform, $token, $chatId, $text, $replyMarkup, $parseMode);
    }

    /**
     * Durable chat message: never goes through ephemeral replace (even inside UI session).
     * Use for LLM answers / transcripts that must stay in history.
     *
     * @param array<string,mixed>|null $replyMarkup
     * @return array{ok:bool,data:?array,error:string}
     */
    public static function sendKeepMessage(
        string $platform,
        string $token,
        string $chatId,
        string $text,
        ?array $replyMarkup = null,
        string $parseMode = ''
    ): array {
        $platform = strtolower(trim($platform));
        $token = trim($token);
        $chatId = trim($chatId);
        if ($token === '' || $chatId === '') {
            return ['ok' => false, 'data' => null, 'error' => 'missing token or chat id'];
        }
        if ($platform === 'max') {
            return self::maxSendMessage($token, $chatId, $text, $replyMarkup, self::maxUsesChatId($chatId));
        }
        return self::tgSendMessage($token, $chatId, $text, $replyMarkup, $parseMode);
    }

    /**
     * Photos first (Telegram sendPhoto / sendMediaGroup, Max upload + attachments), then the text message
     * with the buttons (its result is returned, so the platform message id belongs to the text).
     * Photo failure is reported only when the text could not be sent either.
     *
     * When $attachCaption is true and $text fits Telegram caption limits, the text is put on the
     * first photo / media-group item with parse_mode (no separate follow-up message). Max ignores
     * $attachCaption and always sends images then text.
     *
     * @param array<string,mixed>|null $replyMarkup
     * @param list<string> $images absolute file paths
     * @return array{ok:bool,data:?array,error:string}
     */
    public static function sendWithImages(
        string $platform,
        string $token,
        string $chatId,
        string $text,
        ?array $replyMarkup,
        array $images,
        string $parseMode = '',
        bool $attachCaption = false
    ): array {
        if ($images === []) {
            return self::sendMessage($platform, $token, $chatId, $text, $replyMarkup, $parseMode);
        }
        $platform = strtolower(trim($platform));
        $images = array_slice(array_values($images), 0, self::ALBUM_MAX);
        $photoErr = '';
        $caption = '';
        $captionMode = '';
        if ($platform === 'telegram') {
            $caption = self::telegramCaption($text, $replyMarkup, $attachCaption);
            $captionMode = $caption !== '' ? $parseMode : '';
        }
        if ($platform === 'max') {
            $res = self::maxSendImages(trim($token), trim($chatId), $images);
        } else {
            $res = self::tgSendImages(trim($token), trim($chatId), $images, $caption, $captionMode);
        }
        if (!$res['ok']) {
            $photoErr = $res['error'];
        }
        if ($caption !== '') {
            // Caption already carries the formatted text on the photo / album.
            if (!$res['ok'] && $photoErr !== '') {
                return ['ok' => false, 'data' => $res['data'] ?? null, 'error' => $photoErr];
            }

            return $res;
        }
        $out = self::sendMessage($platform, $token, $chatId, $text, $replyMarkup, $parseMode);
        if (!$out['ok'] && $photoErr !== '') {
            $out['error'] = $out['error'] . ' (photos: ' . $photoErr . ')';
        }

        return $out;
    }

    /**
     * Caption the text would travel as on the first photo / album item: the whole text when
     * $attachCaption is set, there are no buttons and it fits CAPTION_MAX; otherwise '' (sent as a message).
     * Single source of truth for sendWithImages and planTelegram().
     *
     * @param array<string,mixed>|null $replyMarkup
     */
    public static function telegramCaption(string $text, ?array $replyMarkup, bool $attachCaption): string
    {
        if ($attachCaption && $replyMarkup === null && $text !== '' && mb_strlen($text) <= self::CAPTION_MAX) {
            return $text;
        }

        return '';
    }

    /**
     * Pure plan (no network) of how Telegram would receive $text with optional images / video — the
     * same rules sendWithImages / sendTelegramVideo / sendMessage apply (caption limit, album cap,
     * message chunking). Used by previews so they cannot drift from the real send.
     *
     * @param array<string,mixed>|null $replyMarkup
     * @return array{steps:list<array<string,mixed>>,text_length:int,caption_limit:int,message_limit:int,images_dropped:int}
     */
    public static function planTelegram(
        string $text,
        int $imageCount,
        string $parseMode = '',
        bool $attachCaption = false,
        ?array $replyMarkup = null,
        bool $video = false
    ): array {
        $len = mb_strlen($text);
        $steps = [];
        $dropped = 0;
        if ($video) {
            // sendTelegramVideo: caption is cut to CAPTION_MAX, no follow-up message.
            $steps[] = [
                'type' => 'video',
                'count' => 1,
                'text' => mb_substr($text, 0, self::CAPTION_MAX),
                'parse_mode' => $parseMode,
                'caption' => true,
                'truncated' => $len > self::CAPTION_MAX,
            ];
        } elseif ($imageCount > 0) {
            $n = min($imageCount, self::ALBUM_MAX);
            $dropped = $imageCount - $n;
            $caption = self::telegramCaption($text, $replyMarkup, $attachCaption);
            $steps[] = [
                'type' => $n === 1 ? 'photo' : 'album',
                'count' => $n,
                'text' => $caption,
                'parse_mode' => $caption !== '' ? $parseMode : '',
                'caption' => $caption !== '',
                'truncated' => false,
            ];
            if ($caption === '' && $text !== '') {
                foreach (self::chunkText($text) as $chunk) {
                    $steps[] = ['type' => 'message', 'count' => 1, 'text' => $chunk, 'parse_mode' => $parseMode, 'caption' => false, 'truncated' => false];
                }
            }
        } elseif ($text !== '') {
            foreach (self::chunkText($text) as $chunk) {
                $steps[] = ['type' => 'message', 'count' => 1, 'text' => $chunk, 'parse_mode' => $parseMode, 'caption' => false, 'truncated' => false];
            }
        }

        return [
            'steps' => $steps,
            'text_length' => $len,
            'caption_limit' => self::CAPTION_MAX,
            'message_limit' => self::MESSAGE_MAX,
            'images_dropped' => $dropped,
        ];
    }

    /**
     * @param list<string> $images
     * @return array{ok:bool,data:?array,error:string}
     */
    private static function tgSendImages(
        string $token,
        string $chatId,
        array $images,
        string $caption = '',
        string $parseMode = ''
    ): array {
        if (count($images) === 1) {
            $fields = [
                'chat_id' => $chatId,
                'photo' => new CURLFile($images[0], 'image/jpeg', basename($images[0])),
            ];
            if ($caption !== '') {
                $fields['caption'] = mb_substr($caption, 0, self::CAPTION_MAX);
                if ($parseMode !== '') {
                    $fields['parse_mode'] = $parseMode;
                }
            }

            return self::tgRequest($token, 'sendPhoto', $fields);
        }
        $media = [];
        $fields = ['chat_id' => $chatId];
        foreach ($images as $i => $path) {
            $key = 'f' . $i;
            $item = ['type' => 'photo', 'media' => 'attach://' . $key];
            if ($i === 0 && $caption !== '') {
                $item['caption'] = mb_substr($caption, 0, self::CAPTION_MAX);
                if ($parseMode !== '') {
                    $item['parse_mode'] = $parseMode;
                }
            }
            $media[] = $item;
            $fields[$key] = new CURLFile($path, 'image/jpeg', basename($path));
        }
        $fields['media'] = json_encode($media, JSON_UNESCAPED_UNICODE);

        return self::tgRequest($token, 'sendMediaGroup', $fields);
    }

    /**
     * Telegram sendVideo with optional caption + parse_mode (transport for social / callers).
     *
     * @return array{ok:bool,data:?array,error:string}
     */
    public static function sendTelegramVideo(
        string $token,
        string $chatId,
        string $path,
        string $caption = '',
        string $parseMode = ''
    ): array {
        $token = trim($token);
        $chatId = trim($chatId);
        if ($token === '' || $chatId === '' || $path === '' || !is_file($path)) {
            return ['ok' => false, 'data' => null, 'error' => 'missing token, chat id, or video file'];
        }
        $fields = [
            'chat_id' => $chatId,
            'video' => new CURLFile($path, 'video/mp4', basename($path)),
        ];
        if ($caption !== '') {
            $fields['caption'] = mb_substr($caption, 0, self::CAPTION_MAX);
            if ($parseMode !== '') {
                $fields['parse_mode'] = $parseMode;
            }
        }

        return self::tgRequest($token, 'sendVideo', $fields, 120);
    }

    /**
     * Max: POST /uploads?type=image → upload URL → multipart file → token; then one message with image attachments.
     *
     * @param list<string> $images
     * @return array{ok:bool,data:?array,error:string}
     */
    private static function maxSendImages(string $token, string $chatId, array $images): array
    {
        $attachments = [];
        $lastErr = '';
        foreach ($images as $path) {
            $up = self::maxUploadImage($token, $path);
            if ($up['ok']) {
                $attachments[] = ['type' => 'image', 'payload' => ['token' => $up['token']]];
            } else {
                $lastErr = $up['error'];
            }
        }
        if ($attachments === []) {
            return ['ok' => false, 'data' => null, 'error' => $lastErr !== '' ? $lastErr : 'no images uploaded'];
        }
        $queryKey = self::maxUsesChatId($chatId) ? 'chat_id' : 'user_id';
        $body = ['attachments' => $attachments];
        $res = ['ok' => false, 'data' => null, 'error' => ''];
        // Max may answer attachment.not.ready right after upload.
        for ($try = 0; $try < 4; $try++) {
            $res = self::maxRequest($token, 'POST', '/messages', [$queryKey => $chatId], $body);
            if ($res['ok'] || stripos($res['error'], 'not.ready') === false) {
                break;
            }
            sleep(1);
        }

        return $res;
    }

    /** @return array{ok:bool,token:string,error:string} */
    private static function maxUploadImage(string $token, string $path): array
    {
        $slot = self::maxRequest($token, 'POST', '/uploads', ['type' => 'image'], null);
        $url = is_array($slot['data'] ?? null) ? (string)($slot['data']['url'] ?? '') : '';
        if (!$slot['ok'] || $url === '') {
            return ['ok' => false, 'token' => '', 'error' => $slot['error'] !== '' ? $slot['error'] : 'max upload url missing'];
        }
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => ['data' => new CURLFile($path, 'image/jpeg', basename($path))],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
        ]);
        if (BotsConfig::maxSslInsecure()) {
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
        }
        $response = curl_exec($ch);
        if ($response === false) {
            return ['ok' => false, 'token' => '', 'error' => curl_error($ch) ?: 'max upload failed'];
        }
        $data = json_decode((string)$response, true);
        $tok = '';
        if (is_array($data)) {
            $tok = (string)($data['token'] ?? '');
            if ($tok === '' && is_array($data['photos'] ?? null)) {
                foreach ($data['photos'] as $ph) {
                    if (is_array($ph) && !empty($ph['token'])) {
                        $tok = (string)$ph['token'];
                        break;
                    }
                }
            }
        }
        if ($tok === '') {
            return ['ok' => false, 'token' => '', 'error' => 'max upload: no token ' . substr((string)$response, 0, 200)];
        }

        return ['ok' => true, 'token' => $tok, 'error' => ''];
    }

    /**
     * Max groups use query chat_id; dialogs use user_id.
     * Negative ids are groups (legacy Termy / Max platform-api).
     */
    public static function maxUsesChatId(string $recipientId): bool
    {
        $id = trim($recipientId);
        if ($id === '') {
            return false;
        }
        return isset($id[0]) && $id[0] === '-';
    }

    /**
     * A message that stays in the chat. Its buttons live until the bot writes the next one, so only the
     * last message can be pressed.
     *
     * @param array<string,mixed> $ctx
     * @param array<string,mixed>|null $replyMarkup
     * @return array{ok:bool,data:?array,error:string}
     */
    public static function replyKeep(array $ctx, string $text, ?array $replyMarkup = null, string $parseMode = ''): array
    {
        $platform = strtolower(trim((string)($ctx['platform'] ?? 'telegram')));
        $chatId = (string)($ctx['chat_id'] ?? '');
        $res = self::sendKeepMessage($platform, (string)($ctx['token'] ?? ''), $chatId, $text, $replyMarkup, $parseMode);
        if ($res['ok']) {
            self::dropKeptButtons($ctx);
            $mid = $replyMarkup !== null ? self::extractMessageId($platform, $res['data']) : null;
            if ($mid !== null) {
                BotEphemeral::saveKeptMessageId(trim((string)($ctx['audience'] ?? '')), $platform, $chatId, $mid);
            }
        }

        return $res;
    }

    /**
     * Takes the buttons off the kept messages of this chat; their text stays.
     *
     * @param array<string,mixed> $ctx
     * @param string $also one more message, e.g. the pressed one
     */
    public static function dropKeptButtons(array $ctx, string $also = ''): void
    {
        $platform = strtolower(trim((string)($ctx['platform'] ?? 'telegram')));
        $chatId = (string)($ctx['chat_id'] ?? '');
        $ids = BotEphemeral::takeKeptMessageIds(trim((string)($ctx['audience'] ?? '')), $platform, $chatId);
        if ($also !== '') {
            $ids[] = $also;
        }
        foreach (array_unique($ids) as $mid) {
            self::clearMessageKeyboard($platform, (string)($ctx['token'] ?? ''), $chatId, $mid);
        }
    }

    /**
     * UI reply: delete previous bot menu messages, send new, track message_id (oper replace_previous).
     * Use for cabinet / plugin screens. Keep plain sendMessage for drain, transcripts, push.
     *
     * @param array<string,mixed>|null $replyMarkup
     * @return array{ok:bool,data:?array,error:string}
     */
    /** When true, sendUiMessage does not attach the chrome «Menu» button. */
    private static bool $uiSkipMenu = false;

    /**
     * Run UI sends without the automatic «Menu» (cabinet) button — used by client_messenger
     * so a leftover Menu does not re-fire onClientLinked / «chat linked» spam.
     *
     * @param callable():mixed $fn
     * @return mixed
     */
    public static function withoutUiMenu(callable $fn)
    {
        $prev = self::$uiSkipMenu;
        self::$uiSkipMenu = true;
        try {
            return $fn();
        } finally {
            self::$uiSkipMenu = $prev;
        }
    }

    public static function sendUiMessage(
        string $platform,
        string $token,
        string $chatId,
        string $text,
        ?array $replyMarkup = null,
        string $parseMode = '',
        ?string $currentMessageId = null,
        string $audience = ''
    ): array {
        $platform = strtolower(trim($platform));
        $token = trim($token);
        $chatId = trim($chatId);
        $audience = trim($audience);
        if ($token === '' || $chatId === '') {
            return ['ok' => false, 'data' => null, 'error' => 'missing token or chat id'];
        }
        $cur = $currentMessageId !== null ? trim($currentMessageId) : '';
        if ($cur === '' || $cur === '0') {
            $currentMessageId = self::takeSessionMessageId();
        } elseif (self::$uiActive && self::$uiMessageId !== null && (string)self::$uiMessageId === $cur) {
            self::$uiMessageId = null;
        }
        if ($audience === '' && self::$uiActive) {
            $audience = self::$uiAudience;
        }
        if (!self::$uiSkipMenu) {
            $replyMarkup = self::ensureUiReturnButton($replyMarkup);
        } elseif ($replyMarkup === null) {
            $replyMarkup = ['inline_keyboard' => []];
        }
        $res = $platform === 'max'
            ? self::maxSendUiReplace($token, $chatId, $text, $replyMarkup, $currentMessageId, $audience)
            : self::tgSendUiReplace($token, $chatId, $text, $replyMarkup, $parseMode, $currentMessageId, $audience);
        self::dropKeptButtons(['audience' => $audience, 'platform' => $platform, 'token' => $token, 'chat_id' => $chatId]);

        return $res;
    }

    /**
     * System chrome: if the bot UI reply has no buttons, attach Menu (cabinet).
     * When any inline or reply keyboard is already present — do not add.
     *
     * @param array<string,mixed>|null $replyMarkup
     * @return array<string,mixed>
     */
    public static function ensureUiReturnButton(?array $replyMarkup): array
    {
        $menuRow = [[
            'text' => t('bots.cabinet.refresh'),
            'callback_data' => 'cabinet',
        ]];
        if ($replyMarkup === null) {
            return ['inline_keyboard' => [$menuRow]];
        }
        if (!empty($replyMarkup['keyboard']) && is_array($replyMarkup['keyboard'])) {
            return $replyMarkup;
        }
        $inline = $replyMarkup['inline_keyboard'] ?? null;
        if (is_array($inline)) {
            foreach ($inline as $row) {
                if (is_array($row) && $row !== []) {
                    return $replyMarkup;
                }
            }
        }
        $replyMarkup['inline_keyboard'] = [$menuRow];
        return $replyMarkup;
    }

    /**
     * Convenience: sendUiMessage from webhook/plugin ctx (audience, platform, token, chat_id, message_id).
     *
     * @param array<string,mixed> $ctx
     * @param array<string,mixed>|null $replyMarkup
     * @return array{ok:bool,data:?array,error:string}
     */
    public static function replyUi(array $ctx, string $text, ?array $replyMarkup = null, string $parseMode = ''): array
    {
        $mid = isset($ctx['message_id']) ? trim((string)$ctx['message_id']) : '';
        $audience = trim((string)($ctx['audience'] ?? ''));
        if ($audience === '' && self::$uiActive) {
            $audience = self::$uiAudience;
        }
        return self::sendUiMessage(
            (string)($ctx['platform'] ?? 'telegram'),
            (string)($ctx['token'] ?? ''),
            (string)($ctx['chat_id'] ?? ''),
            $text,
            $replyMarkup,
            $parseMode,
            $mid !== '' ? $mid : null,
            $audience
        );
    }

    /** Remove tracked menu messages without sending a new one (the answer itself carries the buttons). @param array<string,mixed> $ctx */
    public static function clearUi(array $ctx): void
    {
        self::purgeEphemeral(
            trim((string)($ctx['audience'] ?? '')),
            strtolower(trim((string)($ctx['platform'] ?? 'telegram'))),
            (string)($ctx['token'] ?? ''),
            (string)($ctx['chat_id'] ?? ''),
            null,
            false
        );
    }

    /**
     * @return array{ok:bool,data:?array,error:string}
     */
    public static function deleteMessage(string $platform, string $token, string $chatId, string $messageId): array
    {
        $platform = strtolower(trim($platform));
        $token = trim($token);
        $chatId = trim($chatId);
        $messageId = trim($messageId);
        if ($token === '' || $messageId === '') {
            return ['ok' => false, 'data' => null, 'error' => 'missing token or message id'];
        }
        if ($platform === 'max') {
            return self::maxDeleteMessage($token, $messageId, $chatId);
        }
        return self::tgRequest($token, 'deleteMessage', [
            'chat_id' => $chatId,
            'message_id' => $messageId,
        ]);
    }

    /**
     * Edit message text and/or inline keyboard (Max + Telegram).
     *
     * @param array<string,mixed>|null $replyMarkup Telegram-style inline_keyboard; empty array clears buttons; null keeps current
     * @return array{ok:bool,data:?array,error:string}
     */
    public static function editMessage(
        string $platform,
        string $token,
        string $chatId,
        string $messageId,
        ?string $text = null,
        ?array $replyMarkup = null,
        string $parseMode = 'HTML'
    ): array {
        $platform = strtolower(trim($platform));
        $token = trim($token);
        $chatId = trim($chatId);
        $messageId = trim($messageId);
        if ($token === '' || $messageId === '' || $chatId === '') {
            return ['ok' => false, 'data' => null, 'error' => 'missing token, chat id or message id'];
        }
        if ($platform === 'max') {
            $body = ['format' => 'html'];
            if ($text !== null) {
                $body['text'] = $text;
            }
            if ($replyMarkup !== null) {
                if ($replyMarkup === [] || (isset($replyMarkup['inline_keyboard']) && $replyMarkup['inline_keyboard'] === [])) {
                    $body['attachments'] = [];
                } else {
                    $body['attachments'] = self::maxConvertInlineKeyboard($replyMarkup);
                }
            }
            return self::maxEditMessage($token, $messageId, $body, $chatId);
        }
        $fields = [
            'chat_id' => $chatId,
            'message_id' => $messageId,
        ];
        if ($text !== null) {
            $fields['text'] = $text;
            if ($parseMode !== '') {
                $fields['parse_mode'] = $parseMode;
            }
            $fields['disable_web_page_preview'] = true;
        }
        if ($replyMarkup !== null) {
            $fields['reply_markup'] = json_encode(
                isset($replyMarkup['inline_keyboard']) ? $replyMarkup : ['inline_keyboard' => $replyMarkup],
                JSON_UNESCAPED_UNICODE
            );
        }
        if ($text !== null) {
            return self::tgRequest($token, 'editMessageText', $fields);
        }
        return self::tgRequest($token, 'editMessageReplyMarkup', $fields);
    }

    /**
     * Strip inline keyboard (and optionally blank text) when delete fails.
     *
     * @return array{ok:bool,data:?array,error:string}
     */
    public static function clearMessageKeyboard(
        string $platform,
        string $token,
        string $chatId,
        string $messageId,
        ?string $replacementText = null
    ): array {
        return self::editMessage(
            $platform,
            $token,
            $chatId,
            $messageId,
            $replacementText,
            ['inline_keyboard' => []]
        );
    }

    /**
     * Telegram getFile → download to a temp path.
     *
     * @return array{ok:bool,path:string,ext:string,error:string}
     */
    public static function downloadTelegramFile(string $token, string $fileId, string $preferExt = 'ogg'): array
    {
        $token = trim($token);
        $fileId = trim($fileId);
        if ($token === '' || $fileId === '') {
            return ['ok' => false, 'path' => '', 'ext' => '', 'error' => 'missing token or file_id'];
        }
        $meta = self::tgRequest($token, 'getFile', ['file_id' => $fileId]);
        if (!$meta['ok'] || !is_array($meta['data']['result'] ?? null)) {
            return ['ok' => false, 'path' => '', 'ext' => '', 'error' => $meta['error'] !== '' ? $meta['error'] : 'getFile failed'];
        }
        $filePath = (string)($meta['data']['result']['file_path'] ?? '');
        if ($filePath === '') {
            return ['ok' => false, 'path' => '', 'ext' => '', 'error' => 'empty file_path'];
        }
        $ext = strtolower((string)pathinfo($filePath, PATHINFO_EXTENSION));
        if ($ext === '') {
            $ext = preg_replace('/[^a-z0-9]/', '', strtolower($preferExt)) ?: 'ogg';
        }
        $url = self::TG_API . '/file/bot' . $token . '/' . $filePath;
        $tmp = tempnam(sys_get_temp_dir(), 'botvoice_');
        if ($tmp === false) {
            return ['ok' => false, 'path' => '', 'ext' => '', 'error' => 'tempnam failed'];
        }
        $dest = $tmp . '.' . $ext;
        @unlink($tmp);
        $fp = fopen($dest, 'wb');
        if ($fp === false) {
            return ['ok' => false, 'path' => '', 'ext' => '', 'error' => 'fopen failed'];
        }
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_FILE => $fp,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 120,
        ]);
        $ok = curl_exec($ch);
        $err = curl_error($ch);
        fclose($fp);
        if ($ok === false) {
            @unlink($dest);
            return ['ok' => false, 'path' => '', 'ext' => '', 'error' => $err !== '' ? $err : 'download failed'];
        }
        return ['ok' => true, 'path' => $dest, 'ext' => $ext, 'error' => ''];
    }

    /**
     * Download https URL (Max attachment) to temp file — SSRF-safe (scheme/host/DNS/size).
     *
     * @return array{ok:bool,path:string,ext:string,error:string}
     */
    public static function downloadUrlToTemp(string $url, string $preferExt = 'ogg', int $maxBytes = 0, int $timeout = 120): array
    {
        $url = trim($url);
        if ($url === '') {
            return ['ok' => false, 'path' => '', 'ext' => '', 'error' => 'empty url'];
        }
        $check = SafeHttp::validateOutboundUrl($url, true);
        if (!$check['ok']) {
            return ['ok' => false, 'path' => '', 'ext' => '', 'error' => $check['error']];
        }
        $ext = preg_replace('/[^a-z0-9]/', '', strtolower($preferExt)) ?: 'ogg';
        $tmp = tempnam(sys_get_temp_dir(), 'botvoice_');
        if ($tmp === false) {
            return ['ok' => false, 'path' => '', 'ext' => '', 'error' => 'tempnam failed'];
        }
        $dest = $tmp . '.' . $ext;
        @unlink($tmp);
        $cap = $maxBytes > 0 ? $maxBytes : 25 * 1024 * 1024;
        $dl = SafeHttp::downloadToFile($url, $dest, $cap, max(30, $timeout), 3);
        if (!$dl['ok']) {
            @unlink($dest);
            return ['ok' => false, 'path' => '', 'ext' => '', 'error' => $dl['error']];
        }
        return ['ok' => true, 'path' => $dest, 'ext' => $ext, 'error' => ''];
    }

    /**
     * @return array{ok:bool,data:?array,error:string}
     */
    public static function answerCallback(string $platform, string $token, string $callbackId): array
    {
        $platform = strtolower(trim($platform));
        $token = trim($token);
        $callbackId = trim($callbackId);
        if ($token === '' || $callbackId === '') {
            return ['ok' => false, 'data' => null, 'error' => 'missing token or callback id'];
        }
        if ($platform === 'max') {
            return self::maxRequest($token, 'POST', '/answers', ['callback_id' => $callbackId], [
                'notification' => '',
            ]);
        }
        return self::tgRequest($token, 'answerCallbackQuery', [
            'callback_query_id' => $callbackId,
        ]);
    }

    /**
     * @param array<string,mixed>|null $replyMarkup
     * @return array{ok:bool,data:?array,error:string}
     */
    private static function tgSendUiReplace(
        string $token,
        string $chatId,
        string $text,
        ?array $replyMarkup,
        string $parseMode,
        ?string $currentMessageId,
        string $audience
    ): array {
        self::purgeEphemeral($audience, 'telegram', $token, $chatId, $currentMessageId, false);
        $chunks = self::chunkText($text);
        $last = array_pop($chunks);
        $lastRes = ['ok' => false, 'data' => null, 'error' => 'empty text'];
        foreach ($chunks as $chunk) {
            $res = self::tgSendOne($token, $chatId, (string)$chunk, null, $parseMode);
            if (!$res['ok']) {
                return $res;
            }
            $mid = self::extractMessageId('telegram', $res['data']);
            if ($mid !== null) {
                BotEphemeral::saveMessageId($audience, 'telegram', $chatId, $mid);
            }
            $lastRes = $res;
        }
        $res = self::tgSendOne($token, $chatId, (string)$last, $replyMarkup, $parseMode);
        if ($res['ok']) {
            $mid = self::extractMessageId('telegram', $res['data']);
            if ($mid !== null) {
                BotEphemeral::saveMessageId($audience, 'telegram', $chatId, $mid);
            }
        }
        return $res['ok'] ? $res : $lastRes;
    }

    /**
     * Max: send first, then delete old (less flicker), track mid + latest_menu fallback.
     *
     * @param array<string,mixed>|null $replyMarkup
     * @return array{ok:bool,data:?array,error:string}
     */
    private static function maxSendUiReplace(
        string $token,
        string $chatId,
        string $text,
        ?array $replyMarkup,
        ?string $currentMessageId,
        string $audience
    ): array {
        $latestMenu = BotEphemeral::takeLatestMenuMessageId($audience, 'max', $chatId);
        $toDelete = BotEphemeral::takeMessageIds($audience, 'max', $chatId);
        if ($latestMenu !== null) {
            $toDelete[] = $latestMenu;
        }
        $cur = $currentMessageId !== null ? trim($currentMessageId) : '';
        if ($cur !== '' && $cur !== '0') {
            $toDelete[] = $cur;
        }
        $toDelete = array_values(array_unique($toDelete));

        $res = self::maxSendMessage($token, $chatId, $text, $replyMarkup, self::maxUsesChatId($chatId));
        $mid = self::extractMessageId('max', $res['data'] ?? null);

        foreach ($toDelete as $delMid) {
            if ($mid !== null && (string)$delMid === (string)$mid) {
                continue;
            }
            $del = self::maxDeleteMessage($token, $delMid, $chatId);
            if (!$del['ok']) {
                self::clearMessageKeyboard('max', $token, $chatId, $delMid, ' ');
            }
        }

        if ($mid !== null) {
            BotEphemeral::saveMessageId($audience, 'max', $chatId, $mid);
        }
        if ($cur !== '' && $cur !== '0') {
            BotEphemeral::setLatestMenuMessageId($audience, 'max', $chatId, $cur);
        }
        return $res;
    }

    private static function purgeEphemeral(
        string $audience,
        string $platform,
        string $token,
        string $chatId,
        ?string $alsoMessageId,
        bool $blankOnFail
    ): void {
        $ids = BotEphemeral::takeMessageIds($audience, $platform, $chatId);
        $also = $alsoMessageId !== null ? trim($alsoMessageId) : '';
        if ($also !== '' && $also !== '0') {
            $ids[] = $also;
        }
        foreach (array_values(array_unique($ids)) as $mid) {
            $del = self::deleteMessage($platform, $token, $chatId, $mid);
            if (!$del['ok']) {
                self::clearMessageKeyboard(
                    $platform,
                    $token,
                    $chatId,
                    $mid,
                    $blankOnFail || $platform === 'max' ? ' ' : null
                );
            }
        }
    }

    /** @param array<string,mixed>|null $apiData */
    public static function extractMessageId(string $platform, ?array $apiData): ?string
    {
        if ($apiData === null) {
            return null;
        }
        if (strtolower($platform) === 'max') {
            foreach ([
                ['message', 'body', 'mid'],
                ['body', 'mid'],
                ['message', 'mid'],
                ['message', 'id'],
                ['message', 'body', 'id'],
                ['body', 'id'],
                ['mid'],
                ['id'],
            ] as $path) {
                $cur = $apiData;
                $ok = true;
                foreach ($path as $k) {
                    if (!is_array($cur) || !isset($cur[$k])) {
                        $ok = false;
                        break;
                    }
                    $cur = $cur[$k];
                }
                if ($ok && (is_string($cur) || is_int($cur))) {
                    $s = trim((string)$cur);
                    if ($s !== '' && $s !== '0') {
                        return $s;
                    }
                }
            }
            return null;
        }
        $mid = $apiData['result']['message_id'] ?? null;
        if ($mid === null || $mid === '') {
            return null;
        }
        return trim((string)$mid);
    }

    /**
     * @param array<string,mixed>|null $replyMarkup
     * @return array{ok:bool,data:?array,error:string}
     */
    private static function tgSendOne(
        string $token,
        string $chatId,
        string $text,
        ?array $replyMarkup,
        string $parseMode
    ): array {
        $payload = [
            'chat_id' => $chatId,
            'text' => $text,
            'disable_web_page_preview' => true,
        ];
        if ($parseMode !== '') {
            $payload['parse_mode'] = $parseMode;
        }
        if ($replyMarkup !== null) {
            $payload['reply_markup'] = json_encode($replyMarkup, JSON_UNESCAPED_UNICODE);
        }
        return self::tgRequest($token, 'sendMessage', $payload);
    }

    /**
     * @param array<string,mixed>|null $replyMarkup
     * @return array{ok:bool,data:?array,error:string}
     */
    private static function tgSendMessage(
        string $token,
        string $chatId,
        string $text,
        ?array $replyMarkup,
        string $parseMode = ''
    ): array {
        $chunks = self::chunkText($text);
        $last = array_pop($chunks);
        foreach ($chunks as $chunk) {
            $res = self::tgSendOne($token, $chatId, (string)$chunk, null, $parseMode);
            if (!$res['ok']) {
                return $res;
            }
        }
        return self::tgSendOne($token, $chatId, (string)$last, $replyMarkup, $parseMode);
    }

    /**
     * @return array{ok:bool,data:?array,error:string}
     */
    private static function maxDeleteMessage(string $token, string $messageId, string $userId): array
    {
        $idVariants = [(string)$messageId];
        if (strpos($messageId, 'mid.') === 0) {
            $idVariants[] = substr($messageId, 4);
        }
        $asGroup = self::maxUsesChatId($userId);
        $queries = [
            ['message_id' => '', ($asGroup ? 'chat_id' : 'user_id') => $userId],
            ['message_id' => ''],
        ];
        if (!$asGroup) {
            $queries[] = ['message_id' => '', 'user_id' => $userId];
        }
        foreach (array_values(array_unique($idVariants)) as $idv) {
            foreach ($queries as $base) {
                $q = $base;
                $q['message_id'] = (string)$idv;
                if (($q['user_id'] ?? '') === '' && ($q['chat_id'] ?? '') === '') {
                    unset($q['user_id'], $q['chat_id']);
                }
                $res = self::maxRequest($token, 'DELETE', '/messages', $q, null);
                if ($res['ok']) {
                    return $res;
                }
            }
            $idQuery = $asGroup ? ['chat_id' => $userId] : ['user_id' => $userId];
            $res = self::maxRequest($token, 'DELETE', '/messages/' . rawurlencode((string)$idv), $idQuery, null);
            if ($res['ok']) {
                return $res;
            }
            $res = self::maxRequest($token, 'DELETE', '/messages/' . rawurlencode((string)$idv), [], null);
            if ($res['ok']) {
                return $res;
            }
        }
        return ['ok' => false, 'data' => null, 'error' => 'max delete failed'];
    }

    /**
     * @param array<string,mixed> $body
     * @return array{ok:bool,data:?array,error:string}
     */
    private static function maxEditMessage(string $token, string $messageId, array $body, string $userId): array
    {
        $idVariants = [(string)$messageId];
        if (strpos($messageId, 'mid.') === 0) {
            $idVariants[] = substr($messageId, 4);
        }
        $asGroup = self::maxUsesChatId($userId);
        $idKey = $asGroup ? 'chat_id' : 'user_id';
        foreach (array_values(array_unique($idVariants)) as $idv) {
            $res = self::maxRequest($token, 'PUT', '/messages', [
                'message_id' => (string)$idv,
                $idKey => $userId,
            ], $body);
            if ($res['ok']) {
                return $res;
            }
            $res = self::maxRequest($token, 'PUT', '/messages', [
                'message_id' => (string)$idv,
            ], $body);
            if ($res['ok']) {
                return $res;
            }
            $res = self::maxRequest($token, 'PUT', '/messages/' . rawurlencode((string)$idv), [
                $idKey => $userId,
            ], $body);
            if ($res['ok']) {
                return $res;
            }
        }
        return ['ok' => false, 'data' => null, 'error' => 'max edit failed'];
    }

    /**
     * Register inbound webhook with the messenger (uses channel token + secret from ini).
     *
     * @return array{ok:bool,error:string,platform:string,audience:string,url:string,ip_address?:string,data:?array}
     */
    public static function subscribeWebhook(string $audience, string $platform, string $webhookUrl): array
    {
        $audience = strtolower(trim($audience));
        $platform = strtolower(trim($platform));
        $webhookUrl = trim($webhookUrl);
        $empty = [
            'ok' => false,
            'error' => '',
            'platform' => $platform,
            'audience' => $audience,
            'url' => $webhookUrl,
            'data' => null,
        ];
        // $audience is a BotRegistry code: legacy staff|client or a dedicated bot.
        $cfg = BotRegistry::channel($audience, $platform);
        if ($cfg === null) {
            $empty['error'] = 'unknown bot code/platform';
            return $empty;
        }
        if ($cfg['token'] === '') {
            $empty['error'] = 'token not configured';
            return $empty;
        }
        if ($webhookUrl === '' || stripos($webhookUrl, 'https://') !== 0) {
            $empty['error'] = 'webhook url must be https://…';
            return $empty;
        }
        $secret = $cfg['webhook_secret'];
        if ($secret === '') {
            $secret = BotsConfig::generateWebhookSecret();
            BotRegistry::setSecret($audience, $platform, $secret);
        }
        if ($platform === 'telegram') {
            $fields = [
                'url' => $webhookUrl,
                'secret_token' => $secret,
                'allowed_updates' => json_encode(['message', 'callback_query'], JSON_UNESCAPED_UNICODE),
                // Drop backlog after timeouts so Telegram retries delivery immediately.
                'drop_pending_updates' => 'true',
            ];
            // Prefer fixed IPv4: some hosts advertise broken/firewalled AAAA and Telegram times out.
            $ipv4 = self::webhookIpv4FromUrl($webhookUrl);
            if ($ipv4 !== '') {
                $fields['ip_address'] = $ipv4;
            }
            $res = self::tgRequest($cfg['token'], 'setWebhook', $fields);
            return [
                'ok' => $res['ok'],
                'error' => $res['error'],
                'platform' => $platform,
                'audience' => $audience,
                'url' => $webhookUrl,
                'ip_address' => $ipv4,
                'data' => $res['data'],
            ];
        }
        if ($platform === 'max') {
            // Max secret charset: A-Z a-z 0-9 _ - (hex is fine).
            $res = self::maxRequest($cfg['token'], 'POST', '/subscriptions', [], [
                'url' => $webhookUrl,
                'update_types' => ['message_created', 'message_callback', 'bot_started'],
                'secret' => $secret,
            ]);
            return [
                'ok' => $res['ok'],
                'error' => $res['error'],
                'platform' => $platform,
                'audience' => $audience,
                'url' => $webhookUrl,
                'data' => $res['data'],
            ];
        }
        $empty['error'] = 'unsupported platform';
        return $empty;
    }

    /** Resolve first A record for webhook host (empty if none). */
    private static function webhookIpv4FromUrl(string $webhookUrl): string
    {
        $host = parse_url($webhookUrl, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return '';
        }
        $records = @dns_get_record($host, DNS_A);
        if (!is_array($records)) {
            return '';
        }
        foreach ($records as $row) {
            $ip = trim((string)($row['ip'] ?? ''));
            if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                return $ip;
            }
        }
        return '';
    }

    /**
     * Telegram getMe — used to discover public @username for deep links.
     *
     * @return array{ok:bool,username:string,error:string}
     */
    public static function telegramGetMe(string $audience = 'client'): array
    {
        $cfg = BotRegistry::channel($audience, 'telegram');
        if ($cfg === null || $cfg['token'] === '') {
            return ['ok' => false, 'username' => '', 'error' => 'token not configured'];
        }
        $res = self::tgRequest($cfg['token'], 'getMe', []);
        if (!$res['ok']) {
            return ['ok' => false, 'username' => '', 'error' => $res['error']];
        }
        $username = ltrim((string)($res['data']['result']['username'] ?? ''), '@');
        return ['ok' => $username !== '', 'username' => $username, 'error' => $username === '' ? 'no username' : ''];
    }

    /**
     * Telegram getWebhookInfo (no secrets in return).
     *
     * @return array{ok:bool,url:string,pending_update_count:int,last_error_message:string,last_error_date:int,ip_address:string,error:string}
     */
    public static function telegramGetWebhookInfo(string $audience = 'client'): array
    {
        $empty = [
            'ok' => false,
            'url' => '',
            'pending_update_count' => 0,
            'last_error_message' => '',
            'last_error_date' => 0,
            'ip_address' => '',
            'error' => '',
        ];
        $cfg = BotRegistry::channel($audience, 'telegram');
        if ($cfg === null || $cfg['token'] === '') {
            $empty['error'] = 'token not configured';
            return $empty;
        }
        $res = self::tgRequest($cfg['token'], 'getWebhookInfo', []);
        if (!$res['ok']) {
            $empty['error'] = $res['error'];
            return $empty;
        }
        $info = is_array($res['data']['result'] ?? null) ? $res['data']['result'] : [];
        return [
            'ok' => true,
            'url' => (string)($info['url'] ?? ''),
            'pending_update_count' => (int)($info['pending_update_count'] ?? 0),
            'last_error_message' => (string)($info['last_error_message'] ?? ''),
            'last_error_date' => (int)($info['last_error_date'] ?? 0),
            'ip_address' => (string)($info['ip_address'] ?? ''),
            'error' => '',
        ];
    }

    /**
     * Probe a bot token against the platform: Max `GET /me` + `GET /subscriptions`, Telegram `getMe` + `getWebhookInfo`.
     * Works for legacy staff|client channels and dedicated registry bots. Secrets are never returned.
     *
     * @return array{ok:bool,code:string,platform:string,error:string,me:?array,webhook:array<string,mixed>,expected_webhook:string,webhook_match:?bool}
     */
    public static function testConnection(string $code, string $platform, string $expectedWebhook = ''): array
    {
        $code = strtolower(trim($code));
        $platform = strtolower(trim($platform));
        $out = [
            'ok' => false,
            'code' => $code,
            'platform' => $platform,
            'error' => '',
            'me' => null,
            'webhook' => ['ok' => false, 'urls' => [], 'error' => '', 'last_error' => ''],
            'expected_webhook' => $expectedWebhook,
            'webhook_match' => null,
        ];
        $cfg = BotRegistry::channel($code, $platform);
        if ($cfg === null) {
            $out['error'] = 'unknown bot code/platform';
            return $out;
        }
        $token = (string)$cfg['token'];
        if ($token === '') {
            $out['error'] = 'token not configured';
            return $out;
        }
        if ($platform === 'max') {
            $me = self::maxRequest($token, 'GET', '/me', [], null);
            $out['ok'] = $me['ok'];
            $out['error'] = $me['error'];
            if ($me['ok']) {
                $out['me'] = $me['data'];
                $subs = self::maxRequest($token, 'GET', '/subscriptions', [], null);
                $urls = [];
                foreach ((array)($subs['data']['subscriptions'] ?? []) as $s) {
                    $u = is_array($s) ? trim((string)($s['url'] ?? '')) : '';
                    if ($u !== '') {
                        $urls[] = $u;
                    }
                }
                $out['webhook'] = ['ok' => $subs['ok'], 'urls' => $urls, 'error' => $subs['error'], 'last_error' => ''];
            }
        } elseif ($platform === 'telegram') {
            $me = self::tgRequest($token, 'getMe', []);
            $out['ok'] = $me['ok'];
            $out['error'] = $me['error'];
            if ($me['ok']) {
                $out['me'] = is_array($me['data']['result'] ?? null) ? $me['data']['result'] : [];
                $wh = self::tgRequest($token, 'getWebhookInfo', []);
                $info = is_array($wh['data']['result'] ?? null) ? $wh['data']['result'] : [];
                $url = trim((string)($info['url'] ?? ''));
                $out['webhook'] = [
                    'ok' => $wh['ok'],
                    'urls' => $url !== '' ? [$url] : [],
                    'error' => $wh['error'],
                    'last_error' => (string)($info['last_error_message'] ?? ''),
                ];
            }
        } else {
            $out['error'] = 'unsupported platform';
            return $out;
        }
        if ($expectedWebhook !== '' && !empty($out['webhook']['ok'])) {
            $out['webhook_match'] = in_array($expectedWebhook, (array)$out['webhook']['urls'], true);
        }
        /** @var array{ok:bool,code:string,platform:string,error:string,me:?array,webhook:array<string,mixed>,expected_webhook:string,webhook_match:?bool} $scrubbed */
        $scrubbed = self::scrubSecrets($out, [$token, (string)$cfg['webhook_secret']]);
        return $scrubbed;
    }

    /**
     * Send one real message through a bot token (no queue) and return the platform response.
     *
     * @return array{ok:bool,code:string,platform:string,chat_id:string,error:string,data:?array}
     */
    public static function testSend(string $code, string $platform, string $chatId, string $text): array
    {
        $code = strtolower(trim($code));
        $platform = strtolower(trim($platform));
        $out = ['ok' => false, 'code' => $code, 'platform' => $platform, 'chat_id' => trim($chatId), 'error' => '', 'data' => null];
        $cfg = BotRegistry::channel($code, $platform);
        if ($cfg === null || (string)$cfg['token'] === '') {
            $out['error'] = $cfg === null ? 'unknown bot code/platform' : 'token not configured';
            return $out;
        }
        $res = self::sendKeepMessage($platform, (string)$cfg['token'], $chatId, $text);
        $out['ok'] = $res['ok'];
        $out['error'] = $res['error'];
        $out['data'] = $res['data'];
        /** @var array{ok:bool,code:string,platform:string,chat_id:string,error:string,data:?array} $scrubbed */
        $scrubbed = self::scrubSecrets($out, [(string)$cfg['token'], (string)$cfg['webhook_secret']]);
        return $scrubbed;
    }

    /**
     * Drop secret-looking keys and mask known secret values in any probe output.
     *
     * @param mixed $v
     * @param list<string> $secrets
     * @return mixed
     */
    private static function scrubSecrets($v, array $secrets)
    {
        if (is_array($v)) {
            $o = [];
            foreach ($v as $k => $x) {
                if (is_string($k) && preg_match('/secret|token|password/i', $k) === 1) {
                    continue;
                }
                $o[$k] = self::scrubSecrets($x, $secrets);
            }
            return $o;
        }
        if (is_string($v)) {
            foreach ($secrets as $s) {
                if ($s !== '') {
                    $v = str_replace($s, '***', $v);
                }
            }
        }
        return $v;
    }

    /**
     * @param array<string,mixed> $fields
     * @return array{ok:bool,data:?array,error:string}
     */
    private static function tgRequest(string $token, string $method, array $fields, int $timeout = 20): array
    {
        $url = self::TG_API . '/bot' . $token . '/' . $method;
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $fields,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => max(5, $timeout),
        ]);
        $response = curl_exec($ch);
        if ($response === false) {
            $err = curl_error($ch);
            return ['ok' => false, 'data' => null, 'error' => $err !== '' ? $err : 'curl failed'];
        }
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $data = json_decode((string)$response, true);
        if (!is_array($data)) {
            return ['ok' => false, 'data' => null, 'error' => 'invalid telegram json http=' . $http];
        }
        if (empty($data['ok'])) {
            $desc = (string)($data['description'] ?? 'telegram error');
            return ['ok' => false, 'data' => $data, 'error' => $desc];
        }
        return ['ok' => true, 'data' => $data, 'error' => ''];
    }

    /**
     * @param array<string,mixed>|null $replyMarkup
     * @return array{ok:bool,data:?array,error:string}
     */
    private static function maxSendMessage(
        string $token,
        string $recipientId,
        string $text,
        ?array $replyMarkup,
        bool $asGroup = false
    ): array {
        $queryKey = $asGroup ? 'chat_id' : 'user_id';
        // Max rejects text over MESSAGE_MAX: split, keyboard only on the last part.
        $chunks = self::chunkText($text);
        $last = (string)array_pop($chunks);
        foreach ($chunks as $chunk) {
            $res = self::maxRequest($token, 'POST', '/messages', [$queryKey => $recipientId], [
                'text' => (string)$chunk,
                'format' => 'html',
            ]);
            if (!$res['ok']) {
                return $res;
            }
        }
        $body = [
            'text' => $last,
            'format' => 'html',
        ];
        $attachments = self::maxConvertInlineKeyboard($replyMarkup);
        if ($attachments !== []) {
            $body['attachments'] = $attachments;
        }
        return self::maxRequest($token, 'POST', '/messages', [$queryKey => $recipientId], $body);
    }

    /**
     * @param array<string,scalar> $query
     * @param array<string,mixed>|null $body
     * @return array{ok:bool,data:?array,error:string}
     */
    private static function maxRequest(string $token, string $method, string $path, array $query, ?array $body): array
    {
        $url = self::MAX_API . $path;
        if ($query !== []) {
            $url .= '?' . http_build_query($query);
        }
        $ch = curl_init();
        $headers = [
            'Authorization: ' . $token,
            'Content-Type: application/json',
        ];
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
        }
        self::applyMaxSsl($ch);
        $response = curl_exec($ch);
        if ($response === false) {
            $err = curl_error($ch);
            return ['ok' => false, 'data' => null, 'error' => $err !== '' ? $err : 'curl failed'];
        }
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $data = ($response !== '' ? json_decode((string)$response, true) : null);
        if ($http < 200 || $http >= 300) {
            $snippet = is_string($response) ? substr($response, 0, 300) : '';
            return ['ok' => false, 'data' => is_array($data) ? $data : null, 'error' => 'max http ' . $http . ' ' . $snippet];
        }
        return ['ok' => true, 'data' => is_array($data) ? $data : [], 'error' => ''];
    }

    /** @param resource $ch */
    private static function applyMaxSsl($ch): void
    {
        if (BotsConfig::maxSslInsecure()) {
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
            return;
        }
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        $bundle = base_path('modules/bots/certs/max_api_ca_bundle.pem');
        if (is_readable($bundle)) {
            curl_setopt($ch, CURLOPT_CAINFO, $bundle);
        }
    }

    /**
     * @param array<string,mixed>|null $replyMarkup
     * @return list<array<string,mixed>>
     */
    private static function maxConvertInlineKeyboard(?array $replyMarkup): array
    {
        if ($replyMarkup === null || empty($replyMarkup['inline_keyboard']) || !is_array($replyMarkup['inline_keyboard'])) {
            return [];
        }
        $buttons = [];
        foreach ($replyMarkup['inline_keyboard'] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $line = [];
            foreach ($row as $btn) {
                if (!is_array($btn)) {
                    continue;
                }
                $text = trim((string)($btn['text'] ?? ''));
                if ($text === '') {
                    continue;
                }
                if (!empty($btn['request_contact'])) {
                    // Max «share my contact»: the answer carries a `hash` proving the number is the sender's own.
                    $line[] = ['type' => 'request_contact', 'text' => $text];
                    continue;
                }
                $url = trim((string)($btn['url'] ?? ''));
                if ($url !== '') {
                    // link button — do not send empty url (Max may drop the whole keyboard).
                    $line[] = [
                        'type' => 'link',
                        'text' => $text,
                        'url' => $url,
                    ];
                    continue;
                }
                $payload = trim((string)($btn['callback_data'] ?? ''));
                if ($payload === '') {
                    continue;
                }
                $line[] = [
                    'type' => 'callback',
                    'text' => $text,
                    'payload' => $payload,
                ];
            }
            if ($line !== []) {
                $buttons[] = $line;
            }
        }
        if ($buttons === []) {
            return [];
        }
        return [[
            'type' => 'inline_keyboard',
            'payload' => ['buttons' => $buttons],
        ]];
    }

    /**
     * Group title from the messenger. Tries every configured bot of that platform: only a bot that is
     * in the group can read it. The token never leaves this call.
     *
     * @return array{ok:bool,title:string,error:string}
     */
    public static function chatTitle(string $platform, string $chatId): array
    {
        $platform = BotChatsRepository::normalizePlatform($platform);
        $chatId = trim($chatId);
        if ($chatId === '') {
            return ['ok' => false, 'title' => '', 'error' => 'no chat id'];
        }
        $tokens = [];
        foreach (BotRegistry::all() as $bot) {
            if ($bot['platform'] === $platform && $bot['token'] !== '') {
                $tokens[$bot['token']] = true;
            }
        }
        if ($tokens === []) {
            return ['ok' => false, 'title' => '', 'error' => 'no token'];
        }
        $error = 'not found';
        foreach (array_keys($tokens) as $token) {
            if ($platform === 'max') {
                $res = self::maxRequest($token, 'GET', '/chats/' . rawurlencode($chatId), [], null);
                $title = trim((string)($res['data']['title'] ?? ''));
            } else {
                $res = self::tgRequest($token, 'getChat', ['chat_id' => $chatId]);
                $title = trim((string)($res['data']['result']['title'] ?? ''));
            }
            if ($res['ok'] && $title !== '') {
                return ['ok' => true, 'title' => $title, 'error' => ''];
            }
            if (!$res['ok']) {
                $error = $res['error'];
            } elseif ($title === '') {
                $error = 'no title';
            }
        }
        return ['ok' => false, 'title' => '', 'error' => $error];
    }

    /** @return list<string> */
    public static function chunkText(string $text): array
    {
        $max = self::MESSAGE_MAX;
        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            $len = mb_strlen($text);
            if ($len <= $max) {
                return [$text];
            }
            $chunks = [];
            $pos = 0;
            while ($pos < $len) {
                $piece = mb_substr($text, $pos, $max);
                $lastNl = mb_strrpos($piece, "\n");
                if ($lastNl !== false && $lastNl > (int)($max * 0.5)) {
                    $chunks[] = mb_substr($piece, 0, $lastNl + 1);
                    $pos += $lastNl + 1;
                } else {
                    $chunks[] = $piece;
                    $pos += mb_strlen($piece);
                }
            }
            return $chunks;
        }
        if (strlen($text) <= $max) {
            return [$text];
        }
        return str_split($text, $max);
    }
}
