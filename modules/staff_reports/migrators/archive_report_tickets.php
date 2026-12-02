<?php
declare(strict_types=1);

/**
 * Move staff quality report standing tickets into the system archive folder.
 *
 * @return array{ok:bool,folder_id:int,moved:int,message:string}
 */
return static function (): array {
    if (!class_exists('NewsRepository', false) || !Database::tableExists('base_news')) {
        return ['ok' => false, 'folder_id' => 0, 'moved' => 0, 'message' => 'missing deps'];
    }
    $folderId = NewsRepository::ensureSystemArchiveFolder('staff_reports');
    if ($folderId < 1) {
        return ['ok' => false, 'folder_id' => 0, 'moved' => 0, 'message' => 'folder failed'];
    }
    $st = Database::pdo()->query(
        "SELECT ID FROM base_news
         WHERE TYPE = 2 AND HAS_CHILDREN = 0 AND DISABLED = 0
           AND (NAME LIKE '[Отчеты:%' OR NAME LIKE '[Reports:%')"
    );
    $ids = [];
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
