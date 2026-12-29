<?php
declare(strict_types=1);

return [
    'napopravku.module.name' => 'НаПоправку (RTA API)',
    'napopravku.module.description' => 'Онлайн-запись, выгрузка расписания, врачей и услуг в НаПоправку по RTA API',
    'napopravku.module.summary' => 'Включайте для клиник, работающих с НаПоправку: выгрузка клиник/врачей/услуг и слотов (раз в 10 мин) + приём записей по RTA API. Требует clients, booking, catalog, workweeks.',

    'napopravku.perm.view' => 'НаПоправку: просмотр статуса и логов',
    'napopravku.perm.edit' => 'НаПоправку: синхронизация и настройки',

    'napopravku.menu.group' => 'НаПоправку',
    'napopravku.menu.status' => 'Статус НаПоправку',
    'napopravku.menu.settings' => 'Настройки НаПоправку',

    'napopravku.title.status' => 'Интеграция с НаПоправку (RTA API)',
    'napopravku.title.settings' => 'Настройки НаПоправку',

    'napopravku.cron.poll_appointments' => 'НаПоправку: забор новых записей',
    'napopravku.cron.push_schedule' => 'НаПоправку: выгрузка слотов',
    'napopravku.cron.push_catalog' => 'НаПоправку: выгрузка клиник, врачей и услуг',

    'napopravku.btn.ping' => 'Проверить связь',
    'napopravku.btn.push_catalog' => 'Выгрузить справочники',
    'napopravku.btn.push_schedule' => 'Выгрузить слоты',
    'napopravku.btn.poll_appointments' => 'Забрать записи',
    'napopravku.btn.settings' => 'Настройки',
    'napopravku.btn.save' => 'Сохранить',

    'napopravku.mode.stub' => 'Заглушка (stub — без внешних запросов)',
    'napopravku.mode.live' => 'Боевой (live — RTA API)',

    'napopravku.status.mode' => 'Режим',
    'napopravku.status.doctors_bound' => 'Врачей привязано',
    'napopravku.status.services_bound' => 'Услуг сопоставлено',
    'napopravku.status.appointments' => 'Записей через НаПоправку',

    'napopravku.section.doctors' => 'Привязанные специалисты',
    'napopravku.section.log' => 'Журнал синхронизации',
    'napopravku.section.api' => 'Подключение RTA API',
    'napopravku.section.clinic' => 'Клиника',
    'napopravku.section.export' => 'Параметры выгрузки',

    'napopravku.col.doctor' => 'Специалист',
    'napopravku.col.external_id' => 'ID в МИС / RTA',
    'napopravku.col.specialty' => 'Специальность',
    'napopravku.col.booking' => 'Онлайн-запись',
    'napopravku.col.profile' => 'Профиль',
    'napopravku.col.time' => 'Время',
    'napopravku.col.action' => 'Действие',
    'napopravku.col.status' => 'Статус',
    'napopravku.col.details' => 'Детали',

    'napopravku.empty.doctors' => 'Пока ни один специалист не привязан. Настройте блок «НаПоправку» в карточке сотрудника.',
    'napopravku.empty.log' => 'Записей в журнале пока нет.',

    'napopravku.field.mode' => 'Режим работы',
    'napopravku.field.api_base_url' => 'Базовый URL RTA API',
    'napopravku.field.api_token' => 'Bearer-токен RTA API',
    'napopravku.field.token_hint' => 'Оставьте пустым, чтобы сохранить текущее значение.',
    'napopravku.field.clinic_external_id' => 'Внешний ID клиники (mis_clinic_id)',
    'napopravku.field.clinic_name' => 'Название клиники',
    'napopravku.field.horizon_days' => 'Горизонт выгрузки слотов (дней)',
    'napopravku.field.slot_step_min' => 'Шаг слота (минут)',
    'napopravku.field.cron_enabled' => 'Включить автосинхронизацию по Cron',

    'napopravku.user_edit.title' => 'НаПоправку (RTA API)',
    'napopravku.user_edit.booking_enabled' => 'Разрешить онлайн-запись через НаПоправку',
    'napopravku.user_edit.external_id' => 'ID врача (mis_doctor_id)',
    'napopravku.user_edit.profile_url' => 'Ссылка на профиль на НаПоправку',
    'napopravku.user_edit.specialty' => 'Специальность',
    'napopravku.user_edit.primary_product' => 'Услуга первичного приёма',
    'napopravku.user_edit.primary_product_none' => '— не выбрана —',

    'napopravku.yes' => 'Да',
    'napopravku.no' => 'Нет',

    'napopravku.flash.saved' => 'Настройки НаПоправку сохранены.',
    'napopravku.flash.ping_ok' => 'Связь проверена (режим: {mode}).',
    'napopravku.flash.catalog_ok' => 'Справочники выгружены: врачей {doctors}, услуг {services}.',
    'napopravku.flash.schedule_ok' => 'Слоты выгружены: врачей {doctors}, слотов {slots}.',
    'napopravku.flash.poll_ok' => 'Записи обработаны: получено {fetched}, создано {created}.',
    'napopravku.flash.service_saved' => 'Сопоставление услуги сохранено.',
    'napopravku.err.sync' => 'Ошибка синхронизации: {msg}',
    'napopravku.err.action' => 'Неизвестное действие.',
    'napopravku.module.offer' => 'НаПоправку',
    'napopravku.module.pitch' => 'Расписание врачей и запись пациентов с площадки',
];
