<?php
declare(strict_types=1);

/**
 * Move AI employee task tickets into the system archive folder.
 *
 * @return array{ok:bool,folder_id:int,moved:int,message:string}
 */
return static function (): array {
    if (!class_exists('NewsRepository', false)) {
        return ['ok' => false, 'folder_id' => 0, 'moved' => 0, 'message' => 'NewsRepository missing'];
    }
    if (!Database::tableExists('base_ai_emp_task_leases')) {
        return ['ok' => true, 'folder_id' => 0, 'moved' => 0, 'message' => 'no leases table — skip'];
    }
    $folderId = NewsRepository::ensureSystemArchiveFolder('ai_employees');
    if ($folderId < 1) {
        return ['ok' => false, 'folder_id' => 0, 'moved' => 0, 'message' => 'folder failed'];
    }
    $ids = [];
    $st = Database::pdo()->query('SELECT DISTINCT NEWS_ID FROM base_ai_emp_task_leases WHERE NEWS_ID > 0');
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) {
        $ids[] = (int)$id;
    }
    $moved = NewsRepository::moveIntoArchiveFolder($ids, $folderId);
    return [
        'ok' => true,
        'folder_id' => $folderId,
        'moved' => $moved,
        'message' => 'moved=' . $moved . ' folder=' . $folderId,
    ];
};
