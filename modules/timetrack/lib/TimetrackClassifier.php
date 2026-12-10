<?php
declare(strict_types=1);

final class TimetrackClassifier
{
    /**
     * Parse "Project: Work title" prefix before first colon.
     *
     * @return array{prefix:string, work_title:string}
     */
    public static function parseTitle(string $title): array
    {
        $t = trim($title);
        if ($t === '') {
            return ['prefix' => '', 'work_title' => ''];
        }
        $pos = strpos($t, ':');
        if ($pos === false) {
            return ['prefix' => '', 'work_title' => $t];
        }
        $prefix = trim(substr($t, 0, $pos));
        $work = trim(substr($t, $pos + 1));
        return ['prefix' => $prefix, 'work_title' => $work];
    }

    /**
     * Classify a chat row by title prefix ("Project: Work") or workspace folder rules.
     * Respects BINDING_CONFIRMED=1 (manual/MCP override).
     */
    public static function classifyChat(int $chatId): void
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT * FROM base_timetrack_chats WHERE ID = ? LIMIT 1');
        $stmt->execute([$chatId]);
        $chat = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($chat)) {
            return;
        }
        if ((int)$chat['BINDING_CONFIRMED'] === 1 || (int)$chat['EXCLUDED'] === 1) {
            return;
        }

        $title = trim((string)($chat['CURRENT_TITLE'] ?? ''));
        $workspace = rtrim(trim((string)($chat['WORKSPACE_PATH'] ?? '')), '/\\');
        $parsed = self::parseTitle($title);

        $projectId = 0;
        $method = '';
        $workTitle = $parsed['work_title'];
        $needsReview = 0;
        $reason = '';

        if ($parsed['prefix'] !== '') {
            $matches = ProjectsRepository::matchActiveByNameOrAlias($parsed['prefix']);
            if (count($matches) === 1) {
                $projectId = (int)$matches[0]['ID'];
                $method = 'title';
            } elseif (count($matches) > 1) {
                $needsReview = 1;
                $reason = 'ambiguous_prefix:' . $parsed['prefix'];
            } else {
                $needsReview = 1;
                $reason = 'unknown_prefix:' . $parsed['prefix'];
            }
        } elseif ($title !== '') {
            // Also allow exact full-title match (e.g. chat named "FS Бердникова" without a colon).
            $fullMatches = ProjectsRepository::matchActiveByNameOrAlias($title);
            if (count($fullMatches) === 1) {
                $projectId = (int)$fullMatches[0]['ID'];
                $method = 'title';
            } elseif (count($fullMatches) > 1) {
                $needsReview = 1;
                $reason = 'ambiguous_prefix:' . $title;
            }
        }

        if ($projectId === 0 && $workspace !== '') {
            $folderMatches = self::matchByFolder($workspace);
            if (count($folderMatches) === 1) {
                $projectId = $folderMatches[0];
                $method = 'folder';
                $needsReview = 0;
                $reason = '';
            } elseif (count($folderMatches) > 1) {
                $needsReview = 1;
                $reason = 'ambiguous_folder';
            }
        }

        if ($projectId === 0 && $needsReview === 0) {
            $needsReview = 1;
            $reason = $title === '' ? 'no_title' : 'no_project_prefix';
        }

        $now = gmdate('Y-m-d H:i:s');
        $upd = $pdo->prepare(
            'UPDATE base_timetrack_chats
             SET CURRENT_PROJECT_ID = ?, CURRENT_WORK_TITLE = ?, BINDING_METHOD = ?, NEEDS_REVIEW = ?, REVIEW_REASON = ?, UPDATED_AT = ?
             WHERE ID = ?'
        );
        $upd->execute([$projectId, mb_substr($workTitle, 0, 255, 'UTF-8'), $method, $needsReview, mb_substr($reason, 0, 120, 'UTF-8'), $now, $chatId]);

        if ($projectId > 0) {
            // Retroactively assign unassigned auto entries of this chat and clear their review flag.
            $pdo->prepare(
                "UPDATE base_timetrack_entries
                 SET PROJECT_ID = ?, NEEDS_REVIEW = 0, REVIEW_REASON = '', UPDATED_AT = ?
                 WHERE CHAT_ID = ? AND PROJECT_ID = 0 AND IS_MANUAL_OVERRIDE = 0"
            )->execute([$projectId, $now, $chatId]);
        }
    }

    /**
     * Manual or MCP binding of a chat to a project (sets BINDING_CONFIRMED=1).
     */
    public static function bindChat(int $chatId, int $projectId, string $workTitle = '', string $method = 'manual'): void
    {
        $pdo = Database::pdo();
        $now = gmdate('Y-m-d H:i:s');
        $upd = $pdo->prepare(
            "UPDATE base_timetrack_chats
             SET CURRENT_PROJECT_ID = ?,
                 CURRENT_WORK_TITLE = CASE WHEN ? <> '' THEN ? ELSE CURRENT_WORK_TITLE END,
                 BINDING_METHOD = ?,
                 BINDING_CONFIRMED = 1,
                 NEEDS_REVIEW = 0,
                 REVIEW_REASON = '',
                 UPDATED_AT = ?
             WHERE ID = ?"
        );
        $wt = mb_substr(trim($workTitle), 0, 255, 'UTF-8');
        $upd->execute([$projectId, $wt, $wt, $method, $now, $chatId]);

        // Update auto entries of this chat that are not manually overridden.
        $pdo->prepare(
            "UPDATE base_timetrack_entries
             SET PROJECT_ID = ?, NEEDS_REVIEW = 0, REVIEW_REASON = '', UPDATED_AT = ?
             WHERE CHAT_ID = ? AND IS_MANUAL_OVERRIDE = 0"
        )->execute([$projectId, $now, $chatId]);
    }

    /**
     * @return list<int> matching active project IDs
     */
    private static function matchByFolder(string $workspacePath): array
    {
        $allRules = TimetrackConfig::listAllFolderRules();
        $bestLen = 0;
        $matched = [];
        $normWs = strtolower($workspacePath);
        foreach ($allRules as $pid => $rules) {
            $proj = ProjectsRepository::find($pid);
            if ($proj === null || (string)$proj['STATUS'] !== 'active') {
                continue;
            }
            foreach ($rules as $rule) {
                $r = strtolower(rtrim($rule, '/\\'));
                if ($r === '') {
                    continue;
                }
                if ($normWs === $r || strpos($normWs, $r . '/') === 0 || strpos($normWs, $r . '\\') === 0) {
                    $len = strlen($r);
                    if ($len > $bestLen) {
                        $bestLen = $len;
                        $matched = [$pid];
                    } elseif ($len === $bestLen && !in_array($pid, $matched, true)) {
                        $matched[] = $pid;
                    }
                }
            }
        }
        return $matched;
    }
}
