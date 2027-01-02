#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Words people say or type live in the dictionaries (`<module>.words.*`, I18n::words / wordsRe), not in code.
 * No DB, works for disabled modules too.
 *
 * Usage: php bin/check-words.php
 * Exit: 0 ok, 1 fail
 */
require_once dirname(__DIR__) . '/app/bootstrap.php';
ModuleManager::discover();
foreach ([
    'polls/lib/PollsRepository', 'assistant/lib/AssistantPending', 'assistant_groups/lib/AssistantGroupsKeyboards',
    'wellness/lib/FitFoodBotPlugin', 'poll_speech/lib/PollSpeechDictEnrich', 'audio_llm/lib/CyclicHelpers',
    'mail/lib/MailBounce', 'mail/lib/MailUi', 'import/lib/ImportTabular', 'backups/lib/BackupErrors',
] as $f) {
    $path = base_path('modules/' . $f . '.php');
    if (is_file($path) && !class_exists(basename($f), false)) {
        require_once $path;
    }
}

$fail = 0;
$is = static function (mixed $got, mixed $want, string $what) use (&$fail): void {
    if ($got !== $want) {
        $fail++;
        echo 'FAIL ' . $what . ': ' . json_encode($got, JSON_UNESCAPED_UNICODE) . "\n";
    }
};
$private = static fn (string $class, string $method, mixed ...$args): mixed => (new ReflectionMethod($class, $method))->invoke(null, ...$args);

// Every locale has the same lists, and no list is empty in all of them.
$keys = [];
foreach (I18n::supported() as $loc) {
    foreach (array_keys(I18n::collectCatalogKeys($loc)) as $key) {
        if (preg_match('/^[a-z0-9_]+\.words\./', $key) === 1) {
            $keys[$key] = true;
        }
    }
}
foreach (array_keys($keys) as $key) {
    $is(I18n::words($key) !== [], true, 'empty list ' . $key);
    $is(@preg_match('/' . I18n::wordsRe($key) . '/iu', ''), 0, 'bad regex ' . $key);
}

// The matcher: whole words, stems, «е» = «ё», placeholders of messages.
$gram = '/^' . I18n::wordsRe('wellness.words.gram') . '/iu';
$is([preg_match($gram, 'г'), preg_match($gram, 'горох'), preg_match($gram, 'g'), preg_match($gram, '克')], [1, 0, 1, 1], 'whole word');
$is(preg_match('/' . I18n::wordsRe('mail.words.bounce') . '/iu', 'Недоставленное письмо'), 1, 'stem');
$is(preg_match('/' . I18n::wordsRe('no.words.here') . '/iu', 'any'), 0, 'no words never match');
$is(I18n::isText(t('booking.err.slot_past_shift_end', ['end' => '21:00', 'shift_end' => '20:00']), 'booking.err.slot_past_shift_end'), true, 'message with values');
$is(I18n::isText(t('booking.err.not_on_shift'), 'booking.err.slot_past_shift_end'), false, 'another message');

// Any language works on any screen.
$locale = I18n::locale();
foreach (I18n::supported() as $loc) {
    I18n::setLocale($loc);
    if (class_exists('AssistantPending', false)) {
        foreach (['подтверждаю' => 'confirm', 'ок' => 'confirm', 'confirm' => 'confirm', '确认' => 'confirm', 'не надо' => 'cancel', 'да подтверждаю' => null] as $text => $want) {
            $is(AssistantPending::detectConfirmIntent((string)$text), $want, $loc . ' confirm «' . $text . '»');
        }
    }
    if (class_exists('BackupErrors', false)) {
        $is(BackupErrors::capacityKind(t('backups.err.disk_space')), BackupErrors::CAPACITY_LOCAL, $loc . ' disk space');
    }
}
I18n::setLocale($locale);

if (class_exists('PollsRepository', false)) {
    foreach (['Свой ответ' => true, 'Другое (напишите)' => true, 'My own answer' => true, 'Другим отделом' => false, 'Дружба' => false] as $text => $want) {
        $is(PollsRepository::isOtherOption($text), $want, 'other option «' . $text . '»');
    }
}
if (class_exists('AssistantGroupsKeyboards', false)) {
    $is(AssistantGroupsKeyboards::isCancelLikeOption('Отменить'), true, 'cancel option');
    $is(AssistantGroupsKeyboards::looksLikeFakeDraft('нажмите «Подтвердить»'), true, 'fake draft');
}
if (class_exists('FitFoodBotPlugin', false)) {
    $is(
        $private('FitFoodBotPlugin', 'parseMultiFoodItems', 'добавь гречка 130г и молоко 3.2 116, chicken 90 g'),
        [['food_query' => 'гречка', 'weight_grams' => 130.0], ['food_query' => 'молоко 3.2', 'weight_grams' => 116.0], ['food_query' => 'chicken', 'weight_grams' => 90.0]],
        'food line'
    );
}
if (class_exists('PollSpeechDictEnrich', false)) {
    $score = static fn (string $ask, string $answer): array => array_map(
        static fn (array $h): array => [$h['score'], $h['phrase']],
        PollSpeechDictEnrich::extractScoresFromTranscription("[00:01] $ask\n[00:05] $answer")
    );
    $is($score('Оцените от 1 до 10', '8'), [[8, 'оценка восемь']], 'score by digit');
    $is($score('Оцените от 1 до 10', 'десяточка'), [[10, 'десяточка']], 'score by word');
    $is($score('Оцените от 1 до 10', 'через 10 минут'), [], 'time is not a score');
    $is($score('Rate us from 1 to 10', 'nine'), [[9, 'score nine']], 'score in English');
}
if (class_exists('CyclicHelpers', false)) {
    $is([CyclicHelpers::parseFound('found: да'), CyclicHelpers::parseFound('{"found":"нет"}'), CyclicHelpers::parseFound('?')], [true, false, null], 'yes / no');
}
if (class_exists('MailBounce', false)) {
    $is(MailBounce::looksLikeBounce(['from_addr' => 'a@b.c', 'subject' => 'Не доставлено']), true, 'bounce subject');
}
if (class_exists('MailUi', false)) {
    $is(MailUi::normalizeSubject('Пересл: RE: 回复：Счёт'), 'счёт', 'reply prefixes');
}
if (class_exists('ImportTabular', false)) {
    $is(ImportTabular::autoMap('clients', ['ФИО', 'Телефон', 'Почта']), ['name' => 'ФИО', 'phone' => 'Телефон', 'email' => 'Почта'], 'column titles');
}

echo $fail === 0 ? 'OK  words: ' . count($keys) . " lists\n" : "FAIL  words: {$fail}\n";
exit($fail === 0 ? 0 : 1);
