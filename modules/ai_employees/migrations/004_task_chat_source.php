<?php
declare(strict_types=1);

/**
 * Where a task came from: SOURCE='manager_chat' marks a message a manager wrote to the employee from a
 * messenger; REPLY_USER_ID is the manager who gets the reply (tasks.complete result) back in that chat.
 */
return static function (PDO $pdo): void {
    $cols = [
        'SOURCE' => "VARCHAR(16) NOT NULL DEFAULT ''",
        'REPLY_USER_ID' => 'INT UNSIGNED NOT NULL DEFAULT 0',
    ];
    foreach ($cols as $name => $ddl) {
        if (!Database::columnExists('base_ai_emp_task_leases', $name)) {
            $pdo->exec('ALTER TABLE base_ai_emp_task_leases ADD COLUMN ' . $name . ' ' . $ddl);
        }
    }
};
