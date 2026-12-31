# FreeSaaS table ownership map

Runtime code uses **`base_*` tables only** (plus platform probes via `information_schema`). Each product module owns the tables listed in its `module.json` → `tables` — **exclusive ownership** for uninstall dump/DROP. Listing a table another module already owns is a validate error. Using or `ALTER`ing a foreign table is fine; document that here and **omit** it from `tables[]`.

| Table(s) | Owner module | Notes |
|---|---|---|
| `base_users`, `base_admin_statuses`, `base_modules`, `base_schema_migrations`, `base_news*`, `base_views`, `base_user_prefs` | core | Auth, registry, news/tickets, prefs; staff `bday` (unix) + `show_bday_in_cal` (calendar markers) |
| `base_edge_hosts` | core | Edge workers hosts (gateway URL, key, secret, SPKI pin, services asr/video, per-service last status); `app/EdgeHosts.php` |
| `base_comments` | comments | Comment threads on news items |
| `base_comments` / `base_users` / `base_news` (usage) | contracts (indexes/columns + UI) | No owned tables; offer workflow over comments/news; `IS_ACCEPTOR` on users; indexes on comments. Uninstall must not DROP news/comments |
| `base_users` site/tips (`photo`, `site_descr`, `link_ok`) | likespa (columns + UI) | Added by likespa migration; staff edit via `core.user_edit.*` |
| `base_users` procedure restricts (`RESTRICT_TYPES*`, `RESTRICT_PROCS`) | procedures (columns + UI) | Added by procedures migration; only when procedures enabled |
| `base_staff_bracelets` | terminals | Staff NFC UID ↔ user (no column on `base_users`) |
| `base_clients`, `base_client_statuses`, `base_shopusers_tags`, `base_client_tag_links`, `base_client_channels`, `base_client_verifications` | clients | CRM clients; login = phone (optional — any channel is enough); `base_client_channels` = Telegram/Max/WhatsApp/email/extra phones; `base_client_statuses.block_online` gates storefront booking; `trust_tier` = verified\|unverified for messenger inbound; `base_client_verifications` = corporate email challenge codes |
| `base_clients` source columns (`source_id`, `source_descr`, `referred_by_client_id`) | acquisition (ALTER + UI) | Soft; only when acquisition enabled; not in acquisition `tables[]` |
| `base_promo_sources`, `base_calls` | acquisition | First-touch channels + inquiry/call journal |
| `base_account_moves.ID_SOURCE` | acquisition (ALTER + UI) | Soft ROMI tag on DPS; not owned by acquisition |
| `base_crm_deals.configurator_json`, `base_site_hosts.configurator` | configurator (ALTER + UI) | Picks of a lead / deal and the widget switch of a site host; `configurator` has `tables: []`, columns are never dropped |
| `base_crm_companies`, `base_crm_company_contacts`, `base_crm_company_tags`, `base_crm_company_tag_links`, `base_crm_pipelines`, `base_crm_stages`, `base_crm_deals`, `base_crm_deal_contacts`, `base_crm_custom_fields`, `base_crm_custom_values`, `base_crm_notes`, `base_crm_stage_history`, `base_crm_links` | crm | Sales CRM (companies/deals/leads via pipeline kind); contacts stay in `base_clients`; company tags are CRM-owned (not client labels); `base_crm_links` = deal/company → foreign records (tickets in `base_news`). Not `base_suppliers` / `base_orders`. |
| `base_intake_sources`, `base_intake_requests` | intake | Webhook intake sources (code + secret) and request journal (payload, status, linked `base_crm_deals` / `base_clients` ids) |
| `base_crm_deal_products`, `base_crm_robots` | crm | Deal line items (opt-in `deal_products=1`, soft catalog `product_id`) and «stage entered → action» robots (opt-in `robots=1`) |
| `base_crm_communications` | crm | Outbound/inbound contact log per client/deal; `touch_kind` initiative\|reply; opt-out + initiative frequency limit via `checkContact` (`CrmCommunicationsRepository`) |
| `base_crm_activities` | crm | Opt-in sales-desk activities on deals (call/meeting/reminder/task); due/done; counters overdue/today/no-act |
| `base_crm_deal_products` | crm | Opt-in deal line items; amount recalc when `deal_products=1` |
| `base_crm_robots`, `base_crm_robot_runs` | crm | Opt-in stage-entry robots (create_activity/add_note/notify) when present |
| `base_ai_employees`, `base_ai_emp_tokens`, `base_ai_emp_revisions`, `base_ai_emp_memories`, `base_ai_emp_memory_links`, `base_ai_emp_skills`, `base_ai_emp_kb_items`, `base_ai_emp_kb_bindings`, `base_ai_emp_task_leases`, `base_ai_emp_goals`, `base_ai_emp_approvals`, `base_ai_emp_journal`, `base_ai_emp_qa_sessions`, `base_ai_emp_qa_messages`, `base_ai_emp_qa_series`, `base_ai_emp_task_usage`, `base_ai_emp_managers`, `base_ai_emp_recommendations`, `base_ai_emp_trigger_dedupe` | ai_employees | Digital employee cards (incl. `INFERENCE_JSON` defaults), runtime tokens (hashed; optional `QA_SESSION_ID`/`QA_TASK_ID`/`QA_ATTEMPT_ID`/`QA_SERIES_ID` for scoped QA oneshots), versioned revisions, memory/skills/KB (FULLTEXT), task leases (tasks are `base_news` TYPE=2), goals, approvals, work journal, QA sandbox sessions/messages/series (USD budget; `META_JSON.isolation` dry_runs/tool_calls/deferred), per-attempt runtime token usage (incl. failed/429 + cost_usd), multi-manager hierarchy (`base_ai_emp_managers`), Dry Run recommendations (`base_ai_emp_recommendations`), trigger dedupe/cooldown (`base_ai_emp_trigger_dedupe`) |
| `base_bitrix_sync_state`, `base_bitrix_outbox`, `base_bitrix_webhook_events` | bitrix | Bitrix24 dual-run bridge (id map → `import` `base_import_id_map`) |
| `base_amocrm_sync_state`, `base_amocrm_outbox`, `base_amocrm_webhook_events` | amocrm | AmoCRM/Kommo dual-run bridge (id map → `import` `base_import_id_map`) |
| `base_clientics_sync_state`, `base_clientics_outbox`, `base_clientics_webhook_events` | clientics | Clientics dual-run bridge (id map → `import`; optional WaitingList→CRM) |
| `base_prodoctorov_doctors`, `base_prodoctorov_services`, `base_prodoctorov_appointments`, `base_prodoctorov_sync_log` | prodoctorov | ProDoctorov / MedFlex doctor & service bindings, inbound booking map, sync log |
| `base_yandex_maps_branches`, `base_yandex_maps_services`, `base_yandex_maps_appointments`, `base_yandex_maps_sync_log` | yandex_maps | Yandex Maps / Yandex Business branch & service export bindings, inbound booking map, sync log |
| `base_twogis_branches`, `base_twogis_services`, `base_twogis_appointments`, `base_twogis_sync_log` | twogis | 2GIS / 2GIS Pro branch & service export bindings, inbound booking map, sync log |
| `base_napopravku_doctors`, `base_napopravku_services`, `base_napopravku_appointments`, `base_napopravku_sync_log` | napopravku | NaPopravku RTA API doctor & service bindings, inbound appointment map, sync log |
| `base_sberzdorovye_doctors`, `base_sberzdorovye_services`, `base_sberzdorovye_appointments`, `base_sberzdorovye_sync_log` | sberzdorovye | SberZdorovye Partner API doctor & service bindings, ticket map, exchange log |
| `base_web_pages` | websearch | Addresses a user may open (search results, links) with the page text; `OWNER_USER_ID`, purged after 7 days |
| `base_fact_checks` | factcheck | Own fact checks with verdicts, sources and quotes (`RESULT` JSON, `OWNER_USER_ID`) |
| `base_yandex_direct_account`, `base_yandex_direct_month` | yandex_direct | Yandex Direct accounts (token stored encrypted) + monthly spend/clicks/impressions (`PERIOD` = YYYY-MM) |
| `base_google_ads_account`, `base_google_ads_month` | google_ads | Google Ads accounts (customer id) + monthly spend/clicks/impressions pushed by Ads Script (`PERIOD` = YYYY-MM) |
| `base_import_id_map`, `base_import_batches`, `base_import_batch_items`, `base_import_mapping_cache` | import | Canonical ext↔local id map + POS/tabular batch journal |
| `base_categories`, `base_products`, `base_product_relations` | catalog | Categories / products / relations. Column `base_products.onec_id` is written via `terminals` (product edit section); catalog create/update leave it untouched so values survive module disable. Optional `COVER_URL` (storefront/cover image URL string). |
| `base_units` | units | UoM dictionary |
| `base_suppliers` | suppliers | Suppliers dictionary |
| `base_stocks` | stocks | Warehouses + leftovers |
| `base_acts2_in` / `base_acts2_out` / `base_good_sticker_*` | stickers | Receipt/writeoff acts + sticker lines |
| `base_good_defaults` | norms | Procedure → material norms |
| `base_laundry_accounts` / `base_laundry_item_types` / `base_laundry_moves` / `base_laundry_shipments*` / `base_laundry_returns*` | laundry | Wash-cycle linen SoT (ship/accept by type) |
| `base_term_scans` | likespa | Terminal scans / promoter conversion (disableable) |
| `base_staff_bracelets` / `base_comments` / `base_news` (usage) | likespa (staff debts scan) | No owned tables; cron/UI posts 1C folio debts as comments when `staff_debts_enabled` |
| `base_site_hosts` | sites | Public site registry: `kind` storefront\|external, extra `origins`, theme, home promo, catalog root(s), phone. Storefront resolve by `HTTP_HOST` only for `kind=storefront` |
| `base_webanalytics_hosts`, `base_webanalytics_goals`, `base_webanalytics_host_acl`, `base_webanalytics_daily`, `base_webanalytics_pages`, `base_webanalytics_countries`, `base_webanalytics_sources`, `base_webanalytics_utm`, `base_webanalytics_tech`, `base_webanalytics_events`, `base_webanalytics_uniques`, `base_webanalytics_salts` | webanalytics | Per-host tracking flags + daily aggregates (no raw hits). Optional HLL uniques + daily salt. FK host_id → `base_site_hosts` |
| `base_promopages` | sites | Public promo / LP pages (home content via `base_site_hosts.promo_id`) |
| `base_page_categories` | sites | Site articles tree; `site_host_id` (0 = all hosts) |
| `base_redirects` | sites | Site URL redirects; `site_host_id` (0 = all hosts) |
| ~~`base_system`~~ (legacy) | — | Settings moved to ini: company → `[app] instance`; SEO/tel → `[sites]`; work hours → `[calendar]`; flyer/promo/free ticket → `[likespa]`; day bounds → `[audio_reports]`. Copied by `*_from_base_system` migrations; the table is no longer owned by any module — drop it as a foreign table in `/db` after migrate |
| `base_terminals`, `base_bracelets`, `base_terminals_activations` | terminals | Device registry + locker bracelet UIDs (disableable) |
| `base_termloads`, `base_fullstats`, `base_fullstats_ticket_types` | terminals | Therm occupancy / ticket visits (+ `CLIENT_PHONE` / `CLIENT_VISITOR_CODE` from workload for map glue) |
| `base_term_orders` | terminals (legacy) | Old Volga Termy feed; table may remain, UI/import removed |
| `base_client_onec_bindings` | terminals | Current 1C ticket ↔ client (ephemeral TTL; no ALTER `base_clients`) |
| `base_client_onec_map` | terminals | Durable 1C ticket (`ID1C_USER`) ↔ `client_id` (+ optional `visitor_code` for guest→ticket) |
| `base_staff_bracelets` | terminals | Permanent staff NFC UID ↔ `base_users.id` (no ALTER `base_users`) |
| `base_staff_report_profiles` | staff_reports | Per-position quality report config (traffic lights) |
| `base_tables` | tables | Massage tables; optional `ID_TABLE` |
| `base_records*` (split by domain) | audio / audio_dicts / audio_pipeline / audio_reports / audio_llm | Shared naming; ownership by domain |
| `base_records_badges`, `base_badge_assignments`, `base_records_reviews`, `base_records_balances`, `base_audio_video_effects` | audio | Badges, assignments; storage settings in `cfg/modules/audio.ini`; records disabled by video absence alerts (restored by an accepted appeal) |
| `base_records_coverage_profiles` | audio_pipeline | Per-status / per-staff coverage overrides |
| `base_asr_leases` | audio_pipeline | One active ASR lease per record across pull + push channels |
| `base_asr_push_workers` | audio_pipeline | Legacy push ASR workers; copied into `base_edge_hosts` (not read anymore) |
| `base_records_probe_runs` | audio_pipeline | Explicit ffprobe PLAYTIME/VOLUME probe journal (agent/LongJob only; not normal ASR) |
| `base_records_speakers`, `base_records_speaker_segments`, `base_records_cue_speakers` | audio_diarize | Per-record diarization (local speaker ids, embeddings, cue map) |
| `base_records_speaker_profiles` | audio_diarize | Staff voiceprint centroids (WeSpeaker embeddings) for match / orphan bind |
| `base_records_speaker_samples` | audio_diarize | Manual (and later diarize) enrollment clips → embed → profile build |
| `base_diarize_leases`, `base_diarize_requests` | audio_diarize | Edge embed leases (+ legacy file-diarize queue; product path is ASR-DIA) |
| `base_asr_dia_runs` | audio_diarize | ASR-DIA journal (Nemotron → ASR → CAM++; enrollment + matched ID) |
| `base_records_llm_studies`, `base_records_llm_study_results` | audio_llm | LLM studies over transcripts + cyclic templates |
| `base_script_coach_runs`, `base_script_coach_artifacts`, `base_script_coach_proposals` | audio_script_coach | Day investigation jobs + LLM dict enrichment proposals |
| `base_records_phrases`, `base_records_phrase_days` | audio_phrases | Top N-gram harvest (coach is soft successor for script enrichment) |
| `base_events` / `base_event_items` | calendar | Visit/block shell + planned basket; `KIND` visit\|meeting\|block (`meeting` = staff meetings, opt-in `meetings_enabled`) |
| `base_event_attendees` | calendar | Meeting attendees (`event_id`, `user_id`, `status` pending\|accepted\|declined); only for `base_events.KIND='meeting'` |
| *(none)* | sales_sla | Read-only KPIs over `base_crm_deals` / `_stages` / `_notes` / `_communications` / `_activities`; SLA hours in `cfg/modules/sales_sla.ini` |
| `base_event_bonus` | bonuses | Bonus intent per calendar visit |
| `base_cabinets` | cabinets | Rooms; staff `skin`; stocks `ID_CABINET` |
| `base_resources` / `base_product_resources` / `base_resource_allocations` | resources | Shared bookable capacity; product requirements; order/event/procedure occupancy |
| `base_workweeks` | workweeks | Shifts |
| `base_procent_history` | rates | Specialist pay rates |
| `base_staff_plans` | rates | Month plan ₽, norm ₽/hour, bonus tiers JSON; `SOURCE` (`manual\|budget`) is owned by rates — `budget` writes sums only via the `budget.income.saved` event |
| `base_procedures*` | procedures | Types + journal + `base_procedure_restores` schema; restore UI/settlement in likespa |
| `base_media_attachments` / `base_media_requirements` | media | Image attachments by owner table+id (`VISIBILITY`, `PUBLIC_TOKEN` for `/media/o/{id}/{token}`); photo requirements on type/product scopes |
| `base_payments` | payments | Staff settlements |
| `base_payment_move_links` | payments | Multi-allocation payments ↔ ledger moves |
| `base_bonus_moves` | bonuses | Client loyalty ledger (credit/debit, event settle) |
| `base_certificates` / `base_certificate_ledger` | certificates | Gift certificates + money ledger (issue/spend/expire/undo) |
| `base_orders.ID_SERT` | orders (column) / certificates (write) | Optional link to certificate used on checkout |
| `base_telegram_sends` | bots | Outbound TG/Max queue (`BOT_SOURCE` 1=client, 2=staff; `BOT_CODE` pins a registry bot) |
| `base_bot_links` | bots | Messenger chat ids for staff/clients (no ALTER `base_users` / `base_clients`) |
| `base_bot_chat_state` | bots | Per-chat FSM pending mode for bot plugins |
| `base_mail_sends` | mail | Outbound email queue (`STATUS` 1 pending, 2 sent, 3 error, 4 bounced, 100 skipped); `ACCOUNT_ID` optional mailbox SMTP; `MESSAGE_ID` for DSN match; META_JSON holds CRM company/deal |
| `base_mail_accounts` | mail | IMAP + per-mailbox SMTP/From (`EMPLOYEE_ID` 0 = shared; passwords masked in API) |
| `base_mail_drafts` | mail | Outbound drafts (`STATUS` draft|pending_approval|approved|sent|rejected|discarded); send after outreach approval; META_JSON CRM bind |
| `base_mail_messages` | mail | Inbound IMAP messages; unique `(ACCOUNT_ID, IMAP_UID)`; optional `CLIENT_ID` |
| `base_mail_invalid` | mail | Permanent bounce / invalid address blocklist (`ADDR` unique; `CLEARED_AT=0` active) |
| `base_bot_chats` | bots | Known messenger group chats (targets for notify / staff bots) |
| `base_bot_inbound` | bots | Thin inbound/outbound messenger journal for ClientContext + handoff threads |
| `base_bot_auth_log` | bots | Capped ring buffer of chat link/auth attempts (phone / link-code; ≤200 rows, 14d TTL) |
| `base_notify_rules` | notify | Notification/confirm rules (conditions, targets, stages, template) |
| `base_notify_deliveries` | notify | Delivery journal (`CLIENT_ID` about / `RCPT_KIND`+`RCPT_ID` to whom) |
| `base_notify_tasks` | notify | Confirmation tasks (stages, outcomes, bot message edit) |
| `base_notify_templates` | notify | Message template library (bot / email / SMS variants) |
| `base_notify_cascade` | notify | Cascade runs: current step, wait, stop on reply |
| `base_sms_sends` | sms | SMS queue (`PHONE`, `TEXT`, provider message id, status) |
| `base_messages_accounts`, `base_messages_chats`, `base_messages_participants`, `base_messages_items`, `base_messages_reactions`, `base_messages_attachments`, `base_messages_contacts`, `base_messages_contact_links`, `base_messages_groups`, `base_messages_group_members`, `base_messages_devices`, `base_messages_outbox`, `base_messages_sync`, `base_messages_drafts` | messages | Personal inbox owned by `USER_ID`: channel accounts (optional `EDGE_HOST_ID` + `SLOT` for the bound window, `INGEST_MODE` all or connected), dialogs (`CONNECTED`, `CONTACT_MANUAL` when the owner set or cleared the contact, `PHOTOS_AT` after a photo fill), both sides of the history (`FORWARDED`, `FORWARD_FROM`), reactions, attachment metadata and the stored photo file, personal contacts (optional phone and email) and groups, Mac device tokens (`fsmg_*`), outbound queue, sync cursors, drafts |
| `base_fit_recipes` / `base_fit_recipe_items` | wellness | Own recipes + composition; synthetic food via `base_fit_foods.ID_SOURCE_RECIPE` |
| `base_vacations` | vacations | Leave register |
| `base_fit_*` / `base_healths_*` | wellness | Personal food/workouts/weight/goals + health diaries (strict `ID_USER`) |
| `base_accounts*` / `base_account_*` | ledger | Accounts, move types, moves, move splits (`base_account_move_splits`), reconciliations (day board UI: optional module `recons`, no own tables). RM-11: `PERIOD_LOCKED*` on `base_account_reconciliations`; staff ACL `base_account_user_acl`; narrow DPS revisions `base_ledger_move_revisions`. RM-01 flags on moves: `IS_SPLIT`, `IS_REFUND`, `REFUND_OF_MOVE_ID`, `ID_PROCEDURE_TYPE` (optional finance direction = `procedure_type` id), `DT_LINKED_RECEIVE`. RM-02 accrual on moves: `DT_ACCRUAL_START`, `DT_ACCRUAL_END`, `ACCRUAL_MONTHS` (1–24). Move-type payroll: `FOT_KIND` (1=bank / 2=cash payout family — not a second checkbox), `IS_PAYROLL_BURDEN` (employer PIT/NDFL & contributions for P&L-by-direction). Move-type default P&L direction: `base_account_move_types.ID_PROCEDURE_TYPE` (= `procedure_type` id; new moves inherit; type edit can push to all DPS of that type). |
| `base_opiu_overrides` | finance | Manual P&L line overrides (YM + branch + line/type); badge in `/finance/balance` |
| `base_remittance_agreements` / `base_remittance_batches` | remittances | Agency remittance contracts + per-move reconcile batches (UI on `/ledger/moves`; `ACK` = staff know about a remaining mismatch) |
| `base_funds` / `base_fund_movements` | funds | Funds tree + movements (incl. ACCRUE / transfers) |
| `base_fund_rules` / `base_fund_type_map` | funds | Accrual rules; ledger type → fund map |
| `base_budget_articles` | budget | Budget articles (code, kind, section, behavior, ledger `ID_TYPE`, scope) |
| `base_budget_plans` / `base_budget_plan_lines` | budget | Month plan per `(PERIOD_YM, ID_BRANCH)` + lines per article (`MODE` pct/amount, `PCT`, `AMOUNT`) |
| `base_budget_plan_revisions` | budget | Plan change history (`LINES_JSON`, `HAD_FLOWS`) per month and branch |
| `base_budget_income_plans` | budget | Income plan header per `(GRAIN month\|week, PERIOD_YM, WEEK_START, ID_BRANCH)` + `NOTE`; the month is the source of truth, weeks are its day shares |
| `base_budget_income_plan_lines` | budget | Income plan lines per `METRIC_ID` (registry metric or `staff:*` / `sg:{user}:{good}` / `good:*` / `cat:*`): `PLAN_VALUE`, `PLAN_COUNT`, `PLAN_AMOUNT` |
| `base_planner_models` | planner | Interactive planning draft per `(PERIOD_YM, ID_BRANCH)`: profile, baseline kind, coefficient snapshot `BASE_JSON`, three scenarios and locks in `STATE_JSON` |
| `base_tinvest_accounts` / `base_broker_snapshots` / `base_broker_positions` | liquid_assets | T-Invest bindings + broker portfolio snapshots |
| `base_bank_connections` / `base_bank_account_links` / `base_bank_tx_map` | banks | Bank OAuth connections, account links, statement→move map |
| — (read models) | finance / procents | Reports over ledger/rates/procedures |
| `base_bi_shares` | bi | Live share tokens for BI report families |
| `base_bi_family_defs` | bi | BI recipe overrides/customs (`RECIPE_JSON`); shipped defaults live in owning modules (`modules/*/recipes/bi/`) via EventBus `bi.recipes` |
| `base_client_mcp_sessions` | client_mcp | Public MCP client sessions (hashed `client_token`, `SITE_HOST_ID`, phone, session order ids) |
| `base_client_mcp_hosts` | client_mcp | Per-storefront-host MCP settings (`SITE_HOST_ID` → on/off, name, consent link, disabled tools) |
| `base_orders` | orders | Website/cart orders (admin UI + storefront `sites` checkout via `OrdersRepository::create`) |
| `base_polls` | polls | Poll definition tree (EL_TYPE poll/question/answer) |
| `base_poll_scopes` | polls | Root poll template scopes (`company` CRM / `project`); no rows = general (visible everywhere) |
| `base_poll_invites` | poll_invites | Poll invite instances + answers in DATA_OPTS |
| `base_doc_defs` / `base_doc_def_versions` | docs | Document definitions (kind, trigger, scope) + immutable schema/template versions |
| `base_doc_instances` / `base_doc_field_index` | docs | Filled documents incl. medcards (`PAYLOAD` JSON, frozen print, QR hashes) + narrow search index |
| `base_doc_proposals` | docs | Pending autofill values (audio/LLM/import) awaiting staff accept |
| `base_clients` / `base_procedures` / `base_events` / `base_records` (read) | docs | Merge context + spawn triggers; no medical columns added to these tables |
| `base_video_workers`, `base_video_models`, `base_video_posts`, `base_video_cameras`, `base_video_jobs`, `base_video_alerts`, `base_video_detections`, `base_video_train_sessions`, `base_video_appeals` | video | Posts (N cams, ZONE_STATE), schedule+reaction in SETTINGS_JSON, YOLO/RF-DETR jobs, interactive train, absence alerts (STAFF_ID, LEVEL, ACK_*) + appeals; media under `var/video/` |
| `base_video_label_projects`, `base_video_label_images` | video_label | LabelForge-style projects; requires `video` for storage/infer |
| `base_cron_job_state`, `base_cron_runs` | core | Platform cron: per-job state + run journal (`/cron/tick`, UI `/cron`) |
| `base_likes` | core | News / comment likes (`LikesRepository`) |
| `base_user_login_links` | core | One-time staff login links (`php bin/freesaas.php user login-link`) |
| `base_oauth_clients`, `base_oauth_codes`, `base_oauth_tokens` | llm | OAuth2 clients / codes / tokens for MCP `/llm/mcp` and external agents |
| `base_llm_usage` | llm | Tokens and cost of every LLM call by day, user, profile, model and module (`LlmUsage`, `/llm/usage`); no request texts |
| `base_llm_mcp_writes` | llm | Writes made over MCP with a key and their results (`McpPeer::once`), kept 7 days: a repeat returns the first result |
| `base_assistant_pending`, `base_assistant_dialog` | assistant | Pending write-tool confirmations; shared conversation per staff user (web + bots) |
| `base_assistant_connections` | assistant | Other FreeSaaS installations connected by a user (`AssistantConnections`, `/assistant/connections`): sealed tokens, cached list of tools and hints, projects; one owner |
| `base_bot_webhook_updates`, `base_bot_link_codes`, `base_bot_link_throttle` | bots | Webhook update dedupe, one-time link codes, link attempt throttle |
| `base_gcal_tokens`, `base_gcal_task_links`, `base_gcal_sync_queue`, `base_gcal_links`, `base_gcal_mirrors` | gcal | Per-staff Google OAuth tokens; legacy task links + generalized `base_gcal_links` (task/event/order/availability); sync queue; foreign-instance mirrors |
| `base_yclients_sync_state` | yclients | YClients pull bridge sync cursor (id map → `import` `base_import_id_map`) |
| `base_bank_integrations` | banks | Per-environment bank integration credentials (sandbox / prod) |
| `base_acquiring_payments`, `base_acquiring_webhook_log` | acquiring | Online payments by provider + raw webhook journal |
| `base_client_portal_sessions`, `base_client_portal_resets` | client_portal | Client cabinet session journal + password reset tokens |
| `base_course_programs`, `base_course_modules`, `base_course_lessons`, `base_course_assets`, `base_course_enrollments`, `base_course_progress`, `base_course_media_hits` | courses | LMS programs → modules → lessons, protected media, enrollments and progress |
| `base_doc_fill_templates` | docs | Clinic and per-doctor default phrases for visit-sheet fields |
| `base_egisz_outbox`, `base_egisz_client_ids`, `base_egisz_staff`, `base_egisz_icd10`, `base_egisz_worker_jobs` | egisz | SEMD outbox journal, patient / staff identity (SNILS, OID), ICD-10 dictionary, edge worker job queue |
| `base_docs_tochka_invoices` | docs_tochka | Link `base_doc_instances` → Tochka Invoice `documentId` + payment status |
| `base_docs_tochka_closing` | docs_tochka | Tochka closing documents (act, UPD) created from `base_doc_instances` |
| `base_procedure_types` | procedures | Procedure type dictionary; `COGS_MODE` (1=norms / 0=actual writeoffs) for finance directions + abcd materials |
| `base_laundry_shipment_lines`, `base_laundry_return_lines` | laundry | Lines of linen shipments / returns |
| `base_qr_token_claims` | stickers | Atomic one-shot QR operation tokens (rolls back with the writeoff txn) |
| `base_fitlogs` | wellness | Workout log (strict `ID_USER`) |
| `base_backup_runs`, `base_backup_changes` | backups | Backup run journal + CDC change log for hourly increments |
| `base_demo_stand` | demo | Demo stand marker (single row); seed/wipe refuse to run without it |
| `base_branches`, `base_staff_branches`, `base_branch_products` | branches | Multi-branch locations (`ID_BRANCH` = 0 shared/network, `>0` branch), staff ↔ branch ACL, per-branch product state/price overrides |
| `ID_BRANCH` on `base_workweeks`, `base_events`, `base_orders`, `base_procedures`, `base_tables`, `base_resources`, `base_cabinets`, `base_stocks`, `base_accounts`, `base_site_hosts`, `base_calls` + `base_admin_statuses.BRANCHES_ALL` | branches (ALTER + UI) | Additive branch scoping columns (`DEFAULT 0`) and role flag; not in `branches` `tables[]` |
| `base_journal`, `base_journal_detail` | security | Unified fact journal: stream `security` \| `agent` \| `activity`, actor, staff id, type; details hold IP, subject, JSON facts, agent op metadata or staff-action target/op/entity. Never card content or argument values. `uid` on the security stream ties a row to `var/security/audit.log`. Restore skips these tables when they already have rows; `/db` refuses to drop them |
| `base_activity_targets`, `base_activity_days`, `base_activity_daily` | security | Staff-action target dictionary and eternal workday / entity-op daily rollups for BI and agents |
| `base_journal_activity` | security | View of the activity stream with the legacy activity_log columns (`ID`, `TS`, `ID_USER`, `ID_TARGET`, `OP`, `ID_ENTITY`, `CNT`, `CHANNEL`) |
| `base_advisor_state` | advisor | Per-user snoozes and instance-wide hidden recommendations (`ITEM_ID`, `STATE`, `ID_USER`, `UNTIL_TS`, `NOTE`) |
| `base_social_materials`, `base_social_posts`, `base_social_channels`, `base_social_outbox`, `base_social_assets`, `base_social_hashtags`, `base_social_post_hashtags`, `base_social_post_media`, `base_social_policy`, `base_social_journal`, `base_social_metrics`, `base_social_series`, `base_social_series_materials`, `base_social_material_tags`, `base_social_material_tag_links`, `base_social_material_relations` | social | Editorial materials/posts (+ summary, editorial_status/score, fact/experience stamps, provenance), internal tag dictionary M2N (not post hashtags), typed material relations, thematic series M2M, publish channels+outbox, video assets, hashtag dict, policy, actor journal; metrics stub for later analytics |
| `base_projects`, `base_project_members`, `base_project_links` | projects | Standalone project registry (`OWNER_USER_ID` > 0 = personal, owner only; code, aliases, status, manager), project memberships (`USER_ID` + optional `AI_EMPLOYEE_ID`), and polymorphic links to entities of other modules |
| `base_mem_chats`, `base_mem_messages`, `base_mem_chunks`, `base_mem_terms`, `base_mem_vectors`, `base_mem_claims`, `base_mem_evidence`, `base_mem_overviews`, `base_mem_files`, `base_mem_context_log`, `base_mem_imports` | memory | Personal chats, search index, facts with sources, overviews built from them (current, earlier versions), recall log and imports; every row carries `OWNER_USER_ID` |
| `base_timetrack_project_settings`, `base_timetrack_devices`, `base_timetrack_chats`, `base_timetrack_raw_events`, `base_timetrack_entries` | timetrack | Project folder rules, SHA-256 device ingest tokens (`fstt_*`), tracked chats/contexts, raw Cursor/agent events, and calculated/manual/MCP time entries |
| `base_saby_items` | saby | Tracked Saby (SBIS) actionable items (tasks, documents, proactive ELN notices, unread messages) mapped to comments on the linked `core` ticket |
| `base_onec_connections`, `base_onec_sync_state`, `base_onec_runs` | onec | 1C hub: connections (sealed password, ledger account/types, enabled entities), per-entity cursors, run journal (counts and error codes only). Records go through `import` (`SOURCE=onec`, `TENANT`=connection code) into the standard tables |

Session keys: `user_id`, `login`, `user_name`, `permissions`, `status_id`, `status_flags`.

When adding tables: declare them in the owning module’s `module.json` `tables` and create via additive migrations.
