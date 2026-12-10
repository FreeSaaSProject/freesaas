# Module `projects` — Agent & Ops Guide

## Overview

`modules/projects/` provides a standalone project registry (`base_projects`) and project membership (`base_project_members`). It has no dependency on CRM, finance, or `timetrack`.

## Visibility & permissions

- `projects.view`: user sees projects where they are an active member, manager, or creator.
- `projects.view_all`: user sees all organization projects.
- `projects.create`, `projects.edit`, `projects.manage_members`, `projects.archive`.

## MCP / `AgentHttp` operations

All routes support JSON via `AgentHttp` and are automatically exposed on `/llm/mcp`:

- `GET /projects` (`projects.list`): `status` (`active|paused|completed|archived|all`, default `active`), `q`, `member_id`, `manager_id`, `limit`, `offset`.
- `POST /projects/new` (`projects.create`): `name`, optional `code`, `aliases`, `description`, `status`, `manager_user_id`.
- `GET /projects/{id}` (`projects.get`): project details, active members, and `projects.card.sections` extensions.
- `POST /projects/{id}/edit` (`projects.update`): partial update or `action=archive`.
- `GET/POST /projects/{id}/members` (`projects.members.list`, `projects.members.save`).

## Extension hooks

- `EventBus::emit('projects.card.sections', ['project' => $project, 'viewer_id' => $viewerId, 'sections' => [], 'json_sections' => []])` — used by `timetrack` and future modules to attach summary blocks to the project card.
