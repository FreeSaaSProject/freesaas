<?php
declare(strict_types=1);

/**
 * Canonical multi-channel assistant history (web /assistant + messenger bots).
 * Keyed by staff user id — not by messenger chat id.
 */
final class AssistantDialog
{
    public const MAX_TURNS = 12;

    public static function tableReady(): bool
    {
        return Database::tableExists('base_assistant_dialog');
    }

    /**
     * @return list<array{role:string,content:string}>
     */
    public static function getHistory(int $userId): array
    {
        if ($userId < 1 || !self::tableReady()) {
            return [];
        }
        $st = Database::pdo()->prepare(
            'SELECT HISTORY_JSON FROM base_assistant_dialog WHERE ID_USER = ? LIMIT 1'
        );
        $st->execute([$userId]);
        $raw = (string)($st->fetchColumn() ?: '');
        if ($raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }
        return self::normalizeMessages($decoded);
    }

    /**
     * @param list<array{role:string,content:string}> $history
     */
    public static function saveHistory(int $userId, array $history): void
    {
        if ($userId < 1 || !self::tableReady()) {
            return;
        }
        $history = self::trim(self::normalizeMessages($history));
        $json = json_encode($history, JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            $json = '[]';
        }
        $now = time();
        $st = Database::pdo()->prepare(
            'INSERT INTO base_assistant_dialog (ID_USER, HISTORY_JSON, DTUPDATE)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE HISTORY_JSON = VALUES(HISTORY_JSON), DTUPDATE = VALUES(DTUPDATE)'
        );
        $st->execute([$userId, $json, $now]);
    }

    public static function clear(int $userId): void
    {
        if ($userId < 1 || !self::tableReady()) {
            return;
        }
        Database::pdo()->prepare('DELETE FROM base_assistant_dialog WHERE ID_USER = ?')->execute([$userId]);
    }

    /** Clear shared history and cancel pending write confirms. */
    public static function clearSession(int $userId): void
    {
        self::clear($userId);
        if (class_exists('PendingActionsRepository', false)) {
            PendingActionsRepository::cancelAllPendingForUser($userId);
        }
    }

    /**
     * @param mixed $raw
     * @return list<array{role:string,content:string}>
     */
    public static function normalizeMessages($raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $m) {
            if (!is_array($m)) {
                continue;
            }
            $role = trim((string)($m['role'] ?? ''));
            $content = trim((string)($m['content'] ?? ''));
            if (($role !== 'user' && $role !== 'assistant') || $content === '') {
                continue;
            }
            $row = ['role' => $role, 'content' => $content];
            foreach (['id', 'dt'] as $k) {
                if ((int)($m[$k] ?? 0) > 0) {
                    $row[$k] = (int)$m[$k];
                }
            }
            if ($role === 'assistant' && is_array($m['usage'] ?? null)) {
                $row['usage'] = self::usageBrief($m['usage']);
            }
            $blocks = $m['blocks'] ?? json_decode((string)($m['blocks_json'] ?? ''), true);
            if ($role === 'assistant' && is_array($blocks) && $blocks !== []) {
                $row['blocks'] = array_values(array_filter($blocks, 'is_array'));
            }
            $out[] = $row;
        }
        return $out;
    }

    /** The shared dialog for the page. @return list<array<string,mixed>> */
    public static function uiHistory(int $userId): array
    {
        return array_map(static function (array $m): array {
            if (isset($m['blocks'])) {
                $m['blocks'] = self::renderBlocks($m['blocks']);
            }

            return $m;
        }, self::getHistory($userId));
    }

    /**
     * Blocks of an answer as markup of the module that made them (hook `assistant.block.render`).
     *
     * @param list<array<string,mixed>> $blocks
     * @return list<array{html:string,assets:list<string>}> assets = scripts and styles the page may still have to load
     */
    public static function renderBlocks(array $blocks): array
    {
        $out = [];
        foreach ($blocks as $b) {
            $r = EventBus::emit('assistant.block.render', ['block' => $b, 'html' => '', 'assets' => '']);
            if (is_array($r) && (string)($r['html'] ?? '') !== '') {
                $out[] = ['html' => (string)$r['html'], 'assets' => Assets::urls((string)($r['assets'] ?? ''))];
            }
        }

        return $out;
    }

    /** How the latest blocks of the conversation were made, so "the same by weeks" works. @param list<array<string,mixed>> $history */
    public static function blocksForModel(array $history): string
    {
        $lines = [];
        foreach ($history as $m) {
            foreach ($m['blocks'] ?? [] as $b) {
                $json = (string)json_encode($b['args'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $lines[] = ($b['kind'] ?? '') . ' ' . mb_substr($json, 0, 1500, 'UTF-8');
            }
        }

        return $lines === [] ? '' : t('assistant.system_prompt.blocks') . "\n" . implode("\n", array_slice($lines, -3));
    }

    /** Time and tokens shown under an answer. @param array<string,mixed> $u @return array{ms:int,in:int,cached:int,out:int,calls:int,model:string} */
    public static function usageBrief(array $u): array
    {
        $out = [];
        foreach (['ms', 'in', 'cached', 'out', 'calls'] as $k) {
            $out[$k] = max(0, (int)($u[$k] ?? 0));
        }

        return $out + ['model' => mb_substr((string)($u['model'] ?? ''), 0, 80, 'UTF-8')];
    }

    /** Labels of that line for assistant.js. @return array<string,string> */
    public static function usageLabels(): array
    {
        $out = [];
        foreach (['sec', 'min', 'tok_in', 'tok_out', 'tok_cached', 'tokens', 'calls'] as $k) {
            $out[$k] = t('assistant.usage.' . $k);
        }

        return $out;
    }

    /**
     * @param list<array{role:string,content:string}> $history
     * @return list<array{role:string,content:string}>
     */
    public static function trim(array $history): array
    {
        $max = self::MAX_TURNS * 2;
        if (count($history) <= $max) {
            return $history;
        }
        return array_values(array_slice($history, -$max));
    }
}
