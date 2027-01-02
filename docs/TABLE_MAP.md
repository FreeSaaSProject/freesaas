# FreeSaaS table ownership map

Generated from `modules/*/module.json` → `tables` and `uses_tables`. Do not edit by hand — run `php bin/build-table-map.php`.

Runtime code uses **`base_*` tables only**. Each product module owns the tables in `tables[]` (exclusive ownership for uninstall dump/DROP). Foreign `ALTER`/usage belongs in `uses_tables`. Exceptions the manifest cannot express: [`table-map-exceptions.md`](table-map-exceptions.md).

Module inventory: [`MODULES.md`](MODULES.md).

| Table(s) | Owner module | Notes |
|---|---|---|
| `base_acquiring_payments`, `base_acquiring_webhook_log` | acquiring | Owned tables (`tables[]`) |
| `base_promo_sources`, `base_calls` | acquisition | Owned tables (`tables[]`) |
| `base_clients` source columns (`source_id`, `source_descr`, `referred_by_client_id`) | acquisition (ALTER + UI) | Soft; only when acquisition enabled; not in acquisition `tables[]` |
| `base_account_moves.ID_SOURCE` | acquisition (ALTER + UI) | Soft ROMI tag on DPS; not owned by acquisition |
| `base_adenta_sync_state`, `base_adenta_outbox`, `base_adenta_journal` | adenta | Owned tables (`tables[]`) |
| `base_advisor_state` | advisor | Owned tables (`tables[]`) |
| `base_ai_employees`, `base_ai_emp_tokens`, `base_ai_emp_revisions`, `base_ai_emp_memories`, `base_ai_emp_memory_links`, `base_ai_emp_skills`, `base_ai_emp_kb_items`, `base_ai_emp_kb_bindings`, `base_ai_emp_task_leases`, `base_ai_emp_goals`, `base_ai_emp_approvals`, `base_ai_emp_journal`, `base_ai_emp_qa_sessions`, `base_ai_emp_qa_messages`, `base_ai_emp_qa_series`, `base_ai_emp_task_usage`, `base_ai_emp_managers`, `base_ai_emp_recommendations`, `base_ai_emp_trigger_dedupe` | ai_employees | Owned tables (`tables[]`) |
| `base_ai_employees`, `base_ai_emp_tokens`, `base_ai_emp_revisions`, `base_ai_emp_memories`, `base_ai_emp_memory_links`, `base_ai_emp_skills`, `base_ai_emp_kb_items`, `base_ai_emp_kb_bindings`, `base_ai_emp_task_leases`, `base_ai_emp_goals`, `base_ai_emp_approvals`, `base_ai_emp_journal`, `base_ai_emp_qa_sessions`, `base_ai_emp_qa_messages`, `base_ai_emp_qa_series`, `base_ai_emp_task_usage`, `base_ai_emp_managers`, `base_ai_emp_recommendations`, `base_ai_emp_trigger_dedupe` | ai_employees | Digital employee cards (incl. `INFERENCE_JSON` defaults), runtime tokens (hashed; optional `QA_SESSION_ID`/`QA_TASK_ID`/`QA_ATTEMPT_ID`/`QA_SERIES_ID` for scoped QA oneshots), versioned revisions, memory/skills/KB (FULLTEXT), task leases (tasks are `base_news` TYPE=2), goals, approvals, work journal, QA sandbox sessions/messages/series (USD budget; `META_JSON.isolation` dry_runs/tool_calls/deferred), per-attempt runtime token usage (incl. failed/429 + cost_usd), multi-manager hierarchy (`base_ai_emp_managers`), Dry Run recommendations (`base_ai_emp_recommendations`), trigger dedupe/cooldown (`base_ai_emp_trigger_dedupe`) |
| `base_amocrm_sync_state`, `base_amocrm_outbox`, `base_amocrm_webhook_events` | amocrm | Owned tables (`tables[]`) |
| `base_archimed_sync_state`, `base_archimed_outbox`, `base_archimed_epmz` | archimed | Owned tables (`tables[]`) |
| `base_assistant_pending`, `base_assistant_dialog`, `base_assistant_connections` | assistant | Owned tables (`tables[]`) |
| `base_records`, `base_records_badges`, `base_badge_assignments`, `base_records_balances`, `base_records_reviews`, `base_audio_video_effects` | audio | Owned tables (`tables[]`) |
| `base_records*` (split by domain) | audio / audio_dicts / audio_pipeline / audio_reports / audio_llm | Shared naming; ownership by domain |
| `base_records_speakers`, `base_records_speaker_segments`, `base_records_cue_speakers`, `base_records_speaker_profiles`, `base_records_speaker_samples`, `base_diarize_leases`, `base_diarize_requests`, `base_asr_dia_runs` | audio_diarize | Owned tables (`tables[]`) |
| `base_records_dictonarys`, `base_records_keys`, `base_records_keys_tags`, `base_records_keys_tags_links`, `base_records_scripts`, `base_records_script_versions`, `base_records_trashes` | audio_dicts | Owned tables (`tables[]`) |
| `base_records_llm_studies`, `base_records_llm_study_results` | audio_llm | Owned tables (`tables[]`) |
| `base_records_phrases`, `base_records_phrase_days` | audio_phrases | Owned tables (`tables[]`) |
| `base_records_instances`, `base_records_collections`, `base_records_collections_datas`, `base_records_stem_word_cache`, `base_records_stem_key_cache`, `base_records_coverage_profiles`, `base_asr_leases`, `base_asr_push_workers`, `base_records_probe_runs` | audio_pipeline | Owned tables (`tables[]`) |
| `base_records_summarys` | audio_reports | Owned tables (`tables[]`) |
| `base_script_coach_runs`, `base_script_coach_artifacts`, `base_script_coach_proposals` | audio_script_coach | Owned tables (`tables[]`) |
| `base_backup_runs`, `base_backup_changes` | backups | Owned tables (`tables[]`) |
| `base_bank_connections`, `base_bank_account_links`, `base_bank_tx_map`, `base_bank_integrations` | banks | Owned tables (`tables[]`) |
| `base_bi_shares`, `base_bi_family_defs` | bi | Owned tables (`tables[]`) |
| `base_bitrix_sync_state`, `base_bitrix_outbox`, `base_bitrix_webhook_events` | bitrix | Owned tables (`tables[]`) |
| `base_bonus_moves`, `base_event_bonus` | bonuses | Owned tables (`tables[]`) |
| `base_telegram_sends`, `base_bot_links`, `base_bot_chat_state`, `base_bot_webhook_updates`, `base_bot_link_codes`, `base_bot_link_throttle`, `base_bot_chats`, `base_bot_inbound`, `base_bot_auth_log` | bots | Owned tables (`tables[]`) |
| `base_branches`, `base_staff_branches`, `base_branch_products` | branches | Owned tables (`tables[]`) |
| `ID_BRANCH` on `base_workweeks`, `base_events`, `base_orders`, `base_procedures`, `base_tables`, `base_resources`, `base_cabinets`, `base_stocks`, `base_accounts`, `base_site_hosts`, `base_calls` + `base_admin_statuses.BRANCHES_ALL` | branches (ALTER + UI) | Additive branch scoping columns (`DEFAULT 0`) and role flag; not in `branches` `tables[]` |
| `base_budget_articles`, `base_budget_plans`, `base_budget_plan_lines`, `base_budget_plan_revisions`, `base_budget_income_plans`, `base_budget_income_plan_lines` | budget | Owned tables (`tables[]`) |
| `base_cabinets` | cabinets | Owned tables (`tables[]`) |
| `base_events`, `base_event_items`, `base_event_attendees` | calendar | Owned tables (`tables[]`) |
| `base_categories`, `base_products`, `base_product_relations` | catalog | Owned tables (`tables[]`) |
| `base_certificates`, `base_certificate_ledger` | certificates | Owned tables (`tables[]`) |
| `base_client_mcp_sessions`, `base_client_mcp_hosts` | client_mcp | Owned tables (`tables[]`) |
| `base_client_portal_sessions`, `base_client_portal_resets` | client_portal | Owned tables (`tables[]`) |
| `base_clientics_sync_state`, `base_clientics_outbox`, `base_clientics_webhook_events` | clientics | Owned tables (`tables[]`) |
| `base_clients`, `base_client_statuses`, `base_shopusers_tags`, `base_client_tag_links`, `base_client_channels`, `base_client_verifications` | clients | Owned tables (`tables[]`) |
| `base_comments` | comments | Owned tables (`tables[]`) |
| `base_crm_deals.configurator_json`, `base_site_hosts.configurator` | configurator (ALTER + UI) | Picks of a lead / deal and the widget switch of a site host; `configurator` has `tables: []`, columns are never dropped |
| `base_comments` / `base_users` / `base_news` (usage) | contracts (indexes/columns + UI) | No owned tables; offer workflow over comments/news; `IS_ACCEPTOR` on users; indexes on comments. Uninstall must not DROP news/comments |
| `base_users`, `base_modules`, `base_schema_migrations`, `base_cron_job_state`, `base_cron_runs`, `base_admin_statuses`, `base_user_prefs`, `base_user_login_links`, `base_edge_hosts` | core | Owned tables (`tables[]`) |
| `base_users`, `base_admin_statuses`, `base_modules`, `base_schema_migrations`, `base_user_prefs` | core | Auth, registry, prefs; staff `bday` (unix) + `show_bday_in_cal` (calendar markers) |
| `base_course_programs`, `base_course_modules`, `base_course_lessons`, `base_course_assets`, `base_course_enrollments`, `base_course_progress`, `base_course_media_hits` | courses | Owned tables (`tables[]`) |
| `base_crm_companies`, `base_crm_company_contacts`, `base_crm_company_tags`, `base_crm_company_tag_links`, `base_crm_pipelines`, `base_crm_stages`, `base_crm_deals`, `base_crm_deal_contacts`, `base_crm_custom_fields`, `base_crm_custom_values`, `base_crm_notes`, `base_crm_stage_history`, `base_crm_links`, `base_crm_communications`, `base_crm_activities`, `base_crm_deal_products`, `base_crm_robots` | crm | Owned tables (`tables[]`) |
| `base_crm_robots`, `base_crm_robot_runs` | crm | Opt-in stage-entry robots (`robots=1`): create_activity / add_note / notify |
| `base_demo_stand` | demo | Owned tables (`tables[]`) |
| `base_dentalpro_sync_state`, `base_dentalpro_outbox` | dentalpro | Owned tables (`tables[]`) |
| `base_dentistplus_sync_state`, `base_dentistplus_outbox` | dentistplus | Owned tables (`tables[]`) |
| `base_doc_defs`, `base_doc_def_versions`, `base_doc_instances`, `base_doc_field_index`, `base_doc_proposals`, `base_doc_fill_templates` | docs | Owned tables (`tables[]`) |
| `base_clients` / `base_procedures` / `base_events` / `base_records` (read) | docs | Merge context + spawn triggers; no medical columns added to these tables |
| `base_docs_tochka_invoices`, `base_docs_tochka_closing` | docs_tochka | Owned tables (`tables[]`) |
| `base_egisz_outbox`, `base_egisz_client_ids`, `base_egisz_staff`, `base_egisz_icd10`, `base_egisz_worker_jobs` | egisz | Owned tables (`tables[]`) |
| `base_fact_checks` | factcheck | Owned tables (`tables[]`) |
| `base_opiu_overrides` | finance | Owned tables (`tables[]`) |
| — (read models) | finance / procents | Reports over ledger/rates/procedures |
| `base_funds`, `base_fund_movements`, `base_fund_rules`, `base_fund_type_map` | funds | Owned tables (`tables[]`) |
| `base_gcal_tokens`, `base_gcal_task_links`, `base_gcal_sync_queue`, `base_gcal_links`, `base_gcal_mirrors` | gcal | Owned tables (`tables[]`) |
| `base_google_ads_account`, `base_google_ads_month` | google_ads | Owned tables (`tables[]`) |
| `base_ident_sync_state`, `base_ident_outbox`, `base_ident_timetable` | ident | Owned tables (`tables[]`) |
| `base_import_id_map`, `base_import_batches`, `base_import_batch_items`, `base_import_mapping_cache` | import | Owned tables (`tables[]`) |
| `base_infodent_sync_state`, `base_infodent_outbox` | infodent | Owned tables (`tables[]`) |
| `base_insurance_kinds`, `base_insurance_agreements`, `base_insurance_policies`, `base_insurance_visits` | insurance | Owned tables (`tables[]`) |
| base_clients (read) | clients | Policy holder and visit patient |
| base_branches (read) | branches | Visit branch when branches is on |
| `base_intake_sources`, `base_intake_requests` | intake | Owned tables (`tables[]`) |
| `base_laundry_accounts`, `base_laundry_item_types`, `base_laundry_moves`, `base_laundry_shipments`, `base_laundry_shipment_lines`, `base_laundry_returns`, `base_laundry_return_lines` | laundry | Owned tables (`tables[]`) |
| `base_laundry_accounts` / `base_laundry_item_types` / `base_laundry_moves` / `base_laundry_shipments*` / `base_laundry_returns*` | laundry | Wash-cycle linen SoT (ship/accept by type) |
| `base_accounts`, `base_account_move_types`, `base_account_moves`, `base_account_move_splits`, `base_account_reconciliations`, `base_account_user_acl`, `base_ledger_move_revisions` | ledger | Owned tables (`tables[]`) |
| `base_accounts*` / `base_account_*` | ledger | Accounts, move types, moves, move splits (`base_account_move_splits`), reconciliations (day board UI: optional module `recons`, no own tables). RM-11: `PERIOD_LOCKED*` on `base_account_reconciliations`; staff ACL `base_account_user_acl`; narrow DPS revisions `base_ledger_move_revisions`. RM-01 flags on moves: `IS_SPLIT`, `IS_REFUND`, `REFUND_OF_MOVE_ID`, `ID_PROCEDURE_TYPE` (optional finance direction = `procedure_type` id), `DT_LINKED_RECEIVE`. RM-02 accrual on moves: `DT_ACCRUAL_START`, `DT_ACCRUAL_END`, `ACCRUAL_MONTHS` (1–24). Move-type payroll: `FOT_KIND` (1=bank / 2=cash payout family — not a second checkbox), `IS_PAYROLL_BURDEN` (employer PIT/NDFL & contributions for P&L-by-direction). Move-type default P&L direction: `base_account_move_types.ID_PROCEDURE_TYPE` (= `procedure_type` id; new moves inherit; type edit can push to all DPS of that type). |
| `base_tinvest_accounts`, `base_broker_snapshots`, `base_broker_positions` | liquid_assets | Owned tables (`tables[]`) |
| `base_oauth_clients`, `base_oauth_codes`, `base_oauth_tokens`, `base_llm_usage`, `base_llm_mcp_writes` | llm | Owned tables (`tables[]`) |
| `base_llm_usage` | llm | Tokens and cost of every LLM call by day, user, profile, model and module (`LlmUsage`, `/llm/usage`); no request texts |
| `base_mail_sends`, `base_mail_accounts`, `base_mail_drafts`, `base_mail_messages`, `base_mail_invalid` | mail | Owned tables (`tables[]`) |
| `base_medesk_sync_state`, `base_medesk_outbox` | medesk | Owned tables (`tables[]`) |
| `base_media_attachments`, `base_media_requirements` | media | Owned tables (`tables[]`) |
| `base_medods_sync_state`, `base_medods_outbox`, `base_medods_protocol` | medods | Owned tables (`tables[]`) |
| `base_mem_chats`, `base_mem_messages`, `base_mem_chunks`, `base_mem_terms`, `base_mem_vectors`, `base_mem_claims`, `base_mem_evidence`, `base_mem_overviews`, `base_mem_files`, `base_mem_context_log`, `base_mem_imports` | memory | Owned tables (`tables[]`) |
| `base_messages_accounts`, `base_messages_chats`, `base_messages_participants`, `base_messages_items`, `base_messages_reactions`, `base_messages_attachments`, `base_messages_contacts`, `base_messages_contact_links`, `base_messages_groups`, `base_messages_group_members`, `base_messages_devices`, `base_messages_outbox`, `base_messages_sync`, `base_messages_drafts`, `base_messages_wakes` | messages | Owned tables (`tables[]`) |
| `base_napopravku_doctors`, `base_napopravku_services`, `base_napopravku_appointments`, `base_napopravku_sync_log` | napopravku | Owned tables (`tables[]`) |
| `base_news`, `base_news_statuses`, `base_news_logs`, `base_news_checklist`, `base_views`, `base_likes` | news | Owned tables (`tables[]`) |
| `base_good_defaults` | norms | Owned tables (`tables[]`) |
| `base_notify_rules`, `base_notify_deliveries`, `base_notify_tasks`, `base_notify_templates`, `base_notify_cascade` | notify | Owned tables (`tables[]`) |
| `base_onec_connections`, `base_onec_sync_state`, `base_onec_runs`, `base_onec_outbox` | onec | Owned tables (`tables[]`) |
| `base_orders` | orders | Owned tables (`tables[]`) |
| `base_orders.ID_SERT` | orders (column) / certificates (write) | Optional link to certificate used on checkout |
| `base_payments`, `base_payment_move_links` | payments | Owned tables (`tables[]`) |
| `base_planner_models` | planner | Owned tables (`tables[]`) |
| `base_poll_invites` | poll_invites | Owned tables (`tables[]`) |
| `base_polls`, `base_poll_scopes` | polls | Owned tables (`tables[]`) |
| `base_procedure_types`, `base_procedures`, `base_procedure_restores` | procedures | Owned tables (`tables[]`) |
| `base_users` procedure restricts (`RESTRICT_TYPES*`, `RESTRICT_PROCS`) | procedures (columns + UI) | Added by procedures migration; only when procedures enabled |
| `base_admin_statuses.ASSIST_STA`, `base_admin_statuses.PARTNER_STA` | procedures (UI) | Partner/support role flags; columns owned by core |
| `base_procedures*` | procedures | Types + journal + `base_procedure_restores` schema; restore UI/settlement in likespa |
| `base_prodoctorov_doctors`, `base_prodoctorov_services`, `base_prodoctorov_appointments`, `base_prodoctorov_sync_log` | prodoctorov | Owned tables (`tables[]`) |
| `base_projects`, `base_project_members`, `base_project_links` | projects | Owned tables (`tables[]`) |
| `base_procent_history`, `base_staff_plans` | rates | Owned tables (`tables[]`) |
| `base_remittance_agreements`, `base_remittance_batches` | remittances | Owned tables (`tables[]`) |
| `base_renovatio_sync_state`, `base_renovatio_outbox` | renovatio | Owned tables (`tables[]`) |
| `base_resources`, `base_product_resources`, `base_resource_allocations` | resources | Owned tables (`tables[]`) |
| `base_saby_items` | saby | Owned tables (`tables[]`) |
| *(none)* | sales_sla | Read-only KPIs over `base_crm_deals` / `_stages` / `_notes` / `_communications` / `_activities`; SLA hours in `cfg/modules/sales_sla.ini` |
| `base_sberzdorovye_doctors`, `base_sberzdorovye_services`, `base_sberzdorovye_appointments`, `base_sberzdorovye_sync_log` | sberzdorovye | Owned tables (`tables[]`) |
| `base_journal`, `base_journal_detail`, `base_activity_targets`, `base_activity_days`, `base_activity_daily` | security | Owned tables (`tables[]`) |
| `base_journal_activity` | security | View of the activity stream with the legacy activity_log columns (`ID`, `TS`, `ID_USER`, `ID_TARGET`, `OP`, `ID_ENTITY`, `CNT`, `CHANNEL`) |
| `base_site_hosts`, `base_promopages`, `base_page_categories`, `base_redirects` | sites | Owned tables (`tables[]`) |
| `base_sms_sends` | sms | Owned tables (`tables[]`) |
| `base_social_materials`, `base_social_channels`, `base_social_hashtags`, `base_social_assets`, `base_social_posts`, `base_social_post_hashtags`, `base_social_post_media`, `base_social_outbox`, `base_social_policy`, `base_social_journal`, `base_social_metrics`, `base_social_series`, `base_social_series_materials`, `base_social_material_tags`, `base_social_material_tag_links`, `base_social_material_relations` | social | Owned tables (`tables[]`) |
| `base_sqns_sync_state`, `base_sqns_outbox`, `base_sqns_webhook_events` | sqns | Owned tables (`tables[]`) |
| `base_staff_report_profiles` | staff_reports | Owned tables (`tables[]`) |
| `base_acts2_in`, `base_acts2_out`, `base_good_sticker_ins`, `base_good_sticker_outs`, `base_qr_token_claims` | stickers | Owned tables (`tables[]`) |
| `base_acts2_in` / `base_acts2_out` / `base_good_sticker_*` | stickers | Receipt/writeoff acts + sticker lines |
| `base_stocks` | stocks | Owned tables (`tables[]`) |
| `base_suppliers` | suppliers | Owned tables (`tables[]`) |
| `base_tables` | tables | Owned tables (`tables[]`) |
| `base_terminals`, `base_bracelets`, `base_termloads`, `base_fullstats`, `base_fullstats_ticket_types`, `base_term_orders`, `base_terminals_activations`, `base_client_onec_bindings`, `base_client_onec_map`, `base_staff_bracelets` | terminals | Owned tables (`tables[]`) |
| `base_timetrack_project_settings`, `base_timetrack_devices`, `base_timetrack_chats`, `base_timetrack_raw_events`, `base_timetrack_entries` | timetrack | Owned tables (`tables[]`) |
| `base_twogis_branches`, `base_twogis_services`, `base_twogis_appointments`, `base_twogis_sync_log` | twogis | Owned tables (`tables[]`) |
| `base_units` | units | Owned tables (`tables[]`) |
| `base_vacations` | vacations | Owned tables (`tables[]`) |
| `base_video_workers`, `base_video_models`, `base_video_posts`, `base_video_cameras`, `base_video_jobs`, `base_video_alerts`, `base_video_detections`, `base_video_train_sessions`, `base_video_appeals` | video | Owned tables (`tables[]`) |
| `base_video_label_projects`, `base_video_label_images` | video_label | Owned tables (`tables[]`) |
| `base_webanalytics_hosts`, `base_webanalytics_goals`, `base_webanalytics_host_acl`, `base_webanalytics_daily`, `base_webanalytics_pages`, `base_webanalytics_countries`, `base_webanalytics_sources`, `base_webanalytics_utm`, `base_webanalytics_tech`, `base_webanalytics_events`, `base_webanalytics_uniques`, `base_webanalytics_salts` | webanalytics | Owned tables (`tables[]`) |
| `base_web_pages` | websearch | Owned tables (`tables[]`) |
| `base_fit_foods`, `base_fit_foodlogs`, `base_fitlogs`, `base_fit_targets`, `base_fit_weightlogs`, `base_fit_recipes`, `base_fit_recipe_items`, `base_healths_medicines`, `base_healths_symptoms`, `base_healths_logs`, `base_healths_recipes` | wellness | Owned tables (`tables[]`) |
| `base_fit_*` / `base_healths_*` | wellness | Personal food/workouts/weight/goals + health diaries (strict `ID_USER`) |
| `base_workweeks` | workweeks | Owned tables (`tables[]`) |
| `base_users.ASSIST_TEAM` | workweeks (UI) | Support-team flag on the staff card; column owned by core |
| `base_yandex_direct_account`, `base_yandex_direct_month` | yandex_direct | Owned tables (`tables[]`) |
| `base_yandex_maps_branches`, `base_yandex_maps_services`, `base_yandex_maps_appointments`, `base_yandex_maps_sync_log` | yandex_maps | Owned tables (`tables[]`) |
| `base_yclients_sync_state` | yclients | Owned tables (`tables[]`) |

## Exceptions

| Table(s) | Owner module | Notes |
|---|---|---|
| ~~`base_system`~~ (legacy) | — | Settings moved to ini: company → `[app] instance`; SEO/tel → `[sites]`; work hours → `[calendar]`; flyer/promo/free ticket → `[likespa]`; day bounds → `[audio_reports]`. Copied by `*_from_base_system` migrations; the table is no longer owned by any module — drop it as a foreign table in `/db` after migrate |

When adding tables: declare them in the owning module’s `module.json` `tables` and create via additive migrations. Foreign `ALTER`/usage goes in `uses_tables`.
