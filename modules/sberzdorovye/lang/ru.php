<?php
declare(strict_types=1);

return [
    'sberzdorovye.module.name' => 'СберЗдоровье (Partner API)',
    'sberzdorovye.module.description' => 'Онлайн-запись и JSON API расписания, врачей и услуг для СберЗдоровья',
    'sberzdorovye.module.summary' => 'Включайте для клиник, работающих со СберЗдоровьем: токен-защищённые pull-эндпоинты клиник, врачей, услуг, слотов и талонов (создание/отмена/статус). Требует clients, booking, catalog, workweeks.',

    'sberzdorovye.perm.view' => 'СберЗдоровье: просмотр статуса и логов',
    'sberzdorovye.perm.edit' => 'СберЗдоровье: проверка фида и настройки',

    'sberzdorovye.menu.group' => 'СберЗдоровье',
    'sberzdorovye.menu.status' => 'Статус СберЗдоровья',
    'sberzdorovye.menu.settings' => 'Настройки СберЗдоровья',

    'sberzdorovye.title.status' => 'Интеграция со СберЗдоровьем',
    'sberzdorovye.title.settings' => 'Настройки СберЗдоровья',

    'sberzdorovye.btn.preview_feed' => 'Проверить фид',
    'sberzdorovye.btn.settings' => 'Настройки',
    'sberzdorovye.btn.save' => 'Сохранить',

    'sberzdorovye.mode.stub' => 'Заглушка (stub)',
    'sberzdorovye.mode.live' => 'Боевой (live — Partner API)',

    'sberzdorovye.status.mode' => 'Режим',
    'sberzdorovye.status.doctors_bound' => 'Врачей привязано',
    'sberzdorovye.status.services_bound' => 'Услуг сопоставлено',
    'sberzdorovye.status.appointments' => 'Талонов через СберЗдоровье',

    'sberzdorovye.section.doctors' => 'Привязанные специалисты',
    'sberzdorovye.section.log' => 'Журнал обмена',
    'sberzdorovye.section.api' => 'Токен партнёрского API',
    'sberzdorovye.section.clinic' => 'Клиника',
    'sberzdorovye.section.export' => 'Параметры расписания',

    'sberzdorovye.col.doctor' => 'Специалист',
    'sberzdorovye.col.external_id' => 'ID врача',
    'sberzdorovye.col.specialty' => 'Специальность',
    'sberzdorovye.col.booking' => 'Онлайн-запись',
    'sberzdorovye.col.profile' => 'Профиль',
    'sberzdorovye.col.time' => 'Время',
    'sberzdorovye.col.action' => 'Действие',
    'sberzdorovye.col.status' => 'Статус',
    'sberzdorovye.col.details' => 'Детали',

    'sberzdorovye.empty.doctors' => 'Пока ни один специалист не привязан. Настройте блок «СберЗдоровье» в карточке сотрудника.',
    'sberzdorovye.empty.log' => 'Записей в журнале пока нет.',

    'sberzdorovye.field.mode' => 'Режим работы',
    'sberzdorovye.field.api_token' => 'Токен доступа (X-Sberzdorovye-Token / Bearer)',
    'sberzdorovye.field.token_hint' => 'Оставьте пустым, чтобы сохранить текущее значение.',
    'sberzdorovye.field.clinic_external_id' => 'Внешний ID клиники / корпуса',
    'sberzdorovye.field.clinic_name' => 'Название клиники',
    'sberzdorovye.field.horizon_days' => 'Горизонт выдачи слотов (дней)',
    'sberzdorovye.field.slot_step_min' => 'Шаг слота (минут)',

    'sberzdorovye.user_edit.title' => 'СберЗдоровье (Partner API)',
    'sberzdorovye.user_edit.booking_enabled' => 'Разрешить онлайн-запись через СберЗдоровье',
    'sberzdorovye.user_edit.external_id' => 'ID врача в СберЗдоровье',
    'sberzdorovye.user_edit.profile_url' => 'Ссылка на профиль в СберЗдоровье',
    'sberzdorovye.user_edit.specialty' => 'Специальность',
    'sberzdorovye.user_edit.primary_product' => 'Услуга первичного приёма',
    'sberzdorovye.user_edit.primary_product_none' => '— не выбрана —',

    'sberzdorovye.yes' => 'Да',
    'sberzdorovye.no' => 'Нет',

    'sberzdorovye.flash.saved' => 'Настройки СберЗдоровья сохранены.',
    'sberzdorovye.flash.preview_ok' => 'Фид проверен: врачей {doctors}, услуг {services}, слотов {slots}.',
    'sberzdorovye.flash.service_saved' => 'Сопоставление услуги сохранено.',
    'sberzdorovye.err.action' => 'Неизвестное действие.',
    'sberzdorovye.module.offer' => 'СберЗдоровье',
    'sberzdorovye.module.pitch' => 'Расписание врачей и запись пациентов с площадки',
];
