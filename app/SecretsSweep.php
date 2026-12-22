<?php
declare(strict_types=1);

/**
 * Inventory and one-shot migration of stored credentials to/from sealed form (CLI `secrets …`).
 * Scans cfg ini keys that look like credentials and the DB columns modules declare in `data.sealed`.
 * Nothing is changed without `$apply`; a row/key whose sealed form does not open back to the same value
 * is never written; an unreadable sealed value is never overwritten.
 */
final class SecretsSweep
{
    /**
     * @return array<string,mixed>
     */
    public static function run(bool $seal, bool $apply): array
    {
        $out = [
            'mode' => $seal ? 'seal' : 'unseal',
            'applied' => $apply,
            'ini' => ['total' => 0, 'sealed' => 0, 'plain' => 0, 'changed' => [], 'failed' => []],
            'db' => [],
        ];
        foreach (Config::secretKeys() as $k) {
            $out['ini']['total']++;
            $out['ini'][$k['sealed'] ? 'sealed' : 'plain']++;
            if ($k['sealed'] === $seal) {
                continue;
            }
            $ref = $k['section'] . '.' . $k['key'];
            if ($apply) {
                try {
                    if (Config::sealKey($k['section'], $k['key'], $seal)) {
                        $out['ini']['changed'][] = $ref;
                    }
                } catch (Throwable $e) {
                    $out['ini']['failed'][] = $ref . ': ' . $e->getMessage();
                }
            } else {
                $out['ini']['changed'][] = $ref;
            }
        }
        foreach (Secrets::dbColumns() as $table => $cols) {
            if (!Database::tableExists($table)) {
                continue;
            }
            foreach ($cols as $col) {
                if (Database::columnExists($table, $col)) {
                    $out['db'][$table . '.' . $col] = self::column($table, $col, $seal, $apply);
                }
            }
        }
        return $out;
    }

    /** Counts only (no changes): what is sealed, plain or unreadable. */
    public static function inventory(): array
    {
        $r = self::run(true, false);
        $db = [];
        foreach ($r['db'] as $ref => $row) {
            $db[$ref] = ['rows' => $row['rows'], 'sealed' => $row['sealed'], 'plain' => $row['plain'], 'unreadable' => $row['unreadable']];
        }
        return ['ini' => ['total' => $r['ini']['total'], 'sealed' => $r['ini']['sealed'], 'plain' => $r['ini']['plain']], 'db' => $db];
    }

    /**
     * One column; public for tests.
     *
     * @return array{rows:int,sealed:int,plain:int,unreadable:int,changed:int,too_long:int,failed:int,no_pk:bool}
     */
    public static function column(string $table, string $col, bool $seal, bool $apply): array
    {
        $r = ['rows' => 0, 'sealed' => 0, 'plain' => 0, 'unreadable' => 0, 'changed' => 0, 'too_long' => 0, 'failed' => 0, 'no_pk' => false];
        $pdo = Database::pdo();
        $pk = $pdo->query("SHOW KEYS FROM `{$table}` WHERE Key_name = 'PRIMARY'")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if (count($pk) !== 1) {
            $r['no_pk'] = true;
            return $r;
        }
        $pkCol = (string)$pk[0]['Column_name'];
        $max = self::columnMax($table, $col);
        $ctx = Secrets::dbContext($table, $col);
        $st = $pdo->query("SELECT `{$pkCol}` AS pk, `{$col}` AS v FROM `{$table}` WHERE `{$col}` IS NOT NULL AND `{$col}` <> ''");
        $update = $pdo->prepare("UPDATE `{$table}` SET `{$col}` = ? WHERE `{$pkCol}` = ?");
        foreach ($st ? $st->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
            $r['rows']++;
            $stored = (string)$row['v'];
            $isSealed = Secrets::isSealed($stored);
            $plain = $isSealed ? Secrets::open($stored, $ctx) : $stored;
            if ($isSealed && $plain === '') {
                $r['unreadable']++;
                continue;
            }
            $r[$isSealed ? 'sealed' : 'plain']++;
            if ($isSealed === $seal) {
                continue;
            }
            try {
                if (!$apply) {
                    // Dry run never creates the key: estimate the envelope size instead of sealing.
                    if ($seal && $max > 0 && 60 + (int)ceil((strlen($plain) + 40) * 4 / 3) > $max) {
                        $r['too_long']++;
                        continue;
                    }
                    $r['changed']++;
                    continue;
                }
                $new = $seal ? Secrets::seal($plain, $ctx) : $plain;
                if ($max > 0 && strlen($new) > $max) {
                    $r['too_long']++;
                    continue;
                }
                if ($seal && Secrets::open($new, $ctx) !== $plain) {
                    $r['failed']++;
                    continue;
                }
                $update->execute([$new, $row['pk']]);
                $r['changed']++;
            } catch (Throwable $e) {
                $r['failed']++;
            }
        }
        return $r;
    }

    private static function columnMax(string $table, string $col): int
    {
        $st = Database::pdo()->prepare(
            'SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1'
        );
        $st->execute([$table, $col]);
        return (int)$st->fetchColumn();
    }
}
