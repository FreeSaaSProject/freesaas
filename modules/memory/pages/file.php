<?php
declare(strict_types=1);

// Tool memory.file.view. The own assistant takes the contents by reference (`model_files`) and puts them next to the results;
// an assistant outside gets the text.
try {
    $file = (new MemFileReader(MemScope::current()))->open((int)($_GET['id'] ?? 0), max(1, (int)($_GET['from'] ?? 1)));
    $turn = class_exists('AssistantHarness', false) ? AssistantHarness::turn() : null;
    if (empty($file['chat']['egress_allowed']) && ($turn === null || LlmConfig::isExternal($turn['profile']))) {
        throw new InvalidArgumentException(t('memory.files.err.egress'));
    }
    $text = array_values(array_filter($file['parts'], 'is_string'));
    $blind = $text !== $file['parts'] && ($turn === null || !LlmConfig::seesImages($turn['profile']));
    AgentHttp::emit(['ok' => true, 'name' => $file['name'], 'pages' => $file['pages']]
        + ($turn !== null ? ['model_files' => $blind ? $text : $file['parts']] : ['text' => implode("\n", $text)])
        + ($blind ? ['note' => 'Pictures cannot be shown to you: only the text and the description are available.'] : []));
} catch (InvalidArgumentException $e) {
    AgentHttp::error($e->getMessage());
}
