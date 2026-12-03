<?php
declare(strict_types=1);

/**
 * Bind short-lived runtime tokens to a single QA session/task so parallel Hermes
 * oneshots attribute MCP side-effects to the correct isolation journal.
 */
return static function (PDO $pdo): void {
    if (!Database::tableExists('base_ai_emp_tokens')) {
        return;
    }
    $cols = [
        'QA_SESSION_ID' => 'INT UNSIGNED NOT NULL DEFAULT 0',
        'QA_TASK_ID' => 'INT UNSIGNED NOT NULL DEFAULT 0',
        'QA_ATTEMPT_ID' => 'INT UNSIGNED NOT NULL DEFAULT 0',
        'QA_SERIES_ID' => 'INT UNSIGNED NOT NULL DEFAULT 0',
    ];
    foreach ($cols as $name => $ddl) {
        if (!Database::columnExists('base_ai_emp_tokens', $name)) {
            $pdo->exec('ALTER TABLE base_ai_emp_tokens ADD COLUMN ' . $name . ' ' . $ddl);
        }
    }
    $st = $pdo->prepare(
        'SELECT 1 FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1'
    );
    $st->execute(['base_ai_emp_tokens', 'idx_ai_emp_token_qa_task']);
    if (!$st->fetchColumn()) {
        $pdo->exec(
            'ALTER TABLE base_ai_emp_tokens ADD KEY idx_ai_emp_token_qa_task (EMPLOYEE_ID, QA_TASK_ID)'
        );
    }
};
