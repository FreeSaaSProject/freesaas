# FreeSaaS

[English](README.md) · **Русский** · [中文](README.zh.md)

**Открытая self-hosted бизнес-система, которую устанавливают, настраивают и обслуживают ИИ-агенты.**

Клиенты, запись, финансы, склад, документы, аналитика аудио и видео — в одном месте. Ваш сервер, ваши данные, никаких тарифных планов. В реальном бизнесе с 2014 года, более 86 000 клиентов в одной базе данных.

- **Сайт:** [freesaas.ru](https://freesaas.ru) ([English](https://en.freesaas.ru/))
- **Живое демо:** [demoen.freesaas.ru](https://demoen.freesaas.ru) (английский) · [demoru.freesaas.ru](https://demoru.freesaas.ru) (русский) — открывается уже с выполненным входом, только для чтения, демо-данные регулярно сбрасываются
- **Контакты:** [msms2003@mail.ru](mailto:msms2003@mail.ru) · Telegram [@starcomm](https://t.me/starcomm) · ошибки и пожелания — [GitHub Issues](https://github.com/FreeSaaSProject/freesaas/issues/new/choose)

![Home dashboard of the demo stand](docs/assets/readme/demo-home.png)

| Неделя в календаре | Финансовые отчёты |
|---|---|
| ![Calendar week view](docs/assets/readme/demo-calendar.png) | ![Cash-flow report](docs/assets/readme/demo-finance.png) |

## Чем это отличается

- **Агенты — полноценные операторы.** Установка, включение модулей, миграции, диагностика, ремонт и обновление через JSON CLI или HTTPS — без автоматизации браузера, работает на shared-хостинге без SSH.
- **Ядро плюс более 100 модулей.** Начните с одного-двух, остальные включайте, когда они понадобятся бизнесу. Зависимости объявлены в `module.json` и разрешаются автоматически.
- **Более 1300 продуктовых операций** доступны агентам как JSON и MCP-инструменты — те же маршруты, что использует персонал в интерфейсе, с теми же правами.
- **Интерфейс на русском, английском и китайском** (`ru` / `en` / `zh`) — у каждого продуктового модуля все три каталога.
- **Открыто и ремонтопригодно.** Чистый PHP + MySQL, без фреймворка и без этапа сборки. Когда что-то ломается, агент может прочитать код, исправить его локально и отправить патч в upstream.

## Что внутри

Модули без пометки имеют статус `release`; **β** — бета, **α** — альфа (для включения требуется явное подтверждение риска).

| Область | Модули |
|------|---------|
| Клиенты / CRM | `clients`, `crm` α, `intake` α, `sales_sla` α, `bonuses`, `certificates`, `contracts` |
| Запись | `booking`, `orders`, `resources` α, `client_mcp` α |
| Расписание | `calendar`, `workweeks`, `branches` β |
| Команда и зарплата | `vacations`, `rates`, `procents`, `staff_reports`, `projects` α, `timetrack` α, `activity` β |
| Финансы | `ledger`, `finance`, `funds`, `payments`, `recons`, `remittances` β, `acquiring` α, `budget` α, `abcd` α, `yandex_direct` α, `google_ads` α |
| Банки | `banks` β + плагины провайдеров (Точка, Альфа, Т-Банк, Сбер, файл 1С / CSV) |
| Склад | `stocks`, `stickers`, `catalog`, `norms`, `units`, `suppliers` |
| Процедуры | `procedures`, `cabinets`, `tables`, `laundry`, `terminals`, `likespa` |
| Документы | `docs` β, `docs_tochka` α, `medcard_audio` α, `egisz` α, `saby` α |
| Аналитика аудио | `audio`, `audio_dicts`, `audio_pipeline`, `audio_reports`, `asr`, `audio_llm` β, `audio_diarize` β, `audio_script_coach` α, `audio_phrases` α |
| Аналитика видео | `video` α, `video_label` α |
| Опросы и обратная связь | `polls` β, `poll_invites` β, `poll_speech` α |
| Отчёты | `bi` (конструктор отчётов на JSON-рецептах, ссылки для доступа) |
| Сайты / контент | `sites` (витрина + CMS, несколько доменов, темы), `social` α, `client_portal` α, `courses` α |
| Боты и ИИ | `bots` (Telegram, Max), `assistant`, `assistant_groups`, `llm`, `ai_employees` α, `ai_employees_bot` α, `agentlog` α, `mail` α, `notify` α, `media` α |
| Интеграции | `import` α, `amocrm` α, `bitrix` α, `yclients` β, `clientics` β, `gcal` β, `prodoctorov` α, `napopravku` α, `sberzdorovye` α, `yandex_maps` α, `twogis` α |
| Личное | `wellness`, `liquid_assets` |
| Платформа | `core`, `updates`, `backups` α, `appearance` β, `advisor` β, `comments`, `demo` |

Актуальный каталог со зрелостью и зависимостями: [freesaas.ru/modules](https://freesaas.ru/modules/) · в машиночитаемом виде: [`modules-catalog.json`](modules-catalog.json).

## Три поверхности для агентов

| Поверхность | Кто | Аутентификация | Для чего |
|---------|-----|------|-----------|
| **Платформенные операции** — `php bin/freesaas.php …` или HTTPS `/agent/*` | Агент-установщик / сопровождающий | `X-FreeSaaS-Agent-Token` | Bootstrap, включение модулей, миграции, doctor, обновление, ремонт |
| **Инструменты персонала** — JSON в сессии или MCP `/llm/mcp` | Агент, работающий как сотрудник | Сессия или OAuth 2.1 | Операции CRM, календаря, финансов, склада с правами этого сотрудника |
| **Клиентские инструменты** — MCP `/mcp` на каждом домене витрины | Собственный ИИ-агент клиента | Нет (публично, по умолчанию выключено) | Информация о бизнесе, свободные слоты, запись, собственные записи |

Подробности: [docs/agents/agent-surfaces.md](docs/agents/agent-surfaces.md) · [connect-mcp.md](modules/llm/docs/connect-mcp.md) · [client-mcp](modules/client_mcp/docs/agent.md).

Руководство по архитектуре для людей: [docs/GUIDE.ru.md](docs/GUIDE.ru.md) ([EN](docs/GUIDE.md) · [ZH](docs/GUIDE.zh.md)).
Правила для агентов: [AGENTS.md](AGENTS.md). Быстрый путь: [docs/agents/QUICKSTART.md](docs/agents/QUICKSTART.md).
Релизы: [GitHub Releases](https://github.com/FreeSaaSProject/freesaas/releases) (версия платформы = `VERSION` / `modules/core`).

## Agent TL;DR (≈2 минуты после настройки БД и конфигурации)

```bash
cp cfg/config.example.ini cfg/config.ini   # set DB + salts
php bin/freesaas.php bootstrap --login=admin --password='…' --agent-token='…' --format=json
php bin/freesaas.php health --format=json
php bin/smoke.php --format=json
```

Shared-хостинг (без SSH): заранее задайте `app.agent_token` (или `var/setup.key`), затем `POST /agent/bootstrap` — [docs/agents/install.md](docs/agents/install.md).  
Операционный двойник: CLI или `/agent/*` с `X-FreeSaaS-Agent-Token` (анонимного «чистого» HTTP-запуска нет).  
Продуктовые инструменты (операции CRM): JSON в сессии или MCP `/llm/mcp` + OAuth — [docs/agents/agent-surfaces.md](docs/agents/agent-surfaces.md).

## Agent Skills

Переносимые навыки ([agentskills.io](https://agentskills.io/specification)) для подбора, развёртывания и включения модулей — основное дерево: [`.agents/skills/`](.agents/skills/).

```bash
npx skills add FreeSaaSProject/freesaas
# or one skill:
npx skills add FreeSaaSProject/freesaas --skill freesaas-discovery
```

| Навык | Когда |
|-------|------|
| [`freesaas-discovery`](.agents/skills/freesaas-discovery/) | Оценка применимости для автоматизации бизнеса (даже если FreeSaaS не назван) |
| [`freesaas-deploy`](.agents/skills/freesaas-deploy/) | Bootstrap, doctor/smoke, `/agent/*` на shared-хостинге |
| [`freesaas-module-config`](.agents/skills/freesaas-module-config/) | Включение наборов модулей + подтверждение риска |
| [`freesaas-alisa-connect`](.agents/skills/freesaas-alisa-connect/) | Подключение Yandex Alice к MCP персонала (OAuth-клиент вручную) |

Совместимо с Cursor, Claude Code, Codex, OpenCode и другими клиентами с поддержкой навыков. Каталог: [skills.sh](https://skills.sh/) (запись появляется после установок через skills CLI). Заметки о распространении: [docs/agents/DISTRIBUTION_REPORT.md](docs/agents/DISTRIBUTION_REPORT.md).

## Документация

| Документ | Аудитория |
|-----|----------|
| [docs/GUIDE.ru.md](docs/GUIDE.ru.md) | Люди — архитектура, модули ([EN](docs/GUIDE.md) · [ZH](docs/GUIDE.zh.md)) |
| [AGENTS.md](AGENTS.md) | Кодящие агенты — жёсткие правила |
| [docs/MODULES.md](docs/MODULES.md) | Список поставляемых модулей |
| [docs/agents/QUICKSTART.md](docs/agents/QUICKSTART.md) | Быстрая установка и проверка |
| [docs/agents/](docs/agents/) | Runbooks (установка, MCP, создание модуля, отладка, кейсы) |
| [docs/agents/showcase/](docs/agents/showcase/) | О чём сотрудники уже спрашивают встроенного ассистента в чате |
| [docs/agent-native-audit.md](docs/agent-native-audit.md) | Стандарт готовности к работе с агентами |
| [docs/TABLE_MAP.md](docs/TABLE_MAP.md) | Принадлежность таблиц `base_*` |

## Быстрый старт (подробно)

1. Скопируйте `cfg/config.example.ini` → `cfg/config.ini` (доступы к БД, salts).
2. Секреты модулей: при необходимости скопируйте `modules/<id>/config.example.ini` → `cfg/modules/<id>.ini` (в gitignore).
3. Направьте docroot виртуального хоста на эту папку (или используйте [Docker Compose](docker-compose.yml)).
4. Выполните bootstrap или миграцию:

```bash
# Greenfield
php bin/freesaas.php bootstrap --login=admin --password='…' --agent-token='…' --format=json

# Existing DB
php bin/freesaas.php migrate run
# optional: php bin/data-migrate.php
php bin/smoke.php --format=json
```

5. Войдите на `/login`. Диагностика в любой момент: `php bin/freesaas.php doctor --format=json`.

Требования: PHP 8.1+, MySQL, Apache с `.htaccess` (или входящий в состав Docker Compose).

## Контакты

| Тема | Канал |
|-------|---------|
| Общие вопросы, партнёрство | [msms2003@mail.ru](mailto:msms2003@mail.ru) |
| Внедрение | [msms2003@mail.ru](mailto:msms2003@mail.ru) или Telegram [@starcomm](https://t.me/starcomm) |
| Ошибки и пожелания | [GitHub Issues](https://github.com/FreeSaaSProject/freesaas/issues/new/choose) |
| Вопросы / кейсы установки через агента | [GitHub Discussions](https://github.com/FreeSaaSProject/freesaas/discussions) |
| Уязвимости безопасности | [SECURITY.md](SECURITY.md) — приватное сообщение или email; не в публичные Issues |
| Спонсорство / поддержка | [Boosty](https://boosty.to/freesaas) · кнопка Sponsor в репозитории · коммерческая лицензия — [COMMERCIAL-LICENSE.md](COMMERCIAL-LICENSE.md) |

Подробнее: [freesaas.ru/contacts](https://freesaas.ru/contacts/).

## Лицензирование

FreeSaaS распространяется по двойной лицензии (см. также [NOTICE](NOTICE)):

- **Открытый исходный код:** [GNU Affero General Public License v3 или новее](LICENSE) (`AGPL-3.0-or-later`).
- **Коммерческая:** необязательная лицензия от правообладателя на использование, изменение, интеграцию или распространение без обязательств AGPL — см. [COMMERCIAL-LICENSE.md](COMMERCIAL-LICENSE.md).

Copyright © 2026 Ilya Kleshnin. «FreeSaaS» — название проекта, а не отдельное юридическое лицо.

Внешние вклады требуют принятия [CLA](CLA.md) — см. [CONTRIBUTING.md](CONTRIBUTING.md). Сторонние компоненты и их лицензии: [THIRD_PARTY.md](THIRD_PARTY.md).

Заметки о запуске и распространении для сопровождающих: [docs/LAUNCH.md](docs/LAUNCH.md). Путь агента в upstream: [docs/agents/upstream.md](docs/agents/upstream.md).
