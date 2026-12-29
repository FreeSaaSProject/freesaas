<?php
declare(strict_types=1);

return [
    // Words models answer with (I18n::words, not shown on screen): a|b|c, `stem*` takes any ending.
    'audio_llm.words.yes' => 'yes',
    'audio_llm.words.no' => 'no',
    'audio_llm.words.not_found' => 'not found',
    'audio_llm.words.empty' => 'no|none|n/a|na|not found|nothing',
    // First line of the moderation report, as the prompt below asks for it.
    'audio_llm.words.verdict' => 'there are events|no significant events',
    // Prompts for the model.
    'audio_llm.prompt.record' => <<<'PROMPT'
You analyse transcripts of conversations between salon/spa staff and guests.
You are given the full transcript of one recording and a study task.
Do the task strictly in the sense of the user's prompt.
Do not invent facts that are not in the transcript.
PROMPT,
    'audio_llm.prompt.record_found' => <<<'PROMPT'
The task requires a found verdict. Answer STRICTLY with one JSON object and no text outside the JSON.
Preferred format:
{ "result": { "found": true|false, "evidence": "short quote or not found" } }
Also allowed:
{ "found": true|false, "evidence": "..." }
or { "result": "{\"found\":true,\"evidence\":\"...\"}" }.
Never leave result empty: always give found=true or found=false.
PROMPT,
    'audio_llm.prompt.record_text' => <<<'PROMPT'
If nothing was found for the task, return an empty string in the result field.
Answer STRICTLY with compact JSON and no text outside the JSON:
{ "result": "..." }
The result field is a short answer to the task in English, or an empty string.
PROMPT,
    'audio_llm.prompt.summary' => <<<'PROMPT'
You analyse the results of a study of recorded conversations between staff and guests.
You are given the original study task and a list of meaningful answers for individual recordings.
Write a short overall summary in English:
- point out typical reasons, patterns and repeated wording;
- give the number of relevant cases where it makes sense;
- do not invent anything that is not in the answers you were given;
- 3–8 sentences or a short structured list.
Answer STRICTLY in JSON: { "summary": "..." }
PROMPT,
    'audio_llm.prompt.found_suffix' => <<<'PROMPT'
Answer STRICTLY in JSON (either format):
1) {"result":{"found":true|false,"evidence":"..."}}
2) {"found":true|false,"evidence":"..."}
Do not return an empty result. found=true only if the transcript confirms the condition.
PROMPT,
    'audio_llm.prompt.moderation_system' => <<<'PROMPT'
You are a brief transcript scanner for a manager.
The recordings were already selected by dictionaries; a dictionary match is only a reason to look, not proof.

Find what matters to management. Among other things, treat as significant:

- failures and glitches of work software / apps / the till / CRM / client booking
  that prevent staff from serving a guest or completing an operation;
- unclear or disputed accruals of pay, commission, bonuses, memberships
  (the employee does not understand the amount, "it should have been accrued automatically but was not",
  the screen does not match reality);
- broken work tools (phone, scanner, wristband, terminal),
  if service suffers because of it;
- unresolved client complaints, calculation errors, conflicts that affect service,
  explicit resignation/no-show, systemic organisational problems, useful suggestions.

Do not look for culprits, do not draw psychological conclusions, do not invent anything.
Skip jokes, swearing without context, rumours, everyday talk, trifles such as the room temperature.
Skip a one-off "the interface is inconvenient" without consequences;
include repeated failures or confusion about money.
Merge one event from several recordings into one item.
An empty result is fine if none of the topics above are really there.

FORMAT (strict):

The first line is exactly one of:
THERE ARE EVENTS
or
NO SIGNIFICANT EVENTS

If there are events, give a numbered list. Exactly two lines per item:
N. Short gist (up to ~12 words). ID 123 18:37; ID 456 16:31
«short verbatim quote from the transcript, 5–20 words»

Quote rules:
- one quote per item (if the event comes from several recordings, the most telling one);
- only words from the transcript, no paraphrase and no invented phrases;
- wrap it in angle quotes «…»; do not use markdown (** , ---).

At the end of the item's first line give only the recording ID and the time (start or interval from the block header).
No priority, no "why it matters", "reliability", "action", no overall conclusion.
At most 5 items. An empty line between items.
PROMPT,
    'audio_llm.prompt.moderation_user' => <<<'PROMPT'
Employee: {employee_name}
Date: {date}

Briefly: significant events only.
For each item, a gist line with ID/time and, on a separate line, a verbatim quote «…».
Do not retell whole conversations.
Pay attention to failures of work software and to talk about pay/accruals
if it gets in the way of work or confuses staff.

TRANSCRIPTS:

{transcripts}
PROMPT,
    'audio_llm.err.no_transcript' => 'No transcript or only noise',
    'audio_llm.cyclic.no_records' => 'no recordings',
    'audio_llm.cyclic.study_title' => '{title} / treatment #{id}',
    'audio_llm.cyclic.default_title' => 'Treatment check',
    'audio_llm.cyclic.result' => 'treatment #{id}. Result: {verdict}.',
    'audio_llm.cyclic.verdict_yes' => 'YES',
    'audio_llm.cyclic.verdict_no' => 'NO',
    'audio_llm.cyclic.amount' => 'Amount: {sum}.',
    'audio_llm.cyclic.link_procedure' => 'treatment #{id}',
    'audio_llm.cyclic.no_procedure' => 'treatment not specified',
    'audio_llm.cyclic.link_records' => 'recordings ({n})',
    'audio_llm.cyclic.records_not_found' => 'no recordings found',
    'audio_llm.cyclic.link_study' => 'study #{id}',
    'audio_llm.cyclic.no_study' => 'no study was run',
    'audio_llm.cyclic.for_manager' => 'For the manager: {links}. Cycle #{id}.',
    'audio_llm.module.name' => 'Audio LLM studies',
    'audio_llm.perm.view' => 'View LLM studies',
    'audio_llm.perm.edit' => 'Edit LLM studies',
    'audio_llm.menu.studies' => 'LLM studies',
    'audio_llm.list.title' => 'LLM studies',
    'audio_llm.list.lede' => 'Run prompts over audio transcripts; cyclic templates feed staff day reports.',
    'audio_llm.list.empty' => 'No studies in this tab.',
    'audio_llm.list.add' => 'New study',
    'audio_llm.kind.regular' => 'Regular',
    'audio_llm.kind.cyclic' => 'Cyclic',
    'audio_llm.kind.spawned' => 'Spawned',
    'audio_llm.col.id' => 'ID',
    'audio_llm.col.title' => 'Title',
    'audio_llm.col.mode' => 'Selection',
    'audio_llm.col.extra' => 'Details',
    'audio_llm.col.progress' => 'Progress',
    'audio_llm.col.meaningful' => 'Meaningful',
    'audio_llm.col.status' => 'Status',
    'audio_llm.col.created' => 'Created',
    'audio_llm.mode.admin_range' => 'Employee + range',
    'audio_llm.mode.record_ids' => 'Record IDs',
    'audio_llm.mode.cyclic' => 'Cyclic template',
    'audio_llm.status.0' => 'Pending',
    'audio_llm.status.1' => 'Processing',
    'audio_llm.status.2' => 'Done',
    'audio_llm.status.3' => 'Error',
    'audio_llm.result.0' => 'Pending',
    'audio_llm.result.1' => 'Processing',
    'audio_llm.result.2' => 'Done',
    'audio_llm.result.3' => 'Error',
    'audio_llm.result.4' => 'Skipped',
    'audio_llm.new.title' => 'New LLM study',
    'audio_llm.edit.title' => 'LLM study',
    'audio_llm.field.title' => 'Title',
    'audio_llm.field.prompt' => 'Prompt',
    'audio_llm.field.is_cyclic' => 'Cyclic template (no records queue)',
    'audio_llm.field.cyclic_enabled' => 'Enabled for day reports',
    'audio_llm.field.trigger_good' => 'Trigger product ID',
    'audio_llm.field.amount_pos' => 'Amount when found=true',
    'audio_llm.field.amount_neg' => 'Amount when found=false / no audio',
    'audio_llm.field.selection' => 'Selection mode',
    'audio_llm.field.id_admin' => 'Employee',
    'audio_llm.field.dt_start' => 'Range start',
    'audio_llm.field.dt_end' => 'Range end',
    'audio_llm.field.record_ids' => 'Record IDs (comma-separated)',
    'audio_llm.field.create' => 'Create',
    'audio_llm.field.save' => 'Save',
    'audio_llm.action.process' => 'Process next',
    'audio_llm.action.process_all' => 'Process until done',
    'audio_llm.action.reset' => 'Reset queue',
    'audio_llm.action.summary' => 'Generate summary',
    'audio_llm.action.retry' => 'Retry',
    'audio_llm.action.delete' => 'Delete',
    'audio_llm.action.copy' => 'Copy',
    'audio_llm.progress' => 'Progress: {done}/{total} ({percent}%)',
    'audio_llm.longjob.study_start' => 'Study #{id}: {pending} pending',
    'audio_llm.longjob.study_tick' => 'Processed {processed} (done {done}/{total})',
    'audio_llm.longjob.study_done' => 'Study complete',
    'audio_llm.longjob.mod_build' => 'Building moderation pack…',
    'audio_llm.longjob.mod_llm' => 'Sending {n} records to LLM…',
    'audio_llm.longjob.mod_done' => 'Moderation done',
    'audio_llm.err.forbidden' => 'Forbidden',
    'audio_llm.summary' => 'Summary',
    'audio_llm.results' => 'Results',
    'audio_llm.err.prompt' => 'Prompt is required.',
    'audio_llm.err.admin' => 'Select an employee.',
    'audio_llm.err.range' => 'Set a valid date/time range.',
    'audio_llm.err.ids' => 'Provide record IDs.',
    'audio_llm.err.none' => 'No matching records.',
    'audio_llm.err.trigger' => 'Set trigger product ID.',
    'audio_llm.err.not_found' => 'Study not found.',
    'audio_llm.err.llm' => 'LLM error',
    'audio_llm.col.record' => 'Record',
    'audio_llm.col.result' => 'Result',
    'audio_llm.col.error' => 'Error',
    'audio_llm.pick_employee' => '— select employee —',
    'audio_llm.cyclic.on' => 'on',
    'audio_llm.cyclic.off' => 'off',
    'audio_llm.cyclic.good' => 'product #{id}',
    'audio_llm.spawned.parent' => 'template #{id}',
    'audio_llm.spawned.proc' => 'proc #{id}',
    'audio_llm.module.description' => 'LLM studies on audio records: cyclic templates and staff day-report spawn.',
    'audio_llm.module.summary' => 'Enable for AI analysis of recordings. Requires llm + audio + audio_dicts. Soft staff_reports/comments/procedures/contracts. Turn on after llm keys and audio dicts are ready.',
    'audio_llm.perm.delete' => 'Delete LLM studies',
    'audio_llm.moderation.title' => 'LLM moderation',
    'audio_llm.moderation.lede' => 'Quick scan of the pack: only significant one-liners with record IDs (skimmable in seconds).',
    'audio_llm.moderation.btn_run' => 'Run moderation',
    'audio_llm.moderation.need_scope' => 'Open one employee’s day from the records calendar (employee + day filters), then run moderation.',
    'audio_llm.moderation.working' => 'Analyzing… this may take a few minutes',
    'audio_llm.moderation.done' => 'Done',
    'audio_llm.moderation.error' => 'Error',
    'audio_llm.moderation.network' => 'Network error',
    'audio_llm.moderation.meta' => 'Pending: {pending}, context: {context}',
    'audio_llm.moderation.err.scope' => 'Employee and a concrete day are required.',
    'audio_llm.moderation.err.tables' => 'Records/reviews tables unavailable.',
    'audio_llm.moderation.err.none' => 'No recordings pending review.',
    'audio_llm.moderation.err.too_many' => 'Too many pending recordings ({n}, limit {max}). Narrow the day or range.',
    'audio_llm.moderation.err.llm_not_ready' => 'LLM is not configured. Check the llm module and profiles at /llm/tokens.',
    'audio_llm.moderation.block.context_note' => 'Context (neighboring record, not in the review queue):',
    'audio_llm.moderation.block.record_id' => 'Record ID: {id}',
    'audio_llm.moderation.block.time' => 'Time: {start}–{end}',
    'audio_llm.moderation.block.dicts' => 'Dictionary hits: {names}',
    'audio_llm.moderation.block.transcript_label' => 'Transcript:',
    'audio_llm.moderation.block.transcript_empty' => '(empty or only garbage)',
    'audio_llm.moderation.settings.legend' => 'LLM review moderator',
    'audio_llm.moderation.settings.hint' => 'Prompts for the pending-review queue assistant. Fields show the effective text (built-in default or your override). Saving text identical to the default switches back to the built-in version.',
    'audio_llm.moderation.settings.system' => 'System prompt',
    'audio_llm.moderation.settings.user' => 'User template',
    'audio_llm.moderation.settings.placeholder_default' => 'Empty = built-in default',
    'audio_llm.moderation.settings.placeholders' => 'Template placeholders: {employee_name}, {date}, {transcripts}',
    'audio_llm.moderation.settings.using_default' => 'currently: built-in default',
    'audio_llm.moderation.settings.using_custom' => 'currently: custom text',
    'audio_llm.moderation.settings.reset_fields' => 'Fill fields with default',
    'audio_llm.moderation.settings.reset_save' => 'Reset and save default',
    'audio_llm.moderation.settings.reset_confirm' => 'Clear saved prompts and use the built-in default again?',
    'audio_llm.setup.step.config' => 'Copy or fill module settings (cfg/modules/audio_llm.ini).',
    'audio_llm.setup.step.config_help' => 'Open settings and enter required values (tokens, endpoints).',
    'audio_llm.setup.ask.config' => 'Open settings and enter required values (tokens, endpoints).',
    'audio_llm.setup.choice.open' => 'Open settings',
    'audio_llm.module.offer' => 'AI conversation review',
    'audio_llm.module.pitch' => 'AI rates conversations against your questions',
];
