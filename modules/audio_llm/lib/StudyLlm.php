<?php
declare(strict_types=1);

/** Domain prompts for per-record study calls and aggregate summaries. */
final class StudyLlm
{
    public static function promptWantsFound(string $prompt): bool
    {
        return strpos($prompt, '"found"') !== false || (bool)preg_match('/\bfound\s*=/iu', $prompt);
    }

    /**
     * @param array<string,mixed> $payload
     * @param array<string,mixed>|null $contextPayload
     * @return array{ok:bool,result:string,error:string}
     */
    public static function callForRecord(array $payload, string $prompt, ?array $contextPayload = null): array
    {
        $transcript = StudyPayload::transcriptFromPayload($payload);
        if ($transcript === '') {
            return ['ok' => false, 'result' => '', 'error' => 'Empty transcript'];
        }
        $recordId = (int)($payload['record_id'] ?? 0);
        $operatorName = (string)($payload['operator_name'] ?? '');
        $positionName = (string)($payload['position_name'] ?? '');
        $prompt = trim($prompt);
        $wantsFound = self::promptWantsFound($prompt);

        $systemContent = t('audio_llm.prompt.record') . "\n"
            . t($wantsFound ? 'audio_llm.prompt.record_found' : 'audio_llm.prompt.record_text');

        $userParts = [];
        if ($operatorName !== '') {
            $userParts[] = 'Employee: ' . $operatorName;
        }
        if ($positionName !== '') {
            $userParts[] = 'Position: ' . $positionName;
        }
        if ($recordId > 0) {
            $userParts[] = 'RecordId: ' . $recordId;
        }
        $userParts[] = '';
        $userParts[] = 'Study task:';
        $userParts[] = $prompt;
        $userParts[] = '';

        if (is_array($contextPayload)) {
            $prev = StudyPayload::transcriptFromPayload($contextPayload);
            if ($prev !== '') {
                $userParts[] = 'Previous record transcript (context only, do not analyze separately):';
                $userParts[] = $prev;
                $userParts[] = '';
            }
        }
        $userParts[] = 'Transcript:';
        $userParts[] = $transcript;

        $res = LlmClient::complete([
            ['role' => 'system', 'content' => $systemContent],
            ['role' => 'user', 'content' => implode("\n", $userParts)],
        ], [
            'temperature' => 0.2,
            'max_tokens' => 400,
            'json' => true,
            'timeout' => 90,
        ]);
        if (!$res['ok'] || !is_array($res['json'])) {
            return ['ok' => false, 'result' => '', 'error' => $res['error'] !== '' ? $res['error'] : t('audio_llm.err.llm')];
        }
        return ['ok' => true, 'result' => self::normalizeResultText($res['json']), 'error' => ''];
    }

    /**
     * @param array<string,mixed> $study
     * @param list<array{id_record?:int,result_text?:string}> $meaningfulItems
     * @return array{ok:bool,summary:string,error:string}
     */
    public static function aggregateSummary(array $study, array $meaningfulItems): array
    {
        if ($meaningfulItems === []) {
            return ['ok' => false, 'summary' => '', 'error' => 'Empty meaningful items'];
        }
        $blocks = [];
        foreach ($meaningfulItems as $item) {
            $text = trim((string)($item['result_text'] ?? ''));
            if ($text === '') {
                continue;
            }
            $recId = (int)($item['id_record'] ?? 0);
            $blocks[] = 'Record #' . ($recId > 0 ? $recId : '?') . ":\n" . $text;
        }
        if ($blocks === []) {
            return ['ok' => false, 'summary' => '', 'error' => 'No valid meaningful items'];
        }
        $title = trim((string)($study['TITLE'] ?? ''));
        $prompt = trim((string)($study['PROMPT'] ?? ''));
        $userParts = [];
        if ($title !== '') {
            $userParts[] = 'Study title: ' . $title;
        }
        $userParts[] = 'Study task:';
        $userParts[] = $prompt;
        $userParts[] = '';
        $userParts[] = 'Meaningful per-record results (' . count($blocks) . '):';
        $userParts[] = implode("\n\n", $blocks);

        $res = LlmClient::complete([
            [
                'role' => 'system',
                'content' => t('audio_llm.prompt.summary'),
            ],
            ['role' => 'user', 'content' => implode("\n", $userParts)],
        ], [
            'temperature' => 0.2,
            'max_tokens' => 800,
            'json' => true,
            'timeout' => 90,
        ]);
        if (!$res['ok'] || !is_array($res['json'])) {
            return ['ok' => false, 'summary' => '', 'error' => $res['error'] !== '' ? $res['error'] : t('audio_llm.err.llm')];
        }
        $summary = trim((string)($res['json']['summary'] ?? ''));
        if ($summary === '') {
            return ['ok' => false, 'summary' => '', 'error' => 'Empty summary'];
        }
        return ['ok' => true, 'summary' => $summary, 'error' => ''];
    }

    /** @param array<string,mixed> $res */
    public static function normalizeResultText(array $res): string
    {
        if (isset($res['result'])) {
            if (is_array($res['result'])) {
                return (string)json_encode($res['result'], JSON_UNESCAPED_UNICODE);
            }
            $text = trim((string)$res['result']);
            if ($text !== '') {
                return $text;
            }
        }
        if (array_key_exists('found', $res)) {
            $payload = ['found' => $res['found']];
            if (isset($res['evidence'])) {
                $payload['evidence'] = $res['evidence'];
            }
            return (string)json_encode($payload, JSON_UNESCAPED_UNICODE);
        }
        return '';
    }
}
