# Module `saby` — Agent & Ops Guide

## Overview

`modules/saby/` polls the Saby (SBIS) API and mirrors actionable items into one FreeSaaS ticket (`base_news`) as comments (`base_comments`). Requires `core` and `comments`. Alpha.

Item kinds (`base_saby_items.KIND`, labels `saby.kind.*`):

- `task`: tasks from СБИС.СписокЗадач (tasks and service requests).
- `doc`: documents waiting for signature (carry a number or a sum).
- `eln`: sick leaves (ELN) from SFR proactive notices (SEDO subtypes `Allowance` / `ДокументСЭДО`). Event-based, from СБИС.СписокИзменений.
- `msg`: unread document messages.

## Configuration

- Secrets and ids live in `cfg/modules/saby.ini`, section `[saby]` (gitignored). Template: `modules/saby/config.example.ini`.
- Keys: `app_client_id`, `app_secret`, `secret_key` (service connection from Saby → Settings → Security → Connections to Saby); `employee_id` / `employee_fio` (optional task owner for СБИС.СписокЗадач, empty = token owner); `ticket_id` (0 = auto-create on the first item); `status_in_work_id`, `status_done_id` (0 = auto-detect from `base_news_statuses`); `poll_minutes` (default 15). Cursor keys (`last_event_id`, `last_event_dt`, `last_doc_id`) are managed automatically.
- UI: `/saby/settings`, gated by `SUPERADMIN_ACCESS` + `saby.manage`. Secrets are masked on read.

## Ops

- `saby.settings.get`: `GET /saby/settings` (secrets masked, ticket id, item counters).
- `saby.settings.save`: `POST /saby/settings` with `action=save` and the ini keys above. A masked secret keeps the stored value.
- `saby.sync.run`: `POST /saby/sync` runs one poll now.

## Poll cycle

Cron `saby.poll` runs every `poll_minutes`. It does nothing while the module is not configured.

1. Read remote items (tasks, documents, ELN changes, messages) through `SabyClient`: service OAuth to `online.sbis.ru/oauth/service/`, then RPC to `online.sbis.ru/service/?srv=1`.
2. Ensure the ticket. If `ticket_id` is empty and there are items, create the ticket and save its id. If the saved ticket was deleted, create a new one.
3. New items get a comment. Known items are updated when their content hash changes.
4. Close items that disappeared from Saby. `task`, `doc` and `msg` get a completed mark in the comment and are disabled. `eln` is never auto-closed, because it is event-based.
5. Switch the ticket status: in-work while items are active, done otherwise (configured ids or auto-detected).
6. Reset view marks on any new, updated or closed item, so superadmins see the ticket again.

## Tables

- `base_saby_items`: one row per (`KIND`, `EXTERNAL_ID`) with the content hash, the linked comment, the source URL and close state.

## Troubleshooting

- Cron reports `not_configured`: fill `cfg/modules/saby.ini`.
- Auth error «Empty token in Saby auth response»: check `app_client_id`, `app_secret` and `secret_key`.
- Ticket missing: the next poll recreates it when there are active items.
