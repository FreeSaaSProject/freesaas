<?php
declare(strict_types=1);

/** POST /websearch/open — JSON only. */
$in = (json_decode(request_raw_body(), true) ?: []) + $_POST;
try {
    AgentHttp::emit(['ok' => true] + WebSearch::open((string)($in['url'] ?? ''), max(0, (int)($in['offset'] ?? 0)), !empty($in['links']), trim((string)($in['find'] ?? ''))));
} catch (InvalidArgumentException $e) {
    AgentHttp::error($e->getMessage(), 422);
} catch (RuntimeException $e) {
    AgentHttp::error($e->getMessage(), 502);
}
