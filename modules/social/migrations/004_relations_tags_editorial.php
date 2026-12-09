<?php
declare(strict_types=1);

/**
 * Material relations, internal tag dictionary (M2N), extra editorial fields.
 * Seed empty MATERIAL_KIND → source; migrate TAGS_JSON into dictionary links.
 */
return static function (PDO $pdo): void {
    $cols = [
        'EDITORIAL_SCORE' => 'SMALLINT NOT NULL DEFAULT 0',
        'FACT_STATUS' => "VARCHAR(32) NOT NULL DEFAULT ''",
        'EXPERIENCE_AT' => 'INT UNSIGNED NOT NULL DEFAULT 0',
        'LAST_VERIFIED_AT' => 'INT UNSIGNED NOT NULL DEFAULT 0',
    ];
    foreach ($cols as $name => $ddl) {
        $st = $pdo->query(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'base_social_materials'
               AND COLUMN_NAME = " . $pdo->quote($name)
        );
        if ($st && (int)$st->fetchColumn() === 0) {
            $pdo->exec('ALTER TABLE `base_social_materials` ADD COLUMN `' . $name . '` ' . $ddl);
        }
    }

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_social_material_tags` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `NAME` VARCHAR(128) NOT NULL DEFAULT '',
            `SLUG` VARCHAR(128) NOT NULL DEFAULT '',
            `TAG_TYPE` VARCHAR(32) NOT NULL DEFAULT 'other',
            `NOTES` TEXT NULL,
            `DT_CREATE` INT UNSIGNED NOT NULL DEFAULT 0,
            `DT_UPDATE` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`ID`),
            UNIQUE KEY `uq_social_mat_tag_slug` (`SLUG`),
            INDEX (`TAG_TYPE`, `NAME`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_social_material_tag_links` (
            `MATERIAL_ID` INT UNSIGNED NOT NULL DEFAULT 0,
            `TAG_ID` INT UNSIGNED NOT NULL DEFAULT 0,
            `DT_CREATE` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`MATERIAL_ID`, `TAG_ID`),
            INDEX (`TAG_ID`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_social_material_relations` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `SOURCE_MATERIAL_ID` INT UNSIGNED NOT NULL DEFAULT 0,
            `TARGET_MATERIAL_ID` INT UNSIGNED NOT NULL DEFAULT 0,
            `RELATION_TYPE` VARCHAR(32) NOT NULL DEFAULT 'related',
            `NOTES` TEXT NULL,
            `DT_CREATE` INT UNSIGNED NOT NULL DEFAULT 0,
            `CREATED_BY` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`ID`),
            UNIQUE KEY `uq_social_mat_rel` (`SOURCE_MATERIAL_ID`, `TARGET_MATERIAL_ID`, `RELATION_TYPE`),
            INDEX (`TARGET_MATERIAL_ID`, `RELATION_TYPE`),
            INDEX (`RELATION_TYPE`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    // Existing ideas without kind → source (do not invent summaries / editorial metadata).
    $hasKind = $pdo->query(
        "SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'base_social_materials'
           AND COLUMN_NAME = 'MATERIAL_KIND'"
    );
    if ($hasKind && (int)$hasKind->fetchColumn() > 0) {
        $pdo->exec("UPDATE `base_social_materials` SET `MATERIAL_KIND` = 'source' WHERE `MATERIAL_KIND` = '' OR `MATERIAL_KIND` IS NULL");
    }

    // Migrate free-text TAGS_JSON into dictionary + links (idempotent).
    $hasTagsJson = $pdo->query(
        "SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'base_social_materials'
           AND COLUMN_NAME = 'TAGS_JSON'"
    );
    if ($hasTagsJson && (int)$hasTagsJson->fetchColumn() > 0) {
        $st = $pdo->query(
            "SELECT ID, TAGS_JSON FROM base_social_materials
             WHERE TAGS_JSON IS NOT NULL AND TAGS_JSON <> ''"
        );
        $findTag = $pdo->prepare('SELECT ID FROM base_social_material_tags WHERE SLUG = ? LIMIT 1');
        $insTag = $pdo->prepare(
            'INSERT INTO base_social_material_tags (NAME, SLUG, TAG_TYPE, NOTES, DT_CREATE, DT_UPDATE)
             VALUES (?,?,?,?,?,?)'
        );
        $insLink = $pdo->prepare(
            'INSERT IGNORE INTO base_social_material_tag_links (MATERIAL_ID, TAG_ID, DT_CREATE) VALUES (?,?,?)'
        );
        $now = time();
        while ($st && ($row = $st->fetch(PDO::FETCH_ASSOC))) {
            $mid = (int)$row['ID'];
            $raw = (string)($row['TAGS_JSON'] ?? '');
            $decoded = json_decode($raw, true);
            $names = [];
            if (is_array($decoded)) {
                foreach ($decoded as $t) {
                    $t = trim((string)$t);
                    if ($t !== '') {
                        $names[] = $t;
                    }
                }
            } else {
                foreach (preg_split('/[,;\n]+/', $raw) ?: [] as $t) {
                    $t = trim((string)$t);
                    if ($t !== '') {
                        $names[] = $t;
                    }
                }
            }
            foreach ($names as $name) {
                $slug = strtolower(preg_replace('/[^a-z0-9а-яё\-]+/ui', '-', $name) ?? '');
                $slug = trim(preg_replace('/-+/', '-', $slug) ?? $slug, '-');
                if ($slug === '') {
                    $slug = 'tag-' . substr(sha1($name), 0, 8);
                }
                $slug = substr($slug, 0, 128);
                $findTag->execute([$slug]);
                $tid = (int)$findTag->fetchColumn();
                if ($tid < 1) {
                    $insTag->execute([substr($name, 0, 128), $slug, 'other', null, $now, $now]);
                    $tid = (int)$pdo->lastInsertId();
                }
                if ($tid > 0) {
                    $insLink->execute([$mid, $tid, $now]);
                }
            }
        }
    }
};
