# News

Product module `news`: staff feed of articles, tickets, and direct messages, plus ticket statuses, likes, views, and my-tasks habits. Disableable. `comments`, `contracts`, `staff_reports`, `ai_employees`, `saby`, and `gcal` require it. Home still opens when this module is off; feed widgets and unread chips are not registered.

Public ids stay `core.news*` (permissions, agent ops, hooks `core.news_item.*` and `core.news.feed_chips`).

## Enable

```bash
php bin/freesaas.php module enable news --format=json
```

Existing databases that already have `base_news` get `news=1` from a core migration when the key is still unset. A fresh install does not create those tables until this module is enabled.

## Dependencies

- Requires: `core`
- Soft: `bots` (my-tasks bot and habit reminders), `comments` (threads on cards), `gcal` (timed tasks), `contracts` (offer fields on tickets)

## Tables

| Table | Role |
|-------|------|
| `base_news` | Articles, tickets, messages, folders |
| `base_news_statuses` | Ticket workflow statuses |
| `base_news_logs` | Body versions |
| `base_news_checklist` | Checklist items |
| `base_views` | Read and sign marks |
| `base_likes` | Likes on news and comments |

## Human UI

- Feed `/news`, card `/news/{id}`, statuses `/news-statuses`, access grant `/ops/access-extend`.

## Agent JSON

Session auth; `?format=json` or `Accept: application/json`. Ops keep the `core.news*` ids. Habit reminders: `core.jobs.habits_reminders` at `/core/jobs/habits-reminders`. CLI: `php bin/freesaas.php news habits-reminders [--simulate]`.
