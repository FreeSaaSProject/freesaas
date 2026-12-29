# SMS hub (`sms`)

Alpha transport. Notify decides; this module queues and drains. Aggregators are `type: sms` plugins.

## Hub

| Path | Permission |
|------|------------|
| `/sms` `/sms/settings` | `sms.manage` + SUPERADMIN |
| `/sms/sends` | `sms.journal` |

Queue: `base_sms_sends` STATUS 1/2/3/100. Cron `sms.drain` every 5 minutes.

Plugin contract: `send(phone, text, opts)`, `status(id)`, `balance()`. Register with `SmsProviders::register` and declare credential `fields`. `/sms/settings` shows those fields for every enabled aggregator. Empty secret fields keep the saved value. Secrets persist in `cfg/modules/<plugin>.ini`.

First plugins: `sms_prostor` (JSON V2), `sms_alfasms` (`push_msg`, token, IP allow-list). Do not use the aggregator cascade; notify owns telegram → max → sms.

## Agent token

GET `/agent/sms/status` `/agent/sms/sends` `/agent/sms/settings`; POST settings.
