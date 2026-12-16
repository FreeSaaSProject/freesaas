<?php
declare(strict_types=1);

return [
    'docs_tochka.module.name' => 'Документы → Точка (счета)',
    'docs_tochka.module.description' => 'Выставление счетов FreeSaaS docs в Точка Банк через Invoice API (ManageInvoiceData). Не ЭДО-роуминг.',
    'docs_tochka.module.summary' => 'Нужны docs и banks_tochka. Кнопка «Выставить в Точке» на карточке счёта. JWT из OAuth Точки или отдельный invoice_jwt. ЭДО/Диадок только в UI банка.',

    'docs_tochka.menu.group' => 'Точка · счета',
    'docs_tochka.menu.status' => 'Статус моста',
    'docs_tochka.menu.settings' => 'Настройки Точки',

    'docs_tochka.perm.view' => 'Просмотр статуса счетов Точки',
    'docs_tochka.perm.push' => 'Выставление счетов в Точку',
    'docs_tochka.perm.manage' => 'Настройки моста docs ↔ Точка',

    'docs_tochka.setup.config' => 'Укажите customerCode и accountId Точки (и при необходимости отдельный JWT с ManageInvoiceData)',

    'docs_tochka.action.push' => 'Выставить в Точке',
    'docs_tochka.action.push_confirm' => 'Создать счёт в Точка Банке? Если счёт уже был выставлен, старый будет удалён и создан заново.',
    'docs_tochka.action.refresh' => 'Обновить статус оплаты',

    'docs_tochka.section.title' => 'Точка Банк',
    'docs_tochka.section.document_id' => 'documentId',
    'docs_tochka.section.status' => 'Статус',
    'docs_tochka.section.amount' => 'Сумма',
    'docs_tochka.section.nds' => 'НДС',
    'docs_tochka.section.updated' => 'Обновлено: {date}',

    'docs_tochka.push.ok' => 'Счёт создан в Точке',
    'docs_tochka.refresh.ok' => 'Статус оплаты обновлён',
    'docs_tochka.warn.nds_20' => 'Ставка nds_20 в org заменена на nds_22 (Create Invoice Точки больше не принимает 20%).',

    'docs_tochka.err.instance' => 'Документ не найден',
    'docs_tochka.err.kind' => 'В Точку можно выставить только документ вида «счёт» (invoice)',
    'docs_tochka.err.void' => 'Аннулированный документ нельзя выставить',
    'docs_tochka.err.config' => 'Заполните customerCode и accountId в настройках docs_tochka',
    'docs_tochka.err.items' => 'В счёте нет позиций (поле items)',
    'docs_tochka.err.buyer' => 'Нужен покупатель с ИНН (CRM-компания на документе)',
    'docs_tochka.err.api' => 'Ошибка API Точки',
    'docs_tochka.err.no_document_id' => 'Точка не вернула documentId',
    'docs_tochka.err.no_link' => 'Счёт ещё не выставлялся в Точку',
    'docs_tochka.err.banks' => 'Модуль banks недоступен',
    'docs_tochka.err.connection' => 'Нет активного подключения Точки (banks) и не задан invoice_jwt',

    'docs_tochka.settings.sec_api' => 'Точка Invoice API',
    'docs_tochka.settings.hint' => 'Мост не раздувает banks_tochka: OAuth/выписки остаются там. Здесь — customerCode/accountId и опциональный JWT с ManageInvoiceData.',
    'docs_tochka.settings.customer_code' => 'customerCode (Business)',
    'docs_tochka.settings.account_id' => 'accountId расчётного счёта',
    'docs_tochka.settings.connection_id' => 'ID подключения banks (0 = первое активное tochka)',
    'docs_tochka.settings.connection_hint' => 'Используется, если invoice_jwt пуст.',
    'docs_tochka.settings.invoice_jwt' => 'Отдельный JWT (ManageInvoiceData)',
    'docs_tochka.settings.jwt_hint' => 'Если Open Banking JWT без права на счета — вставьте JWT из интернет-банка / приложения с ManageInvoiceData.',
    'docs_tochka.settings.jwt_set' => 'JWT задан — введите новый, чтобы заменить',
    'docs_tochka.settings.jwt_empty' => 'Не задан',
    'docs_tochka.settings.jwt_clear' => 'Удалить JWT',

    'docs_tochka.status.ready' => 'Мост готов к выставлению счетов',
    'docs_tochka.status.not_ready' => 'Мост не готов',
    'docs_tochka.status.auth' => 'Токен доступен',
    'docs_tochka.status.table' => 'Таблица journal',
    'docs_tochka.status.yes' => 'да',
    'docs_tochka.status.no' => 'нет',
    'docs_tochka.status.notes' => 'Ограничения',
    'docs_tochka.status.note_mcp' => 'MCP Точки (6 tools) не шире REST и не умеет счета — продуктовый путь только Invoice REST.',
    'docs_tochka.status.note_edo' => 'ЭДО / роуминг Диадок в API нет: подпись и отправка — в UI банка «Документооборот».',
    'docs_tochka.status.note_scope' => 'Приложению Точки нужно разрешение ManageInvoiceData; Open Banking scopes выписок недостаточны.',
    'docs_tochka.status.issue_customer' => 'Не задан customer_code',
    'docs_tochka.status.issue_account' => 'Не задан account_id',
    'docs_tochka.status.issue_table' => 'Миграция base_docs_tochka_invoices не применена',
    'docs_tochka.status.issue_docs' => 'Модуль docs выключен',
    'docs_tochka.status.issue_banks_tochka' => 'Модуль banks_tochka выключен',
];
