<?php
declare(strict_types=1);

return [
    'asr.module.name' => 'ASR / speech recognition',
    'asr.module.description' => 'Voice queue and shared Whisper worker token (no cabin analytics or shifts).',
    'asr.module.summary' => 'Enable for voice transcription (bots / external Whisper). Core only. Soft bots. Does not pull audio/workweeks.',
    'asr.perm.view' => 'ASR (status)',
    'asr.bot.voice.help' => '🎙️ Voice transcription

Send a voice message, audio or video (round video too) in this chat — it will be queued for Whisper and the text will come back here with MM:SS timecodes, one line per phrase.

Worker: GET/POST /asr/voice-transcribe/worker (X-Audio-Token).',
    'asr.bot.voice.accepted' => 'Voice accepted. Transcribing… Job: {id}',
    'asr.bot.voice.enqueue_fail' => 'Could not queue the voice message. Try again.',
    'asr.bot.voice.result' => '📝 Transcript (Job: {id})',
    'asr.bot.voice.err' => '❌ Recognition error (Job: {id}): {error}',
    'asr.bot.voice.empty' => '🤷 No speech recognized (Job: {id}).',
    'asr.bot.voice.too_large' => 'File is too large. Telegram only gives the bot up to 20 MB — send the video in Max (up to 300 MB) or compress it.',
    'asr.bot.voice.download_fail' => 'Could not download the audio from the messenger. Please send it again.',
    'asr.cron.voice_retention' => 'Voice queue cleanup (retention)',
    'asr.setup.step.config' => 'Copy or fill module settings (cfg/modules/asr.ini).',
    'asr.setup.step.config_help' => 'Open settings and enter required values (tokens, endpoints).',
    'asr.setup.ask.config' => 'Open settings and enter required values (tokens, endpoints).',
    'asr.setup.choice.open' => 'Open settings',
    'asr.disk.root' => 'Voice transcribe temp',
    'asr.disk.hint' => 'ASR temp files',
];
