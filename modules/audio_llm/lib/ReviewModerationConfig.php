<?php
declare(strict_types=1);

/**
 * Moderator-assistant prompts ([audio_llm] in cfg/modules/audio_llm.ini).
 * Multi-line values are stored as a single line with \n escapes (Config::set is raw).
 */
final class ReviewModerationConfig
{
    public const MAX_PENDING = 40;

    public static function systemPrompt(): string
    {
        $raw = self::decode((string)Config::get('audio_llm', 'moderation_system_prompt', ''));
        $raw = trim($raw);
        return $raw !== '' ? $raw : self::defaultSystemPrompt();
    }

    public static function userPrompt(): string
    {
        $raw = self::decode((string)Config::get('audio_llm', 'moderation_user_prompt', ''));
        $raw = trim($raw);
        return $raw !== '' ? $raw : self::defaultUserPrompt();
    }

    /** Raw stored values for settings textarea (empty = using defaults). */
    public static function storedSystemPrompt(): string
    {
        return self::decode((string)Config::get('audio_llm', 'moderation_system_prompt', ''));
    }

    public static function storedUserPrompt(): string
    {
        return self::decode((string)Config::get('audio_llm', 'moderation_user_prompt', ''));
    }

    public static function save(string $system, string $user): void
    {
        $system = trim($system);
        $user = trim($user);
        // Built-in text in any language → store empty so future updates and the language switch apply.
        if (self::isDefault($system, 'audio_llm.prompt.moderation_system')) {
            $system = '';
        }
        if (self::isDefault($user, 'audio_llm.prompt.moderation_user')) {
            $user = '';
        }
        Config::set('audio_llm', 'moderation_system_prompt', self::encode($system));
        Config::set('audio_llm', 'moderation_user_prompt', self::encode($user));
    }

    /**
     * @param array{employee_name?:string,date?:string,transcripts?:string} $vars
     */
    public static function applyUserTemplate(string $template, array $vars): string
    {
        return str_replace(
            ['{employee_name}', '{date}', '{transcripts}'],
            [
                (string)($vars['employee_name'] ?? ''),
                (string)($vars['date'] ?? ''),
                (string)($vars['transcripts'] ?? ''),
            ],
            $template
        );
    }

    public static function defaultSystemPrompt(): string
    {
        return t('audio_llm.prompt.moderation_system');
    }

    /** Placeholders {employee_name}, {date}, {transcripts} are filled by applyUserTemplate(). */
    public static function defaultUserPrompt(): string
    {
        return t('audio_llm.prompt.moderation_user');
    }

    private static function isDefault(string $text, string $key): bool
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);

        return $text === '' || in_array($text, I18n::texts($key), true);
    }

    private static function encode(string $value): string
    {
        return str_replace(["\r\n", "\r", "\n"], '\n', $value);
    }

    private static function decode(string $value): string
    {
        return str_replace('\n', "\n", $value);
    }
}
