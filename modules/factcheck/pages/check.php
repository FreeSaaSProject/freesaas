<?php
declare(strict_types=1);

/** POST /factcheck/check — JSON only. */
$in = (json_decode(request_raw_body(), true) ?: []) + $_POST;
if (is_string($in['claims'] ?? null)) {
    // Some models send nested arguments as a JSON string.
    $in['claims'] = json_decode($in['claims'], true) ?: [$in['claims']];
}
try {
    $r = FactCheck::check($in);
} catch (InvalidArgumentException $e) {
    AgentHttp::error($e->getMessage(), 422);
} catch (RuntimeException $e) {
    AgentHttp::error($e->getMessage(), 502);
}
$brief = [];
foreach ($r['items'] as $it) {
    $it['sources'] = array_map(static fn (array $s): array => ['url' => $s['url'], 'stance' => $s['stance'], 'quote' => mb_substr($s['quote'], 0, 120, 'UTF-8')], $it['sources']);
    $brief[] = $it;
}
AgentHttp::emit([
    'ok' => true,
    'id' => $r['id'],
    'items' => $brief,
    'ui_block' => ['kind' => FactCheck::BLOCK, 'data' => $r['items'], 'args' => ['claims' => array_map(static fn (array $it): string => $it['claim'] . ' — ' . $it['verdict'], $r['items'])]],
]);
