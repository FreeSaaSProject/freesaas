<?php
declare(strict_types=1);

/** Long-term memory, portable skills (SKILL.md) and knowledge base. */
return static function (PDO $pdo): void {
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_ai_emp_memories (
            ID INT UNSIGNED NOT NULL AUTO_INCREMENT,
            EMPLOYEE_ID INT UNSIGNED NOT NULL DEFAULT 0,
            TITLE VARCHAR(255) NOT NULL DEFAULT '',
            BODY_MD MEDIUMTEXT NULL,
            MEMORY_TYPE VARCHAR(64) NOT NULL DEFAULT 'observation',
            TAGS_JSON TEXT NULL,
            TAGS_TEXT VARCHAR(500) NOT NULL DEFAULT '',
            IMPORTANCE TINYINT UNSIGNED NOT NULL DEFAULT 50,
            SOURCE_REF VARCHAR(255) NOT NULL DEFAULT '',
            CONFIDENCE VARCHAR(16) NOT NULL DEFAULT 'plausible',
            STATUS VARCHAR(16) NOT NULL DEFAULT 'active',
            IS_LOCKED TINYINT(1) NOT NULL DEFAULT 0,
            SUPERSEDED_BY_ID INT UNSIGNED NOT NULL DEFAULT 0,
            VERSION INT UNSIGNED NOT NULL DEFAULT 1,
            LAST_USED_AT INT UNSIGNED NOT NULL DEFAULT 0,
            CREATED_AT INT UNSIGNED NOT NULL DEFAULT 0,
            UPDATED_AT INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (ID),
            KEY idx_ai_emp_mem_emp (EMPLOYEE_ID, STATUS, IMPORTANCE),
            FULLTEXT KEY ft_ai_emp_mem (TITLE, BODY_MD, TAGS_TEXT)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_ai_emp_memory_links (
            ID INT UNSIGNED NOT NULL AUTO_INCREMENT,
            MEMORY_ID INT UNSIGNED NOT NULL DEFAULT 0,
            TARGET_TYPE VARCHAR(32) NOT NULL DEFAULT 'custom',
            TARGET_ID INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (ID),
            UNIQUE KEY uq_ai_emp_mem_link (MEMORY_ID, TARGET_TYPE, TARGET_ID),
            KEY idx_ai_emp_mem_target (TARGET_TYPE, TARGET_ID)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_ai_emp_skills (
            ID INT UNSIGNED NOT NULL AUTO_INCREMENT,
            EMPLOYEE_ID INT UNSIGNED NOT NULL DEFAULT 0,
            SLUG VARCHAR(96) NOT NULL DEFAULT '',
            TITLE VARCHAR(255) NOT NULL DEFAULT '',
            DESCRIPTION VARCHAR(500) NOT NULL DEFAULT '',
            PURPOSE TEXT NULL,
            APPLIES_WHEN TEXT NULL,
            REQUIRED_TOOLS_JSON TEXT NULL,
            BODY_MD MEDIUMTEXT NULL,
            VERSION INT UNSIGNED NOT NULL DEFAULT 1,
            SOURCE VARCHAR(16) NOT NULL DEFAULT 'manager',
            STATUS VARCHAR(16) NOT NULL DEFAULT 'active',
            IS_LOCKED TINYINT(1) NOT NULL DEFAULT 0,
            CREATED_AT INT UNSIGNED NOT NULL DEFAULT 0,
            UPDATED_AT INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (ID),
            UNIQUE KEY uq_ai_emp_skill_slug (EMPLOYEE_ID, SLUG),
            FULLTEXT KEY ft_ai_emp_skill (TITLE, DESCRIPTION, PURPOSE, BODY_MD)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_ai_emp_kb_items (
            ID INT UNSIGNED NOT NULL AUTO_INCREMENT,
            EMPLOYEE_ID INT UNSIGNED NOT NULL DEFAULT 0,
            CATEGORY VARCHAR(64) NOT NULL DEFAULT '',
            TITLE VARCHAR(255) NOT NULL DEFAULT '',
            TAGS_JSON TEXT NULL,
            TAGS_TEXT VARCHAR(500) NOT NULL DEFAULT '',
            CONTENT_MD MEDIUMTEXT NULL,
            EXTERNAL_URL VARCHAR(500) NOT NULL DEFAULT '',
            REF_TYPE VARCHAR(16) NOT NULL DEFAULT 'none',
            REF_ID INT UNSIGNED NOT NULL DEFAULT 0,
            VERSION INT UNSIGNED NOT NULL DEFAULT 1,
            ENABLED TINYINT(1) NOT NULL DEFAULT 1,
            CREATED_AT INT UNSIGNED NOT NULL DEFAULT 0,
            UPDATED_AT INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (ID),
            KEY idx_ai_emp_kb_emp (EMPLOYEE_ID, ENABLED),
            FULLTEXT KEY ft_ai_emp_kb (TITLE, CATEGORY, TAGS_TEXT, CONTENT_MD)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_ai_emp_kb_bindings (
            ID INT UNSIGNED NOT NULL AUTO_INCREMENT,
            KB_ITEM_ID INT UNSIGNED NOT NULL DEFAULT 0,
            EMPLOYEE_ID INT UNSIGNED NOT NULL DEFAULT 0,
            CREATED_AT INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (ID),
            UNIQUE KEY uq_ai_emp_kb_bind (KB_ITEM_ID, EMPLOYEE_ID),
            KEY idx_ai_emp_kb_bind_emp (EMPLOYEE_ID)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
};
