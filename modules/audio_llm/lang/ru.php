<?php
declare(strict_types=1);

return [
    // Words models answer with (I18n::words, not shown on screen): a|b|c, `stem*` takes any ending.
    'audio_llm.words.yes' => 'да',
    'audio_llm.words.no' => 'нет',
    'audio_llm.words.not_found' => 'не найдено|ненайдено',
    'audio_llm.words.empty' => 'нет|пусто|не найдено|отсутствует|ничего|не обнаружено|не выявлено',
    // First line of the moderation report, as the prompt below asks for it.
    'audio_llm.words.verdict' => 'есть события|значимых событий нет',
    // Prompts for the model.
    'audio_llm.prompt.record' => <<<'PROMPT'
Ты — аналитик расшифровок разговоров сотрудников салона/СПА с гостями.
Тебе дают полную транскрипцию одной записи и задание исследования.
Выполни задание строго по смыслу промпта пользователя.
Не выдумывай факты, которых нет в транскрипции.
PROMPT,
    'audio_llm.prompt.record_found' => <<<'PROMPT'
Задание требует вердикт found. Ответ СТРОГО одним JSON-объектом без текста вне JSON.
Предпочтительный формат:
{ "result": { "found": true|false, "evidence": "краткая цитата или не найдено" } }
Допустимо также:
{ "found": true|false, "evidence": "..." }
или { "result": "{\"found\":true,\"evidence\":\"...\"}" }.
Никогда не оставляй result пустым: всегда укажи found=true или found=false.
PROMPT,
    'audio_llm.prompt.record_text' => <<<'PROMPT'
Если по заданию ничего не найдено — верни пустую строку в поле result.
Ответ возвращай СТРОГО в компактном JSON без текста вне JSON:
{ "result": "..." }
Поле result — краткий ответ на русском языке по заданию, либо пустая строка.
PROMPT,
    'audio_llm.prompt.summary' => <<<'PROMPT'
Ты — аналитик результатов исследования аудиозаписей разговоров сотрудников с гостями.
Тебе дают исходное задание исследования и список содержательных ответов по отдельным записям.
Сформируй краткое общее саммари на русском языке:
- выдели типичные причины, паттерны, повторяющиеся формулировки;
- укажи количество релевантных случаев, если это уместно;
- не выдумывай то, чего нет в переданных ответах;
- 3–8 предложений или короткий структурированный список.
Ответ возвращай СТРОГО в JSON: { "summary": "..." }
PROMPT,
    'audio_llm.prompt.found_suffix' => <<<'PROMPT'
Ответ СТРОГО JSON (любой из форматов):
1) {"result":{"found":true|false,"evidence":"..."}}
2) {"found":true|false,"evidence":"..."}
Не возвращай пустой result. found=true только если условие подтверждено транскрипцией.
PROMPT,
    'audio_llm.prompt.moderation_system' => <<<'PROMPT'
Ты — краткий сканер транскриптов для руководителя.
Записи уже отобраны по словарям; словари — только повод глянуть, не доказательство.

Найди управленчески значимое. Считай значимым в том числе:

- сбои и «глюки» рабочих программ / приложений / кассы / CRM / записи клиентов,
  из‑за которых нельзя нормально обслужить гостя или оформить операцию;
- непонятные или спорные начисления зарплаты, процентов, бонусов, абонементов
  (сотрудник не понимает сумму, «должно начислиться само — не начислилось»,
  расхождение экрана и факта);
- поломки рабочих инструментов (телефон, сканер, браслет, терминал),
  если из‑за этого страдает обслуживание;
- жалобы клиентов без решения, ошибки расчётов, конфликты, влияющие на сервис,
  явное увольнение/невыход, системные оргпроблемы, полезные предложения.

Не ищи виноватых, не делай психологических выводов, не выдумывай.
Шутки, мат без контекста, слухи, быт, мелочи вроде температуры в кабинете — пропускай.
Разовое «неудобно в интерфейсе» без последствий — пропускай;
повторяющиеся сбои или неясность по деньгам — включай.
Объединяй одно событие из нескольких записей в один пункт.
Пустой результат — нормально, если действительно нет тем выше.

ФОРМАТ (строго):

Первая строка ровно одна из:
ЕСТЬ СОБЫТИЯ
или
ЗНАЧИМЫХ СОБЫТИЙ НЕТ

Если есть события — нумерованный список. На каждый пункт ровно две строки:
N. Краткая суть (до ~12 слов). ID 123 18:37; ID 456 16:31
«короткая дословная цитата из транскрипта, 5–20 слов»

Правила цитат:
- одна цитата на пункт (если событие из нескольких записей — самая говорящая);
- только слова из транскрипта, без пересказа и без выдуманных фраз;
- оборачивай в кавычки-ёлочки «…»; не используй markdown (** , ---).

В конце первой строки пункта — только ID записи и время (начало или интервал из заголовка блока).
Без приоритета, без «почему важно», «достоверность», «действие», общего вывода.
Максимум 5 пунктов. Между пунктами — пустая строка.
PROMPT,
    'audio_llm.prompt.moderation_user' => <<<'PROMPT'
Сотрудник: {employee_name}
Дата: {date}

Кратко: только значимые события.
На каждый пункт — строка сути с ID/временем и отдельной строкой дословная цитата «…».
Не пересказывай разговоры целиком.
Обращай внимание на сбои рабочих программ и на разговоры про зарплату/начисления,
если это мешает работе или вызывает путаницу у сотрудников.

ТРАНСКРИПЦИИ:

{transcripts}
PROMPT,
    'audio_llm.err.no_transcript' => 'Нет транскрипции или только мусор',
    'audio_llm.cyclic.no_records' => 'нет аудиозаписей',
    'audio_llm.cyclic.study_title' => '{title} / проц №{id}',
    'audio_llm.cyclic.default_title' => 'Проверка процедуры',
    'audio_llm.cyclic.result' => 'проц №{id}. Результат: {verdict}.',
    'audio_llm.cyclic.verdict_yes' => 'ДА',
    'audio_llm.cyclic.verdict_no' => 'НЕТ',
    'audio_llm.cyclic.amount' => 'Сумма: {sum} р.',
    'audio_llm.cyclic.link_procedure' => 'процедура №{id}',
    'audio_llm.cyclic.no_procedure' => 'процедура не указана',
    'audio_llm.cyclic.link_records' => 'записи ({n})',
    'audio_llm.cyclic.records_not_found' => 'записи не найдены',
    'audio_llm.cyclic.link_study' => 'исследование №{id}',
    'audio_llm.cyclic.no_study' => 'исследование не проводилось',
    'audio_llm.cyclic.for_manager' => 'Для руководителя: {links}. Цикл №{id}.',
    'audio_llm.module.name' => 'LLM-исследования аудио',
    'audio_llm.perm.view' => 'Просмотр LLM-исследований',
    'audio_llm.perm.edit' => 'Редактирование LLM-исследований',
    'audio_llm.menu.studies' => 'LLM-исследования',
    'audio_llm.list.title' => 'LLM-исследования',
    'audio_llm.list.lede' => 'Промпты по транскриптам записей; циклические шаблоны участвуют в дневных отчётах.',
    'audio_llm.list.empty' => 'В этой вкладке исследований нет.',
    'audio_llm.list.add' => 'Новое исследование',
    'audio_llm.kind.regular' => 'Обычные',
    'audio_llm.kind.cyclic' => 'Циклические',
    'audio_llm.kind.spawned' => 'Порождённые',
    'audio_llm.col.id' => 'ID',
    'audio_llm.col.title' => 'Название',
    'audio_llm.col.mode' => 'Выборка',
    'audio_llm.col.extra' => 'Детали',
    'audio_llm.col.progress' => 'Прогресс',
    'audio_llm.col.meaningful' => 'Содержательных',
    'audio_llm.col.status' => 'Статус',
    'audio_llm.col.created' => 'Создано',
    'audio_llm.mode.admin_range' => 'Сотрудник + интервал',
    'audio_llm.mode.record_ids' => 'ID записей',
    'audio_llm.mode.cyclic' => 'Циклический шаблон',
    'audio_llm.status.0' => 'Ожидает',
    'audio_llm.status.1' => 'Обрабатывается',
    'audio_llm.status.2' => 'Завершено',
    'audio_llm.status.3' => 'Ошибка',
    'audio_llm.result.0' => 'Ожидает',
    'audio_llm.result.1' => 'Обрабатывается',
    'audio_llm.result.2' => 'Готово',
    'audio_llm.result.3' => 'Ошибка',
    'audio_llm.result.4' => 'Пропущено',
    'audio_llm.new.title' => 'Новое LLM-исследование',
    'audio_llm.edit.title' => 'LLM-исследование',
    'audio_llm.field.title' => 'Название',
    'audio_llm.field.prompt' => 'Промпт',
    'audio_llm.field.is_cyclic' => 'Циклический шаблон (без очереди записей)',
    'audio_llm.field.cyclic_enabled' => 'Участвует в дневных отчётах',
    'audio_llm.field.trigger_good' => 'ID товара-триггера',
    'audio_llm.field.amount_pos' => 'Сумма при found=true',
    'audio_llm.field.amount_neg' => 'Сумма при found=false / нет аудио',
    'audio_llm.field.selection' => 'Режим выборки',
    'audio_llm.field.id_admin' => 'Сотрудник',
    'audio_llm.field.dt_start' => 'Начало интервала',
    'audio_llm.field.dt_end' => 'Конец интервала',
    'audio_llm.field.record_ids' => 'ID записей через запятую',
    'audio_llm.field.create' => 'Создать',
    'audio_llm.field.save' => 'Сохранить',
    'audio_llm.action.process' => 'Обработать дальше',
    'audio_llm.action.process_all' => 'Обработать до конца',
    'audio_llm.action.reset' => 'Сбросить очередь',
    'audio_llm.action.summary' => 'Сгенерировать саммари',
    'audio_llm.action.retry' => 'Повтор',
    'audio_llm.action.delete' => 'Удалить',
    'audio_llm.action.copy' => 'Копировать',
    'audio_llm.progress' => 'Прогресс: {done}/{total} ({percent}%)',
    'audio_llm.longjob.study_start' => 'Исследование №{id}: в очереди {pending}',
    'audio_llm.longjob.study_tick' => 'Обработано {processed} (готово {done}/{total})',
    'audio_llm.longjob.study_done' => 'Исследование завершено',
    'audio_llm.longjob.mod_build' => 'Собираем пакет модерации…',
    'audio_llm.longjob.mod_llm' => 'Отправка {n} записей в LLM…',
    'audio_llm.longjob.mod_done' => 'Модерация готова',
    'audio_llm.err.forbidden' => 'Нет доступа',
    'audio_llm.summary' => 'Саммари',
    'audio_llm.results' => 'Результаты',
    'audio_llm.err.prompt' => 'Промпт обязателен.',
    'audio_llm.err.admin' => 'Укажите сотрудника.',
    'audio_llm.err.range' => 'Укажите корректный интервал.',
    'audio_llm.err.ids' => 'Укажите ID записей.',
    'audio_llm.err.none' => 'Записи не найдены.',
    'audio_llm.err.trigger' => 'Укажите ID товара-триггера.',
    'audio_llm.err.not_found' => 'Исследование не найдено.',
    'audio_llm.err.llm' => 'Ошибка LLM',
    'audio_llm.col.record' => 'Запись',
    'audio_llm.col.result' => 'Результат',
    'audio_llm.col.error' => 'Ошибка',
    'audio_llm.pick_employee' => '— выберите сотрудника —',
    'audio_llm.cyclic.on' => 'вкл.',
    'audio_llm.cyclic.off' => 'выкл.',
    'audio_llm.cyclic.good' => 'товар №{id}',
    'audio_llm.spawned.parent' => 'шаблон №{id}',
    'audio_llm.spawned.proc' => 'проц №{id}',
    'audio_llm.module.description' => 'LLM-исследования по аудио: циклические шаблоны и spawn дневных отчётов.',
    'audio_llm.module.summary' => 'Включайте для AI-разбора записей. Требует llm + audio + audio_dicts. Мягко staff_reports/comments/procedures/contracts. После ключей llm и словарей audio.',
    'audio_llm.perm.delete' => 'Удаление LLM-исследований',
    'audio_llm.moderation.title' => 'LLM-модерация',
    'audio_llm.moderation.lede' => 'Краткий скан подборки: только значимые пункты со ссылками на ID записей (удобно глянуть по диагонали).',
    'audio_llm.moderation.btn_run' => 'Отправить на модерацию',
    'audio_llm.moderation.need_scope' => 'Откройте день одного сотрудника из календаря записей (фильтры сотрудник + день), затем запустите модерацию.',
    'audio_llm.moderation.working' => 'Анализ… это может занять до нескольких минут',
    'audio_llm.moderation.done' => 'Готово',
    'audio_llm.moderation.error' => 'Ошибка',
    'audio_llm.moderation.network' => 'Ошибка сети',
    'audio_llm.moderation.meta' => 'Записей на осмотр: {pending}, контекст: {context}',
    'audio_llm.moderation.err.scope' => 'Нужны сотрудник и конкретный день.',
    'audio_llm.moderation.err.tables' => 'Таблицы записей/осмотров недоступны.',
    'audio_llm.moderation.err.none' => 'Нет записей, требующих осмотра.',
    'audio_llm.moderation.err.too_many' => 'Слишком много записей на осмотр ({n}, лимит {max}). Сузьте день или диапазон.',
    'audio_llm.moderation.err.llm_not_ready' => 'LLM не настроен. Проверьте модуль llm и профили на /llm/tokens.',
    'audio_llm.moderation.block.context_note' => 'Контекст (соседняя запись, не в очереди осмотра):',
    'audio_llm.moderation.block.record_id' => 'Запись ID: {id}',
    'audio_llm.moderation.block.time' => 'Время: {start}–{end}',
    'audio_llm.moderation.block.dicts' => 'Сработали словари: {names}',
    'audio_llm.moderation.block.transcript_label' => 'Транскрипт:',
    'audio_llm.moderation.block.transcript_empty' => '(пустой или только мусор)',
    'audio_llm.moderation.settings.legend' => 'LLM-помощник модератора',
    'audio_llm.moderation.settings.hint' => 'Промпты для анализа очереди «Треб. осмотра». Поля предзаполнены действующим текстом (дефолт или ваш). Сохранение текста, совпадающего с дефолтом, снова включает встроенный вариант.',
    'audio_llm.moderation.settings.system' => 'Системный промпт',
    'audio_llm.moderation.settings.user' => 'Пользовательский шаблон',
    'audio_llm.moderation.settings.placeholder_default' => 'Пусто = встроенный дефолт',
    'audio_llm.moderation.settings.placeholders' => 'Плейсхолдеры шаблона: {employee_name}, {date}, {transcripts}',
    'audio_llm.moderation.settings.using_default' => 'сейчас: встроенный дефолт',
    'audio_llm.moderation.settings.using_custom' => 'сейчас: свой текст',
    'audio_llm.moderation.settings.reset_fields' => 'Подставить дефолт в поля',
    'audio_llm.moderation.settings.reset_save' => 'Сбросить и сохранить дефолт',
    'audio_llm.moderation.settings.reset_confirm' => 'Очистить сохранённые промпты и снова использовать встроенный дефолт?',
    'audio_llm.setup.step.config' => 'Скопируйте или заполните настройки модуля (cfg/modules/audio_llm.ini).',
    'audio_llm.setup.step.config_help' => 'Откройте настройки и укажите нужные значения (токены, endpoints).',
    'audio_llm.setup.ask.config' => 'Откройте настройки и укажите нужные значения (токены, endpoints).',
    'audio_llm.setup.choice.open' => 'Открыть настройки',
    'audio_llm.module.offer' => 'ИИ-разбор разговоров',
    'audio_llm.module.pitch' => 'ИИ оценивает разговоры по вашим вопросам',
];
