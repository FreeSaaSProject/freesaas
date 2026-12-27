<?php
declare(strict_types=1);

// "Remember this": a fact in the owner's own words, saved after the usual confirmation. It is used at once and outweighs what a model has collected.
$in = json_decode(request_raw_body(), true);
$in = is_array($in) ? $in : $_POST;
$str = static fn (string $k): string => is_scalar($in[$k] ?? null) ? trim((string)$in[$k]) : '';
$scope = MemScope::current();
try {
    $topic = $str('topic');
    $project = (new MemStore($scope))->projectByName($str('project'));
    $id = (new MemFacts($scope))->save(0, $str('statement'), in_array($topic, MemFacts::TOPICS, true) ? $topic : 'other', $project);
    AgentHttp::emit(['ok' => true, 'id' => $id, 'url' => '/assistant/memory' . ($project > 0 ? '?p=' . $project : '')]);
} catch (InvalidArgumentException $e) {
    AgentHttp::error($e->getMessage());
}
