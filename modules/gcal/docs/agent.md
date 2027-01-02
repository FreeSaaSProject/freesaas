# Google Calendar (`gcal`)

Sync staff my-tasks (TYPE=2), optional calendar visits/blocks and advance orders into personal Google Calendars. Soft: workweeks shift windows as availability; foreign FreeSaaS events mirrored read-only via shared Google calendar (`instance_id` stamp).

OAuth app credentials in `cfg/modules/gcal.ini`; per-staff connect stays browser OAuth.

## Enable

```bash
cp modules/gcal/config.example.ini cfg/modules/gcal.ini
php bin/freesaas.php module enable gcal --format=json
php bin/freesaas.php migrate run --module=gcal --format=json
php bin/freesaas.php health --module=gcal --format=json
```

## Setup (Cloud Console checklist)

1. Google Cloud project → enable **Google Calendar API**.
2. OAuth consent screen (Testing + test users is enough for internal staff).
3. Create **Web application** OAuth client; add Authorized redirect URI exactly as shown on `/gcal/settings` (default `https://{host}/gcal/oauth`).
4. Paste Client ID/Secret on `/gcal/settings`, enable sync, toggles (tasks/events/orders/availability).
5. Each staffer opens **Connect Google** while logged into FreeSaaS as themselves (agents cannot finish this step — `ask_user`).

Optional: `task_times_enabled=1` shows execution date + start/duration on the comment ticket controls (and ticket edit) when the editor **or a responsible** has GCal connected (curator alone is not enough). Changes are logged as STATUS_UPDATE comments like deadline. `DT_DEADLINE` stays the due date; timed slot uses `DT_STARTLINE`+`TIME_SEC`. Deadline-only tasks still pack into workday slots.

## Sync authority

Local edits enqueue outbound and set `outbound_pending`. Inbound (Google→local) applies only when Google **etag changed** and there is no pending queue/outbound — so moving/disabling a task in FreeSaaS is not silently overwritten by a stale Google event. Soft-delete deletes the Google event.

## Cross-instance

Events carry private props `integration=freesaas_gcal` + `instance_id`. Another FreeSaaS install connected to the same staff Google calendar creates read-only mirror tickets (`[sys:gcal_ext]`) and respects `allow_parallel` for occupancy.

## Platform agent repair (Surface A — `agent_token`)

```bash
curl -sS -H "X-FreeSaaS-Agent-Token: $TOKEN" "https://example.com/agent/gcal/status"
curl -sS -H "X-FreeSaaS-Agent-Token: $TOKEN" "https://example.com/agent/gcal/settings"
curl -sS -X POST -H "X-FreeSaaS-Agent-Token: $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"enabled":true,"client_id":"…","client_secret":"…"}' \
  "https://example.com/agent/gcal/settings"
curl -sS -X POST -H "X-FreeSaaS-Agent-Token: $TOKEN" \
  -H "Content-Type: application/json" -d '{"limit":20}' \
  "https://example.com/agent/gcal/queue/drain"
```

## Product session JSON

See `module.json` → `agent.ops` — Surface B.

## Related: workweeks horizon

Per-staff `SHIFT_PLAN_HORIZON_DAYS` (user edit) + `workweeks.default_shift_plan_horizon_days`. Daily cron emits `notify.event` `workweeks.shift_horizon_gap` when shifts are missing; top-bar notices for assigners.
