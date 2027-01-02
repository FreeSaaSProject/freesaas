# Module `projects` — Agent & Ops Guide

## Overview

`modules/projects/` provides a standalone project registry (`base_projects`) and project membership (`base_project_members`). It has no dependency on CRM, finance, or `timetrack`.

## Visibility & permissions

- `projects.view`: user sees projects where they are an active member, manager, or creator.
- `projects.view_all`: user sees all organization projects.
- `projects.create`, `projects.edit`, `projects.manage_members`, `projects.archive`.

### Personal projects

`base_projects.OWNER_USER_ID > 0` marks a personal project: only its owner can see or open it (`projects.view_all` and `SUPERADMIN_ACCESS` do not help), it has no members and writes no activity events. The owner is set on creation and never changes. `INSTRUCTIONS` go to the assistant in every chat of the project; `MEMORY_ISOLATED = 1` keeps its chats out of the recall of other chats and back. Always check `ProjectsRepository::canUserAccess()`; do not query `base_projects` directly.

## MCP / `AgentHttp` operations

All routes support JSON via `AgentHttp` and are automatically exposed on `/llm/mcp`:

- `GET /projects` (`projects.list`): `status` (`active|paused|completed|archived|all`, default `active`), `q`, `member_id`, `manager_id`, `limit`, `offset`.
- `POST /projects/new` (`projects.create`): `name`, optional `code`, `aliases`, `description`, `status`, `manager_user_id`.
- `GET /projects/{id}` (`projects.get`): project details, active members, and `projects.card.sections` extensions.
- `POST /projects/{id}/edit` (`projects.update`): partial update or `action=archive`.
- `GET/POST /projects/{id}/members` (`projects.members.list`, `projects.members.save`).

## Links to other entities

- `base_project_links` (`PROJECT_ID`, `ENTITY_TYPE`, `ENTITY_ID`, `NOTE`, `CREATED_BY`, `CREATED_AT`): polymorphic project ↔ entity link. Attaching an existing pair only updates its note.
- Entity types come from EventBus `projects.link_types.collect` (`ProjectLinksRegistry`). Each entry has `type`, `label`, `module`, optional `permission`, `resolve(ids)` (title / subtitle / url / badge) and `search(q, limit)` for the picker. Types the viewer has no permission for are hidden.
- Core tickets: type `ticket` (`base_news` TYPE=2, `ProjectTickets`; permission `core.news`). The project card lists them with status, deadline and an **Overdue** badge (open = `STATUS=1` and `DT_DEADLINE` in the past) plus an open/overdue summary (`tickets_summary` in `GET /projects/{id}` JSON). Attach by id via the form on the card or `POST /projects/{id}/links` `action=attach&entity_type=ticket&entity_id=<news id>`; attach is rejected unless the item is a visible TYPE=2 leaf (optional per-type `validate(id): ?string` in the `projects.link_types.collect` entry). Link opens `/news/{id}`.
- Entity cards that show the projects widget: `client`, `poll`, `poll_invite`, `crm_company`, `crm_deal`, `calendar_event`.
- Ops: `projects.entity_links.save` (`POST /projects/entity-links`: `action=attach` with `project_id`, `entity_type`, `entity_id`, optional `note`; or `action=detach` with `project_id`, `link_id`). `projects.links.save` (`POST /projects/{id}/links`) takes the same actions without `project_id`. Both need `projects.edit`.
- Visibility: a link shows only for projects the viewer can access (`ProjectsRepository::canUserAccess`).

## Extension hooks

- `EventBus::emit('projects.card.sections', ['project' => $project, 'viewer_id' => $viewerId, 'sections' => [], 'json_sections' => []])` — used by `timetrack`, `assistant` (own chats of the viewer, needs `memory`; the JSON answer has only their number and a link) and future modules to attach summary blocks to the project card.
