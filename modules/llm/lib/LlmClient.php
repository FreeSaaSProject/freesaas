<?php
declare(strict_types=1);

/** OpenAI-compatible /chat/completions client (DeepSeek and similar). */
final class LlmClient
{
    /**
     * Last gate before a request leaves for an LLM profile. Every chat/chatStream goes through here, so
     * policy modules (e.g. `security` egress control) need one subscriber to `llm.request.guard`.
     * Listeners may replace `body` (masking) or set `allow=false` with a user-facing `error`.
     * Without listeners nothing changes.
     *
     * @param array<string,mixed> $body
     * @param array<string,mixed> $cfg resolved profile (id, api_base, ...)
     * @return array{allow:bool,body:array<string,mixed>,error:string}
     */
    private static function guard(array $body, array $cfg, string $purpose): array
    {
        $r = EventBus::emit('llm.request.guard', [
            'body' => $body,
            'profile' => (string)($cfg['id'] ?? ''),
            'api_base' => (string)($cfg['api_base'] ?? ''),
            'purpose' => $purpose !== '' ? $purpose : self::callerLabel(),
            'allow' => true,
            'error' => '',
        ]);
        if (!is_array($r) || ($r['allow'] ?? true) !== false) {
            return ['allow' => true, 'body' => is_array($r['body'] ?? null) ? $r['body'] : $body, 'error' => ''];
        }

        return ['allow' => false, 'body' => $body, 'error' => (string)($r['error'] ?? '') !== '' ? (string)$r['error'] : 'Blocked by policy'];
    }

    /** First caller outside LlmClient as Class::method (diagnostics only). */
    private static function callerLabel(): string
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 8) as $f) {
            $cls = (string)($f['class'] ?? '');
            if ($cls === '' || $cls === self::class) {
                continue;
            }

            return $cls . '::' . (string)($f['function'] ?? '');
        }

        return '';
    }

    /**
     * @param array<string,mixed> $body
     * @param array{timeout?:int,profile?:string} $opts
     * @return array{ok:bool,data:?array,error:string,profile:?string,usage?:array<string,mixed>} usage = LlmUsage::record() of an answered request
     */
    public static function chat(array $body, array $opts = []): array
    {
        $profileId = isset($opts['profile']) ? (string)$opts['profile'] : null;
        $cfg = LlmConfig::resolve($profileId);
        if ($cfg === null) {
            return ['ok' => false, 'data' => null, 'error' => t('llm.err.config'), 'profile' => null];
        }
        if (empty($body['model'])) {
            $body['model'] = $cfg['model_chat'];
        }
        $model = (string)$body['model'];
        $limit = LlmUsage::blockReason($cfg, $model);
        if ($limit !== '') {
            return ['ok' => false, 'data' => null, 'error' => $limit, 'profile' => $cfg['id']];
        }
        $timeout = max(1, (int)($opts['timeout'] ?? 60));
        $egress = self::guard($body, $cfg, (string)($opts['purpose'] ?? ''));
        if (!$egress['allow']) {
            return ['ok' => false, 'data' => null, 'error' => $egress['error'], 'profile' => $cfg['id']];
        }
        $body = $egress['body'];
        $json = self::encodeBody($body);
        if ($json === false) {
            return [
                'ok' => false,
                'data' => null,
                'error' => 'JSON encode failed: ' . json_last_error_msg(),
                'profile' => $cfg['id'],
            ];
        }

        $t0 = microtime(true);
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $cfg['api_base'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Accept: application/json',
                'Authorization: Bearer ' . $cfg['api_key'],
            ],
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_TIMEOUT => $timeout,
        ]);
        $response = curl_exec($ch);
        if ($response === false) {
            $err = t('llm.err.curl') . ': ' . curl_error($ch);
            LlmUsage::record($cfg, $model, null, $t0);
            return ['ok' => false, 'data' => null, 'error' => $err, 'profile' => $cfg['id']];
        }
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($httpCode < 200 || $httpCode >= 300) {
            LlmUsage::record($cfg, $model, null, $t0);
            $snippet = is_string($response) ? $response : '';
            if (strlen($snippet) > 400) {
                $snippet = substr($snippet, 0, 400) . '...';
            }
            return [
                'ok' => false,
                'data' => null,
                'error' => t('llm.err.http') . ' ' . $httpCode . ': ' . $snippet,
                'profile' => $cfg['id'],
            ];
        }
        $data = json_decode((string)$response, true);
        if (!is_array($data)) {
            LlmUsage::record($cfg, $model, null, $t0);
            return ['ok' => false, 'data' => null, 'error' => 'Unexpected LLM response', 'profile' => $cfg['id']];
        }
        $tokens = LlmUsage::tokens($data);
        if ($tokens['in'] + $tokens['out'] < 1) {
            $tokens = self::roughTokens($json, (string)json_encode($data['choices'] ?? '', JSON_UNESCAPED_UNICODE));
        }
        return ['ok' => true, 'data' => $data, 'error' => '', 'profile' => $cfg['id'], 'usage' => LlmUsage::record($cfg, $model, $tokens, $t0)];
    }

    /** Used when the server does not report usage: about 3 characters per token. @return array{in:int,cached:int,out:int} */
    private static function roughTokens(string $request, string $answer): array
    {
        return ['in' => (int)ceil(mb_strlen($request, 'UTF-8') / 3), 'cached' => 0, 'out' => (int)ceil(mb_strlen($answer, 'UTF-8') / 3)];
    }

    /**
     * Streaming completion. Returns accumulated text.
     *
     * @param array<string,mixed> $body
     * @param callable|null $onChunk function(string $delta, string $full): void
     * @param array{timeout?:int,profile?:string} $opts
     * @return array{ok:bool,text:string,error:string,profile:?string,usage?:array<string,mixed>}
     */
    public static function chatStream(array $body, ?callable $onChunk = null, array $opts = []): array
    {
        $profileId = isset($opts['profile']) ? (string)$opts['profile'] : null;
        $cfg = LlmConfig::resolve($profileId);
        if ($cfg === null) {
            return ['ok' => false, 'text' => '', 'error' => t('llm.err.config'), 'profile' => null];
        }
        if (empty($body['model'])) {
            $body['model'] = $cfg['model_chat'];
        }
        $model = (string)$body['model'];
        $limit = LlmUsage::blockReason($cfg, $model);
        if ($limit !== '') {
            return ['ok' => false, 'text' => '', 'error' => $limit, 'profile' => $cfg['id']];
        }
        $body['stream'] = true;
        $body['stream_options'] = ($body['stream_options'] ?? []) + ['include_usage' => true];
        $timeout = max(1, (int)($opts['timeout'] ?? 300));
        $egress = self::guard($body, $cfg, (string)($opts['purpose'] ?? ''));
        if (!$egress['allow']) {
            return ['ok' => false, 'text' => '', 'error' => $egress['error'], 'profile' => $cfg['id']];
        }
        $body = $egress['body'];
        $postData = self::encodeBody($body);
        if ($postData === false) {
            return [
                'ok' => false,
                'text' => '',
                'error' => 'JSON encode failed: ' . json_last_error_msg(),
                'profile' => $cfg['id'],
            ];
        }

        $t0 = microtime(true);
        $fullContent = '';
        $buffer = '';
        $tokens = null;
        $writeCallback = static function ($ch, $data) use (&$fullContent, &$buffer, &$tokens, $onChunk) {
            $len = strlen($data);
            if ($len === 0) {
                return 0;
            }
            $buffer .= $data;
            while (($pos = strpos($buffer, "\n")) !== false) {
                $line = substr($buffer, 0, $pos);
                $buffer = substr($buffer, $pos + 1);
                $line = trim($line);
                if ($line === '' || strpos($line, 'data:') !== 0) {
                    continue;
                }
                $jsonStr = trim(substr($line, 5));
                if ($jsonStr === '[DONE]') {
                    continue;
                }
                $chunk = json_decode($jsonStr, true);
                if (is_array($chunk) && is_array($chunk['usage'] ?? null)) {
                    $tokens = LlmUsage::tokens($chunk);
                }
                if (isset($chunk['choices'][0]['delta']['content'])) {
                    $delta = (string)$chunk['choices'][0]['delta']['content'];
                    $fullContent .= $delta;
                    if (is_callable($onChunk)) {
                        $onChunk($delta, $fullContent);
                    }
                }
            }
            return $len;
        };

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $cfg['api_base'],
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $postData,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Accept: text/event-stream',
                'Authorization: Bearer ' . $cfg['api_key'],
            ],
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_WRITEFUNCTION => $writeCallback,
        ]);
        curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        // A stream cut in the middle is still paid for.
        $usage = LlmUsage::record($cfg, $model, $tokens ?? ($fullContent !== '' ? self::roughTokens($postData, $fullContent) : null), $t0);

        if ($err !== '') {
            return ['ok' => false, 'text' => $fullContent, 'error' => t('llm.err.curl') . ': ' . $err, 'profile' => $cfg['id']];
        }
        if ($httpCode < 200 || $httpCode >= 300) {
            return ['ok' => false, 'text' => $fullContent, 'error' => t('llm.err.http') . ' ' . $httpCode, 'profile' => $cfg['id']];
        }
        return ['ok' => true, 'text' => trim($fullContent), 'error' => '', 'profile' => $cfg['id'], 'usage' => $usage];
    }

    /**
     * @param mixed $contentField
     * @param array<string,string> $fallbackRegexes
     * @return array{ok:bool,data:?array,error:string}
     */
    public static function parseMessageJson($contentField, array $fallbackRegexes = []): array
    {
        $errorText = '';
        $res = null;
        if (is_array($contentField)) {
            $res = $contentField;
        } else {
            $content = trim((string)$contentField);
            $res = json_decode($content, true);
            if (!is_array($res)) {
                $start = strpos($content, '{');
                $end = strrpos($content, '}');
                if ($start !== false && $end !== false && $end > $start) {
                    $res = json_decode(substr($content, $start, $end - $start + 1), true);
                }
            }
        }
        if (is_array($res)) {
            return ['ok' => true, 'data' => $res, 'error' => ''];
        }

        $raw = is_string($contentField) ? $contentField : (string)json_encode($contentField, JSON_UNESCAPED_UNICODE);
        if ($fallbackRegexes !== []) {
            $partial = [];
            foreach ($fallbackRegexes as $field => $pattern) {
                if (preg_match($pattern, $raw, $m)) {
                    $partial[$field] = isset($m[1]) ? (string)$m[1] : '';
                }
            }
            if ($partial !== []) {
                return ['ok' => true, 'data' => $partial, 'error' => ''];
            }
        }
        $snippet = $raw;
        if (strlen($snippet) > 400) {
            $snippet = substr($snippet, 0, 400) . '...';
        }
        return ['ok' => false, 'data' => null, 'error' => t('llm.err.parse') . ': ' . $snippet];
    }

    /**
     * Convenience: chat + extract choices[0].message.content + optional JSON parse.
     *
     * @param list<array{role:string,content:string}> $messages
     * @param array{timeout?:int,profile?:string,temperature?:float,max_tokens?:int,json?:bool,model?:string} $opts
     * @return array{
     *   ok:bool,text:string,json:?array,raw:?array,error:string,profile:?string,
     *   usage:array{prompt_tokens:int,completion_tokens:int,total_tokens:int}
     * }
     */
    public static function complete(array $messages, array $opts = []): array
    {
        $emptyUsage = ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0];
        $body = [
            'messages' => $messages,
            'temperature' => isset($opts['temperature']) ? (float)$opts['temperature'] : 0.2,
            'stream' => false,
        ];
        if (isset($opts['max_tokens'])) {
            $body['max_tokens'] = (int)$opts['max_tokens'];
        }
        if (isset($opts['model']) && trim((string)$opts['model']) !== '') {
            $body['model'] = trim((string)$opts['model']);
        }
        if (!empty($opts['json'])) {
            $body['response_format'] = ['type' => 'json_object'];
        }
        $res = self::chat($body, [
            'timeout' => (int)($opts['timeout'] ?? 60),
            'profile' => isset($opts['profile']) ? (string)$opts['profile'] : null,
        ]);
        if (!$res['ok'] || !is_array($res['data'])) {
            return [
                'ok' => false,
                'text' => '',
                'json' => null,
                'raw' => $res['data'],
                'error' => $res['error'],
                'profile' => $res['profile'],
                'usage' => $emptyUsage,
            ];
        }
        $content = $res['data']['choices'][0]['message']['content'] ?? '';
        $text = is_string($content) ? $content : (string)json_encode($content, JSON_UNESCAPED_UNICODE);
        $usage = self::usageFromResponse($res['data']);
        $parsed = null;
        if (!empty($opts['json'])) {
            $pj = self::parseMessageJson($content);
            if ($pj['ok']) {
                $parsed = $pj['data'];
            } else {
                return [
                    'ok' => false,
                    'text' => $text,
                    'json' => null,
                    'raw' => $res['data'],
                    'error' => $pj['error'],
                    'profile' => $res['profile'],
                    'usage' => $usage,
                ];
            }
        }
        return [
            'ok' => true,
            'text' => $text,
            'json' => $parsed,
            'raw' => $res['data'],
            'error' => '',
            'profile' => $res['profile'],
            'usage' => $usage,
        ];
    }

    /**
     * @param array<string,mixed> $data OpenAI-compatible chat response
     * @return array{prompt_tokens:int,completion_tokens:int,total_tokens:int}
     */
    public static function usageFromResponse(array $data): array
    {
        $u = is_array($data['usage'] ?? null) ? $data['usage'] : [];
        $prompt = (int)($u['prompt_tokens'] ?? $u['input_tokens'] ?? 0);
        $completion = (int)($u['completion_tokens'] ?? $u['output_tokens'] ?? 0);
        $total = (int)($u['total_tokens'] ?? 0);
        if ($total < 1 && ($prompt > 0 || $completion > 0)) {
            $total = $prompt + $completion;
        }

        return [
            'prompt_tokens' => max(0, $prompt),
            'completion_tokens' => max(0, $completion),
            'total_tokens' => max(0, $total),
        ];
    }

    /**
     * @param array<string,mixed> $body
     * @return string|false
     */
    private static function encodeBody(array $body)
    {
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
        if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) {
            $flags |= JSON_INVALID_UTF8_SUBSTITUTE;
        }
        return json_encode($body, $flags);
    }

    /**
     * Chat with OpenAI-compatible tools / tool_calls (non-streaming).
     *
     * @param list<array<string,mixed>> $messages
     * @param list<array<string,mixed>> $tools
     * @param array{timeout?:int,profile?:string,temperature?:float,max_tokens?:int,model?:string,tool_choice?:mixed} $opts
     * @return array{
     *   ok:bool,
     *   message:array<string,mixed>,
     *   finish_reason:string,
     *   raw:?array,
     *   error:string,
     *   profile:?string,
     *   usage?:array<string,mixed>
     * }
     */
    public static function chatWithTools(array $messages, array $tools, array $opts = []): array
    {
        $body = [
            'messages' => $messages,
            'temperature' => isset($opts['temperature']) ? (float)$opts['temperature'] : 0.2,
            'stream' => false,
        ];
        if ($tools !== []) {
            $body['tools'] = $tools;
            if (array_key_exists('tool_choice', $opts)) {
                $body['tool_choice'] = $opts['tool_choice'];
            } else {
                $body['tool_choice'] = 'auto';
            }
        }
        if (isset($opts['max_tokens'])) {
            $body['max_tokens'] = (int)$opts['max_tokens'];
        }
        if (isset($opts['model']) && trim((string)$opts['model']) !== '') {
            $body['model'] = trim((string)$opts['model']);
        }
        $res = self::chat($body, [
            'timeout' => (int)($opts['timeout'] ?? 90),
            'profile' => isset($opts['profile']) ? (string)$opts['profile'] : null,
        ]);
        if (!$res['ok'] || !is_array($res['data'])) {
            return [
                'ok' => false,
                'message' => [],
                'finish_reason' => '',
                'raw' => $res['data'],
                'error' => $res['error'],
                'profile' => $res['profile'],
            ];
        }
        $choice = $res['data']['choices'][0] ?? null;
        $message = is_array($choice) && is_array($choice['message'] ?? null) ? $choice['message'] : [];
        $finish = is_array($choice) ? (string)($choice['finish_reason'] ?? '') : '';
        return [
            'ok' => true,
            'message' => $message,
            'finish_reason' => $finish,
            'raw' => $res['data'],
            'error' => '',
            'profile' => $res['profile'],
            'usage' => $res['usage'],
        ];
    }
}
