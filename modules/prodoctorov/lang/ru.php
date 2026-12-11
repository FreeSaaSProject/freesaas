<?php
declare(strict_types=1);

return [
    'prodoctorov.module.name' => 'ПроДокторов',
    'prodoctorov.module.description' => 'Интеграция с ПроДокторов / МедФлекс: привязка врачей, виджеты и онлайн-запись',
    'prodoctorov.module.summary' => 'Включайте для клиник, работающих с порталом ПроДокторов через МедФлекс: выгрузка расписания и прайса, приём онлайн-записей в booking/calendar, привязка специалистов и вывод виджетов/рейтинга на витрине sites.',

    'prodoctorov.perm.view' => 'Просмотр интеграции ПроДокторов',
    'prodoctorov.perm.edit' => 'Управление интеграцией ПроДокторов',

    'prodoctorov.menu.group' => 'Интеграции',
    'prodoctorov.menu.status' => 'ПроДокторов',
    'prodoctorov.menu.settings' => 'Настройки ПроДокторов',

    'prodoctorov.cron.push_schedule' => 'ПроДокторов: выгрузка расписания в МедФлекс',
    'prodoctorov.cron.sync_meta' => 'ПроДокторов: синхронизация рейтинга врачей',

    'prodoctorov.title.status' => 'Интеграция с ПроДокторов',
    'prodoctorov.title.settings' => 'Настройки ПроДокторов / МедФлекс',

    'prodoctorov.mode.stub' => 'Тестовый режим (stub)',
    'prodoctorov.mode.live' => 'Боевой режим (live)',

    'prodoctorov.status.mode' => 'Режим транспорта',
    'prodoctorov.status.doctors_bound' => 'Врачей с онлайн-записью',
    'prodoctorov.status.services_bound' => 'Услуг с онлайн-записью',
    'prodoctorov.status.appointments' => 'Записей с ПроДокторов',
    'prodoctorov.status.readiness' => 'Готовность к онлайн-записи',
    'prodoctorov.status.ready_ok' => 'Требования выполнены (≥ 3 врачей и ≥ 30% штата)',
    'prodoctorov.status.ready_warn' => 'Нужно включить запись минимум у 3 врачей и не менее 30% активных сотрудников (сейчас: {enabled} из {total}, {pct}%)',

    'prodoctorov.btn.ping' => 'Проверить соединение',
    'prodoctorov.btn.push_schedule' => 'Выгрузить расписание',
    'prodoctorov.btn.push_services' => 'Выгрузить прайс',
    'prodoctorov.btn.sync_meta' => 'Обновить рейтинги',
    'prodoctorov.btn.settings' => 'Настройки',
    'prodoctorov.btn.save' => 'Сохранить',

    'prodoctorov.section.doctors' => 'Привязанные специалисты',
    'prodoctorov.section.services' => 'Привязанные услуги',
    'prodoctorov.section.log' => 'Журнал синхронизации',
    'prodoctorov.section.widget' => 'Виджет и профиль клиники',
    'prodoctorov.section.api' => 'Подключение МедФлекс API',
    'prodoctorov.section.export' => 'Параметры выгрузки расписания',

    'prodoctorov.col.doctor' => 'Специалист',
    'prodoctorov.col.external_id' => 'Внешний ID',
    'prodoctorov.col.specialty' => 'Специальность',
    'prodoctorov.col.booking' => 'Онлайн-запись',
    'prodoctorov.col.rating' => 'Рейтинг',
    'prodoctorov.col.profile' => 'Профиль',
    'prodoctorov.col.service' => 'Услуга',
    'prodoctorov.col.action' => 'Операция',
    'prodoctorov.col.status' => 'Статус',
    'prodoctorov.col.details' => 'Детали',
    'prodoctorov.col.time' => 'Время',

    'prodoctorov.yes' => 'Да',
    'prodoctorov.no' => 'Нет',
    'prodoctorov.empty.doctors' => 'Нет привязанных специалистов. Откройте карточку сотрудника в разделе «Сотрудники», чтобы привязать профиль ПроДокторов.',
    'prodoctorov.empty.services' => 'Нет сопоставленных услуг.',
    'prodoctorov.empty.log' => 'Записей в журнале пока нет.',

    'prodoctorov.field.mode' => 'Режим работы',
    'prodoctorov.field.api_base_url' => 'URL API МедФлекс',
    'prodoctorov.field.mis_token' => 'Токен МИС (MedFlex)',
    'prodoctorov.field.clinic_token' => 'Открытый токен клиники (опционально)',
    'prodoctorov.field.webhook_secret' => 'Секрет входящего вебхука',
    'prodoctorov.field.clinic_external_id' => 'Внешний ID клиники',
    'prodoctorov.field.clinic_profile_url' => 'Ссылка на клинику на ПроДокторов',
    'prodoctorov.field.clinic_widget_html' => 'HTML-код официального виджета ПроДокторов',
    'prodoctorov.field.horizon_days' => 'Горизонт выгрузки расписания (дней)',
    'prodoctorov.field.slot_step_min' => 'Шаг слотов (минут)',
    'prodoctorov.field.cron_enabled' => 'Автоматическая выгрузка по Cron',
    'prodoctorov.field.token_hint' => 'Оставьте пустым, чтобы сохранить текущее значение.',

    'prodoctorov.user_edit.title' => 'ПроДокторов / МедФлекс',
    'prodoctorov.user_edit.external_id' => 'ID врача в МедФлекс',
    'prodoctorov.user_edit.profile_url' => 'Ссылка на профиль на ПроДокторов',
    'prodoctorov.user_edit.booking_enabled' => 'Включить онлайн-запись с ПроДокторов',
    'prodoctorov.user_edit.specialty' => 'Специальность на ПроДокторов',
    'prodoctorov.user_edit.primary_product' => 'Услуга первичного приёма',
    'prodoctorov.user_edit.primary_product_none' => '— не выбрана —',
    'prodoctorov.user_edit.age_min' => 'Возраст пациентов от',
    'prodoctorov.user_edit.age_max' => 'Возраст пациентов до (не включительно)',

    'prodoctorov.widget.reviews_link' => 'Отзывы на ПроДокторов',
    'prodoctorov.widget.rating_label' => 'Рейтинг на ПроДокторов',

    'prodoctorov.flash.saved' => 'Настройки ПроДокторов сохранены.',
    'prodoctorov.flash.ping_ok' => 'Соединение с МедФлекс проверено успешно ({mode}).',
    'prodoctorov.flash.schedule_ok' => 'Расписание выгружено: врачей {doctors}, слотов {slots}.',
    'prodoctorov.flash.services_ok' => 'Прайс выгружен: услуг {services}.',
    'prodoctorov.flash.meta_ok' => 'Рейтинги обновлены: врачей {updated}.',
    'prodoctorov.flash.service_saved' => 'Привязка услуги сохранена.',
    'prodoctorov.err.action' => 'Неизвестное действие.',
    'prodoctorov.err.sync' => 'Ошибка синхронизации: {msg}',
];
