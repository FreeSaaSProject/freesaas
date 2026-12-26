<?php
declare(strict_types=1);

/** POST /websearch/search — JSON only. */
$in = (json_decode(request_raw_body(), true) ?: []) + $_POST;
try {
    AgentHttp::emit(['ok' => true] + WebSearch::search((string)($in['q'] ?? ''), (string)($in['lang'] ?? ''), (int)($in['limit'] ?? 8)));
} catch (InvalidArgumentException $e) {
    AgentHttp::error($e->getMessage(), 422);
} catch (RuntimeException $e) {
    AgentHttp::error($e->getMessage(), 502);
}
