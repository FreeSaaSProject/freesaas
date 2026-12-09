<?php
declare(strict_types=1);

final class SocialPolicyRepository
{
    /** @return array<string,string> */
    public static function get(): array
    {
        $empty = [
            'audience' => '',
            'topics' => '',
            'tone' => '',
            'allow_phrases' => '',
            'deny_phrases' => '',
            'content_limits' => '',
            'length_hints' => '',
            'link_hashtag_cta' => '',
        ];
        if (!Database::tableExists('base_social_policy')) {
            return $empty;
        }
        $st = Database::pdo()->query(
            'SELECT AUDIENCE AS audience, TOPICS AS topics, TONE AS tone,
                    ALLOW_PHRASES AS allow_phrases, DENY_PHRASES AS deny_phrases,
                    CONTENT_LIMITS AS content_limits, LENGTH_HINTS AS length_hints,
                    LINK_HASHTAG_CTA AS link_hashtag_cta
             FROM base_social_policy ORDER BY ID ASC LIMIT 1'
        );
        $row = $st ? $st->fetch(PDO::FETCH_ASSOC) : false;
        if (!$row) {
            return $empty;
        }
        foreach ($empty as $k => $_) {
            $empty[$k] = (string)($row[$k] ?? '');
        }

        return $empty;
    }

    /** @param array<string,string> $data */
    public static function save(array $data): void
    {
        if (!Database::tableExists('base_social_policy')) {
            return;
        }
        $fields = [
            'audience' => (string)($data['audience'] ?? ''),
            'topics' => (string)($data['topics'] ?? ''),
            'tone' => (string)($data['tone'] ?? ''),
            'allow_phrases' => (string)($data['allow_phrases'] ?? ''),
            'deny_phrases' => (string)($data['deny_phrases'] ?? ''),
            'content_limits' => (string)($data['content_limits'] ?? ''),
            'length_hints' => (string)($data['length_hints'] ?? ''),
            'link_hashtag_cta' => (string)($data['link_hashtag_cta'] ?? ''),
        ];
        $pdo = Database::pdo();
        $id = (int)$pdo->query('SELECT ID FROM base_social_policy ORDER BY ID ASC LIMIT 1')->fetchColumn();
        if ($id < 1) {
            $pdo->prepare(
                'INSERT INTO base_social_policy
                    (AUDIENCE, TOPICS, TONE, ALLOW_PHRASES, DENY_PHRASES, CONTENT_LIMITS, LENGTH_HINTS, LINK_HASHTAG_CTA, DT_UPDATE)
                 VALUES (?,?,?,?,?,?,?,?,?)'
            )->execute([
                $fields['audience'], $fields['topics'], $fields['tone'], $fields['allow_phrases'],
                $fields['deny_phrases'], $fields['content_limits'], $fields['length_hints'],
                $fields['link_hashtag_cta'], time(),
            ]);
        } else {
            $pdo->prepare(
                'UPDATE base_social_policy SET
                    AUDIENCE=?, TOPICS=?, TONE=?, ALLOW_PHRASES=?, DENY_PHRASES=?,
                    CONTENT_LIMITS=?, LENGTH_HINTS=?, LINK_HASHTAG_CTA=?, DT_UPDATE=?
                 WHERE ID=?'
            )->execute([
                $fields['audience'], $fields['topics'], $fields['tone'], $fields['allow_phrases'],
                $fields['deny_phrases'], $fields['content_limits'], $fields['length_hints'],
                $fields['link_hashtag_cta'], time(), $id,
            ]);
        }
        SocialJournal::log('policy.save', 'policy', 1, []);
    }

    /**
     * Module policy merged with optional channel override text.
     *
     * @return array<string,mixed>
     */
    public static function effective(?int $channelId = null): array
    {
        $base = self::get();
        $override = '';
        if ($channelId !== null && $channelId > 0 && class_exists('SocialChannelsRepository', false)) {
            $ch = SocialChannelsRepository::find($channelId);
            if ($ch !== null) {
                $override = (string)($ch['policy_override'] ?? '');
            }
        }

        return [
            'module' => $base,
            'channel_override' => $override,
            'instructions' => self::formatInstructions($base, $override),
        ];
    }

    /** @param array<string,string> $base */
    public static function formatInstructions(array $base, string $override): string
    {
        $parts = [];
        $labels = [
            'audience' => 'Audience',
            'topics' => 'Topics',
            'tone' => 'Tone',
            'allow_phrases' => 'Allowed phrases',
            'deny_phrases' => 'Forbidden phrases',
            'content_limits' => 'Content limits',
            'length_hints' => 'Length',
            'link_hashtag_cta' => 'Links / hashtags / CTA',
        ];
        foreach ($labels as $k => $label) {
            $v = trim((string)($base[$k] ?? ''));
            if ($v !== '') {
                $parts[] = $label . ":\n" . $v;
            }
        }
        $override = trim($override);
        if ($override !== '') {
            $parts[] = "Channel override:\n" . $override;
        }

        return implode("\n\n", $parts);
    }
}
