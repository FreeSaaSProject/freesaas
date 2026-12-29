<?php
declare(strict_types=1);

return [
    // Words models answer with (I18n::words, not shown on screen): a|b|c, `stem*` takes any ending.
    'audio_llm.words.yes' => '是',
    'audio_llm.words.no' => '否',
    'audio_llm.words.not_found' => '未找到',
    'audio_llm.words.empty' => '无|没有|未找到|未发现',
    // First line of the moderation report, as the prompt below asks for it.
    'audio_llm.words.verdict' => '有事件|无重要事件',
    // Prompts for the model.
    'audio_llm.prompt.record' => <<<'PROMPT'
你负责分析沙龙/SPA 员工与客人对话的转写文本。
你会收到一条录音的完整转写和一项研究任务。
严格按照用户提示的含义完成任务。
不要编造转写中没有的事实。
PROMPT,
    'audio_llm.prompt.record_found' => <<<'PROMPT'
任务要求给出 found 判定。严格只用一个 JSON 对象回答，JSON 之外不得有文字。
首选格式：
{ "result": { "found": true|false, "evidence": "简短引文或未找到" } }
也允许：
{ "found": true|false, "evidence": "..." }
或 { "result": "{\"found\":true,\"evidence\":\"...\"}" }。
result 绝不能为空：必须给出 found=true 或 found=false。
PROMPT,
    'audio_llm.prompt.record_text' => <<<'PROMPT'
如果按任务没有找到任何内容，请在 result 字段返回空字符串。
严格用紧凑 JSON 回答，JSON 之外不得有文字：
{ "result": "..." }
result 字段为针对任务的简短中文回答，或空字符串。
PROMPT,
    'audio_llm.prompt.summary' => <<<'PROMPT'
你负责分析员工与客人对话录音的研究结果。
你会收到原始研究任务，以及各条录音的有效回答列表。
请用中文写一份简短的总体摘要：
- 指出典型原因、规律和反复出现的说法；
- 适当时给出相关案例的数量；
- 不要编造所给回答中没有的内容；
- 3–8 句话或简短的结构化列表。
严格用 JSON 回答：{ "summary": "..." }
PROMPT,
    'audio_llm.prompt.found_suffix' => <<<'PROMPT'
严格用 JSON 回答（任一格式）：
1) {"result":{"found":true|false,"evidence":"..."}}
2) {"found":true|false,"evidence":"..."}
不要返回空的 result。只有转写证实了条件时才能 found=true。
PROMPT,
    'audio_llm.prompt.moderation_system' => <<<'PROMPT'
你为管理者快速扫描转写文本。
录音已按词典筛选；命中词典只是查看的理由，不是证据。

找出对管理有意义的内容。以下情况也视为重要：

- 工作软件 / 应用 / 收银 / CRM / 客户预约的故障和异常，
  导致无法正常服务客人或办理业务；
- 工资、提成、奖金、会员卡的计算不清楚或有争议
  （员工不明白金额、“应该自动计入却没有计入”、
  屏幕显示与实际不符）；
- 工作设备（电话、扫描器、手环、终端）损坏，
  并因此影响服务；
- 未解决的客户投诉、结算错误、影响服务的冲突、
  明确的离职/缺勤、系统性的组织问题、有用的建议。

不要追究责任人，不要做心理判断，不要编造。
玩笑、无上下文的脏话、传闻、日常闲聊、室温之类的小事——跳过。
偶尔一次“界面不方便”且没有后果——跳过；
反复出现的故障或钱款不清——保留。
多条录音中的同一事件合并为一项。
如果确实没有上述主题，结果为空是正常的。

格式（严格）：

第一行必须是以下之一：
有事件
或
无重要事件

如果有事件——使用编号列表。每项正好两行：
N. 简短要点（约 12 个词以内）。ID 123 18:37; ID 456 16:31
«转写中的简短原文引用，5–20 个词»

引用规则：
- 每项一条引用（事件来自多条录音时，选最能说明问题的）；
- 只用转写中的原话，不转述，不编造；
- 用尖引号 «…» 括起；不要使用 markdown（** , ---）。

每项第一行末尾只写录音 ID 和时间（开始时间或区块标题中的时间段）。
不写优先级，不写“为什么重要”“可信度”“行动”，不写总体结论。
最多 5 项。各项之间空一行。
PROMPT,
    'audio_llm.prompt.moderation_user' => <<<'PROMPT'
员工：{employee_name}
日期：{date}

简短：只写重要事件。
每项一行要点（含 ID/时间），另起一行写原文引用 «…»。
不要复述整段对话。
注意工作软件的故障，以及关于工资/计提的谈话，
如果这妨碍工作或让员工感到困惑。

转写文本：

{transcripts}
PROMPT,
    'audio_llm.err.no_transcript' => '没有转写或只有噪音',
    'audio_llm.cyclic.no_records' => '没有录音',
    'audio_llm.cyclic.study_title' => '{title} / 项目 №{id}',
    'audio_llm.cyclic.default_title' => '项目检查',
    'audio_llm.cyclic.result' => '项目 №{id}。结果：{verdict}。',
    'audio_llm.cyclic.verdict_yes' => '是',
    'audio_llm.cyclic.verdict_no' => '否',
    'audio_llm.cyclic.amount' => '金额：{sum}。',
    'audio_llm.cyclic.link_procedure' => '项目 №{id}',
    'audio_llm.cyclic.no_procedure' => '未指定项目',
    'audio_llm.cyclic.link_records' => '录音（{n}）',
    'audio_llm.cyclic.records_not_found' => '未找到录音',
    'audio_llm.cyclic.link_study' => '研究 №{id}',
    'audio_llm.cyclic.no_study' => '未进行研究',
    'audio_llm.cyclic.for_manager' => '致管理者：{links}。周期 №{id}。',
    'audio_llm.module.name' => '音频 LLM 研究',
    'audio_llm.perm.view' => '查看 LLM 研究',
    'audio_llm.perm.edit' => '编辑 LLM 研究',
    'audio_llm.menu.studies' => 'LLM 研究',
    'audio_llm.list.title' => 'LLM 研究',
    'audio_llm.list.lede' => '对音频转写文本运行提示词；循环模板为员工日报提供数据。',
    'audio_llm.list.empty' => '此标签页中没有研究。',
    'audio_llm.list.add' => '新建研究',
    'audio_llm.kind.regular' => '常规',
    'audio_llm.kind.cyclic' => '循环',
    'audio_llm.kind.spawned' => '派生',
    'audio_llm.col.id' => 'ID',
    'audio_llm.col.title' => '标题',
    'audio_llm.col.mode' => '选取方式',
    'audio_llm.col.extra' => '详情',
    'audio_llm.col.progress' => '进度',
    'audio_llm.col.meaningful' => '有意义',
    'audio_llm.col.status' => '状态',
    'audio_llm.col.created' => '创建时间',
    'audio_llm.mode.admin_range' => '员工 + 时间范围',
    'audio_llm.mode.record_ids' => '录音 ID',
    'audio_llm.mode.cyclic' => '循环模板',
    'audio_llm.status.0' => '待处理',
    'audio_llm.status.1' => '处理中',
    'audio_llm.status.2' => '已完成',
    'audio_llm.status.3' => '错误',
    'audio_llm.result.0' => '待处理',
    'audio_llm.result.1' => '处理中',
    'audio_llm.result.2' => '已完成',
    'audio_llm.result.3' => '错误',
    'audio_llm.result.4' => '已跳过',
    'audio_llm.new.title' => '新建 LLM 研究',
    'audio_llm.edit.title' => 'LLM 研究',
    'audio_llm.field.title' => '标题',
    'audio_llm.field.prompt' => '提示词',
    'audio_llm.field.is_cyclic' => '循环模板（不使用录音队列）',
    'audio_llm.field.cyclic_enabled' => '用于日报',
    'audio_llm.field.trigger_good' => '触发商品 ID',
    'audio_llm.field.amount_pos' => 'found=true 时的金额',
    'audio_llm.field.amount_neg' => 'found=false / 无音频时的金额',
    'audio_llm.field.selection' => '选取模式',
    'audio_llm.field.id_admin' => '员工',
    'audio_llm.field.dt_start' => '范围开始',
    'audio_llm.field.dt_end' => '范围结束',
    'audio_llm.field.record_ids' => '录音 ID（以逗号分隔）',
    'audio_llm.field.create' => '创建',
    'audio_llm.field.save' => '保存',
    'audio_llm.action.process' => '处理下一条',
    'audio_llm.action.process_all' => '处理至完成',
    'audio_llm.action.reset' => '重置队列',
    'audio_llm.action.summary' => '生成摘要',
    'audio_llm.action.retry' => '重试',
    'audio_llm.action.delete' => '删除',
    'audio_llm.action.copy' => '复制',
    'audio_llm.progress' => '进度：{done}/{total}（{percent}%）',
    'audio_llm.longjob.study_start' => '研究 #{id}：{pending} 条待处理',
    'audio_llm.longjob.study_tick' => '已处理 {processed}（完成 {done}/{total}）',
    'audio_llm.longjob.study_done' => '研究完成',
    'audio_llm.longjob.mod_build' => '正在生成审核包…',
    'audio_llm.longjob.mod_llm' => '正在向 LLM 发送 {n} 条录音…',
    'audio_llm.longjob.mod_done' => '审核完成',
    'audio_llm.err.forbidden' => '禁止访问',
    'audio_llm.summary' => '摘要',
    'audio_llm.results' => '结果',
    'audio_llm.err.prompt' => '必须填写提示词。',
    'audio_llm.err.admin' => '请选择员工。',
    'audio_llm.err.range' => '请设置有效的日期/时间范围。',
    'audio_llm.err.ids' => '请提供录音 ID。',
    'audio_llm.err.none' => '没有匹配的录音。',
    'audio_llm.err.trigger' => '请设置触发商品 ID。',
    'audio_llm.err.not_found' => '未找到研究。',
    'audio_llm.err.llm' => 'LLM 错误',
    'audio_llm.col.record' => '录音',
    'audio_llm.col.result' => '结果',
    'audio_llm.col.error' => '错误',
    'audio_llm.pick_employee' => '— 选择员工 —',
    'audio_llm.cyclic.on' => '开',
    'audio_llm.cyclic.off' => '关',
    'audio_llm.cyclic.good' => '商品 #{id}',
    'audio_llm.spawned.parent' => '模板 #{id}',
    'audio_llm.spawned.proc' => '项目 #{id}',
    'audio_llm.module.description' => '针对音频录音的 LLM 研究：循环模板和员工日报派生。',
    'audio_llm.module.summary' => '需要对录音进行 AI 分析时启用。依赖 llm + audio + audio_dicts。staff_reports/comments/procedures/contracts 为可选依赖。请在 llm 密钥和音频词典准备好后再启用。',
    'audio_llm.perm.delete' => '删除 LLM 研究',
    'audio_llm.moderation.title' => 'LLM 审核',
    'audio_llm.moderation.lede' => '快速浏览录音包：只列出重要的单行结论并附录音 ID（几秒即可浏览）。',
    'audio_llm.moderation.btn_run' => '运行审核',
    'audio_llm.moderation.need_scope' => '请在录音日历中打开某位员工的某一天（员工 + 日期筛选），然后运行审核。',
    'audio_llm.moderation.working' => '分析中…可能需要几分钟',
    'audio_llm.moderation.done' => '完成',
    'audio_llm.moderation.error' => '错误',
    'audio_llm.moderation.network' => '网络错误',
    'audio_llm.moderation.meta' => '待审：{pending}，上下文：{context}',
    'audio_llm.moderation.err.scope' => '需要指定员工和具体日期。',
    'audio_llm.moderation.err.tables' => '录音/审核表不可用。',
    'audio_llm.moderation.err.none' => '没有待审核的录音。',
    'audio_llm.moderation.err.too_many' => '待审核录音过多（{n} 条，上限 {max}）。请缩小日期或范围。',
    'audio_llm.moderation.err.llm_not_ready' => 'LLM 未配置。请检查 llm 模块以及 /llm/tokens 中的配置。',
    'audio_llm.moderation.block.context_note' => '上下文（相邻录音，不在审核队列中）：',
    'audio_llm.moderation.block.record_id' => '录音 ID：{id}',
    'audio_llm.moderation.block.time' => '时间：{start}–{end}',
    'audio_llm.moderation.block.dicts' => '词典命中：{names}',
    'audio_llm.moderation.block.transcript_label' => '转写文本：',
    'audio_llm.moderation.block.transcript_empty' => '（为空或仅有无效内容）',
    'audio_llm.moderation.settings.legend' => 'LLM 审核员',
    'audio_llm.moderation.settings.hint' => '待审队列助手的提示词。字段显示当前生效的文本（内置默认或您的自定义内容）。保存与默认值相同的文本会切回内置版本。',
    'audio_llm.moderation.settings.system' => '系统提示词',
    'audio_llm.moderation.settings.user' => '用户模板',
    'audio_llm.moderation.settings.placeholder_default' => '留空 = 内置默认',
    'audio_llm.moderation.settings.placeholders' => '模板占位符：{employee_name}、{date}、{transcripts}',
    'audio_llm.moderation.settings.using_default' => '当前：内置默认',
    'audio_llm.moderation.settings.using_custom' => '当前：自定义文本',
    'audio_llm.moderation.settings.reset_fields' => '用默认值填充字段',
    'audio_llm.moderation.settings.reset_save' => '重置并保存默认值',
    'audio_llm.moderation.settings.reset_confirm' => '清除已保存的提示词并重新使用内置默认值？',
    'audio_llm.setup.step.config' => '复制或填写模块设置（cfg/modules/audio_llm.ini）。',
    'audio_llm.setup.step.config_help' => '打开设置并填写必填项（令牌、端点）。',
    'audio_llm.setup.ask.config' => '打开设置并填写必填项（令牌、端点）。',
    'audio_llm.setup.choice.open' => '打开设置',
    'audio_llm.module.offer' => 'AI 对话分析',
    'audio_llm.module.pitch' => 'AI 按您的问题评估对话',
];
