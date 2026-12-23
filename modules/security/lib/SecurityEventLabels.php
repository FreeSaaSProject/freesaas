<?php
declare(strict_types=1);

/**
 * Human labels for journal event types.
 * Lookup is only `security.event.<type>`. The module that emits a type
 * stores that key in its own lang files; security stores the types it records.
 */
final class SecurityEventLabels
{
    public static function label(string $type): string
    {
        $type = trim($type);
        if ($type === '') {
            return '';
        }
        $key = 'security.event.' . $type;
        $text = t($key);

        return $text !== $key ? $text : $type;
    }
}
