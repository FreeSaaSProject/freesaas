<?php
declare(strict_types=1);

/**
 * Advisor + layout notice when cabin ASR-DIA cannot take jobs.
 * Whisper fallback is in SpeakerService::preferAsrDiaForRecord().
 */
final class AsrDiaAdvisor
{
    /**
     * @param mixed $payload
     * @return mixed
     */
    public static function collect($payload)
    {
        if (!is_array($payload)) {
            return $payload;
        }
        $items = is_array($payload['items'] ?? null) ? $payload['items'] : [];
        try {
            foreach (self::items() as $it) {
                $items[] = $it;
            }
        } catch (Throwable $e) {
            error_log('[audio_diarize advisor] ' . $e->getMessage());
        }
        $payload['items'] = $items;
        return $payload;
    }

    /**
     * @param mixed $notices
     * @return mixed
     */
    public static function notices($notices)
    {
        if (!is_array($notices)) {
            $notices = [];
        }
        if (!Auth::check() || !(Auth::can('audio.view') || Auth::can('audio_diarize.view'))) {
            return $notices;
        }
        try {
            $down = self::downDetail();
            if ($down !== null) {
                $notices[] = [
                    'id' => 'audio_diarize.asr_dia_down',
                    'tone' => 'warn',
                    'href' => '/edge-hosts',
                    'title' => t('audio_diarize.notice.down.title'),
                    'short' => t('audio_diarize.notice.down.short'),
                ];
            }
        } catch (Throwable $e) {
            // ignore
        }
        return $notices;
    }

    /** @return list<array<string,mixed>> */
    private static function items(): array
    {
        $out = [];
        if (!class_exists('EdgeHosts', false) || EdgeHosts::forService('asr_dia') === []) {
            return $out;
        }
        $down = self::downDetail();
        if ($down !== null) {
            $out[] = [
                'id' => 'audio_diarize.asr_dia_down',
                'owner' => 'audio_diarize',
                'severity' => 'danger',
                'title' => t('audio_diarize.advisor.down.title'),
                'detail' => $down,
                'why' => t('audio_diarize.advisor.down.why'),
                'risk' => t('audio_diarize.advisor.down.risk'),
                'href' => '/edge-hosts',
            ];
        }
        require_once base_path('modules/audio_diarize/lib/AsrDiaRunsRepository.php');
        $fails = AsrDiaRunsRepository::recentCabinFailCount(time() - 86400);
        if ($fails >= 10) {
            $out[] = [
                'id' => 'audio_diarize.asr_dia_fails',
                'owner' => 'audio_diarize',
                'severity' => 'warn',
                'title' => t('audio_diarize.advisor.fails.title', ['n' => (string)$fails]),
                'detail' => t('audio_diarize.advisor.fails.detail'),
                'why' => t('audio_diarize.advisor.fails.why'),
                'risk' => t('audio_diarize.advisor.fails.risk'),
                'href' => '/audio/voice-profiles',
            ];
        }
        return $out;
    }

    private static function downDetail(): ?string
    {
        if (!class_exists('SpeakerService', false) || SpeakerService::asrDiaHostReady()) {
            return null;
        }
        if (!class_exists('EdgeHosts', false)) {
            return t('audio_diarize.advisor.down.detail');
        }
        foreach (EdgeHosts::forService('asr_dia') as $h) {
            $st = EdgeHosts::lastStatus($h, 'asr_dia');
            $err = trim((string)($st['last_error'] ?? ''));
            if ($err !== '') {
                return $err;
            }
        }
        return t('audio_diarize.advisor.down.detail');
    }
}
