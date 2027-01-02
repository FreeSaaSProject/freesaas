<?php
declare(strict_types=1);

return [
    'asr.module.name' => 'ASR / 语音识别',
    'asr.module.description' => '语音队列和共享的 Whisper worker 令牌（不含房间分析或班次）。',
    'asr.module.summary' => '启用后可进行语音转写（bots / 外部 Whisper）。仅依赖 core。可选 bots。不会拉取 audio/workweeks。',
    'asr.perm.view' => 'ASR（状态）',
    'asr.bot.voice.help' => '🎙️ 语音转写

在此聊天中发送语音消息、音频或视频（包括圆形视频），系统会将其加入 Whisper 队列，文字结果将回到这里，带 MM:SS 时间码，每句一行。

Worker: GET/POST /asr/voice-transcribe/worker (X-Audio-Token).',
    'asr.bot.voice.accepted' => '语音已接收。正在转写… 任务：{id}',
    'asr.bot.voice.enqueue_fail' => '无法将语音消息加入队列。请重试。',
    'asr.bot.voice.result' => '📝 转写文本（任务：{id}）',
    'asr.bot.voice.err' => '❌ 识别错误（任务：{id}）：{error}',
    'asr.bot.voice.empty' => '🤷 未识别到语音（任务：{id}）。',
    'asr.bot.voice.too_large' => '文件太大。Telegram 仅允许机器人接收最大 20 MB——请在 Max 中发送视频（最大 300 MB）或进行压缩。',
    'asr.bot.voice.download_fail' => '无法从即时通讯软件下载音频。请重新发送。',
    'asr.cron.voice_retention' => '语音队列清理（保留期）',
    'asr.setup.step.config' => '复制或填写模块设置（cfg/modules/asr.ini）。',
    'asr.setup.step.config_help' => '打开设置并填写必需的值（令牌、端点）。',
    'asr.setup.ask.config' => '打开设置并填写必需的值（令牌、端点）。',
    'asr.setup.choice.open' => '打开设置',
    'asr.disk.root' => '语音转写临时文件',
    'asr.disk.hint' => 'ASR 临时文件',
];
