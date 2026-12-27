<?php
declare(strict_types=1);

/**
 * Rejects secrets in memory and skills (passwords, API keys, bearer tokens, private keys).
 * Conservative pattern list: false positives are preferable to stored credentials.
 */
final class AiEmpSecretGuard
{
    /** @var list<string> */
    private const PATTERNS = [
        '/-----BEGIN [A-Z ]*PRIVATE KEY-----/',
        '/\bBearer\s+[A-Za-z0-9\-._~+\/]{16,}/i',
        '/\bsk-[A-Za-z0-9_-]{16,}/',
        '/\bgh[pousr]_[A-Za-z0-9]{20,}/',
        '/\bAKIA[0-9A-Z]{16}\b/',
        '/\bxox[baprs]-[A-Za-z0-9-]{10,}/',
        '/\bfsae_[a-f0-9]{24,}/',
        '/\beyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}/',
        '/(?:password|passwd|pwd|secret|api[_\- ]?key|token)\s*[:=]\s*\S{4,}/iu',
    ];

    /**
     * @param array<int,string|null> $fields
     * @throws AiEmpException secret_detected
     */
    public static function assertClean(array $fields): void
    {
        foreach ($fields as $text) {
            if (!is_string($text) || $text === '') {
                continue;
            }
            $named = '/' . I18n::wordsRe('ai_employees.words.secret') . '\s*[:：=]\s*\S{4,}/iu';
            foreach ([...self::PATTERNS, $named] as $re) {
                if (preg_match($re, $text) === 1) {
                    throw new AiEmpException('secret_detected', 422);
                }
            }
        }
    }
}
