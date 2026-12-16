<?php
declare(strict_types=1);

return [
    'prodoctorov.module.name' => 'ProDoctorov',
    'prodoctorov.module.description' => 'ProDoctorov / MedFlex 集成：医生绑定、小部件和在线预约',
    'prodoctorov.module.summary' => '适用于通过 MedFlex 与 ProDoctorov 集成的诊所：导出排班和服务，将入站在线预约写入 booking/calendar，绑定员工资料，以及店面小部件/评分。',

    'prodoctorov.perm.view' => '查看 ProDoctorov 集成',
    'prodoctorov.perm.edit' => '管理 ProDoctorov 集成',

    'prodoctorov.menu.group' => '集成',
    'prodoctorov.menu.status' => 'ProDoctorov',
    'prodoctorov.menu.settings' => 'ProDoctorov 设置',

    'prodoctorov.cron.push_schedule' => 'ProDoctorov：向 MedFlex 推送排班',
    'prodoctorov.cron.sync_meta' => 'ProDoctorov：同步医生评分',

    'prodoctorov.title.status' => 'ProDoctorov 集成',
    'prodoctorov.title.settings' => 'ProDoctorov / MedFlex 设置',

    'prodoctorov.mode.stub' => '模拟模式（本地试运行）',
    'prodoctorov.mode.live' => '正式模式（MedFlex API）',

    'prodoctorov.status.mode' => '传输模式',
    'prodoctorov.status.doctors_bound' => '已启用预约的医生',
    'prodoctorov.status.services_bound' => '已启用预约的服务',
    'prodoctorov.status.appointments' => 'ProDoctorov 预约',
    'prodoctorov.status.readiness' => '在线预约就绪状态',
    'prodoctorov.status.ready_ok' => '要求已满足（至少 3 位医生且不少于 30% 的员工）',
    'prodoctorov.status.ready_warn' => '请至少为 3 位医生且不少于 30% 的在职员工启用预约（当前：{enabled} / {total}，{pct}%）',

    'prodoctorov.btn.ping' => '测试连接',
    'prodoctorov.btn.push_schedule' => '推送排班',
    'prodoctorov.btn.push_services' => '推送服务',
    'prodoctorov.btn.sync_meta' => '同步评分',
    'prodoctorov.btn.settings' => '设置',
    'prodoctorov.btn.save' => '保存',

    'prodoctorov.section.doctors' => '已绑定专家',
    'prodoctorov.section.services' => '已绑定服务',
    'prodoctorov.section.log' => '同步日志',
    'prodoctorov.section.widget' => '诊所资料与小部件',
    'prodoctorov.section.api' => 'MedFlex API 连接',
    'prodoctorov.section.export' => '排班导出选项',

    'prodoctorov.col.doctor' => '专家',
    'prodoctorov.col.external_id' => '外部 ID',
    'prodoctorov.col.specialty' => '专业',
    'prodoctorov.col.booking' => '在线预约',
    'prodoctorov.col.rating' => '评分',
    'prodoctorov.col.profile' => '资料页',
    'prodoctorov.col.service' => '服务',
    'prodoctorov.col.action' => '操作',
    'prodoctorov.col.status' => '状态',
    'prodoctorov.col.details' => '详情',
    'prodoctorov.col.time' => '时间',

    'prodoctorov.yes' => '是',
    'prodoctorov.no' => '否',
    'prodoctorov.empty.doctors' => '尚未绑定专家。请在“团队”中编辑员工以关联其 ProDoctorov 资料。',
    'prodoctorov.empty.services' => '尚未映射服务。',
    'prodoctorov.empty.log' => '暂无同步日志。',

    'prodoctorov.field.mode' => '传输模式',
    'prodoctorov.field.api_base_url' => 'MedFlex API 基础 URL',
    'prodoctorov.field.mis_token' => 'MIS 令牌（MedFlex）',
    'prodoctorov.field.clinic_token' => '诊所公开令牌（可选）',
    'prodoctorov.field.webhook_secret' => '入站 webhook 密钥',
    'prodoctorov.field.clinic_external_id' => '诊所外部 ID',
    'prodoctorov.field.clinic_profile_url' => '诊所 ProDoctorov URL',
    'prodoctorov.field.clinic_widget_html' => 'ProDoctorov 官方小部件 HTML',
    'prodoctorov.field.horizon_days' => '排班导出范围（天）',
    'prodoctorov.field.slot_step_min' => '号源步长（分钟）',
    'prodoctorov.field.cron_enabled' => '启用 Cron 定时导出',
    'prodoctorov.field.token_hint' => '留空则保持现有值。',

    'prodoctorov.user_edit.title' => 'ProDoctorov / MedFlex',
    'prodoctorov.user_edit.external_id' => 'MedFlex 中的医生 ID',
    'prodoctorov.user_edit.profile_url' => 'ProDoctorov 资料页 URL',
    'prodoctorov.user_edit.booking_enabled' => '启用 ProDoctorov 在线预约',
    'prodoctorov.user_edit.specialty' => 'ProDoctorov 上的专业',
    'prodoctorov.user_edit.primary_product' => '主要咨询服务',
    'prodoctorov.user_edit.primary_product_none' => '— 无 —',
    'prodoctorov.user_edit.age_min' => '患者最小年龄',
    'prodoctorov.user_edit.age_max' => '患者最大年龄（不含）',

    'prodoctorov.widget.reviews_link' => 'ProDoctorov 上的评价',
    'prodoctorov.widget.rating_label' => 'ProDoctorov 评分',

    'prodoctorov.flash.saved' => 'ProDoctorov 设置已保存。',
    'prodoctorov.flash.ping_ok' => 'MedFlex 连接正常（{mode}）。',
    'prodoctorov.flash.schedule_ok' => '排班已推送：{doctors} 位医生，{slots} 个号源。',
    'prodoctorov.flash.services_ok' => '服务已推送：{services} 项。',
    'prodoctorov.flash.meta_ok' => '评分已更新：{updated} 位医生。',
    'prodoctorov.flash.service_saved' => '服务映射已保存。',
    'prodoctorov.err.action' => '未知操作。',
    'prodoctorov.err.sync' => '同步错误：{msg}',
];
