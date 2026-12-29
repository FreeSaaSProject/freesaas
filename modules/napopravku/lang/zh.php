<?php
declare(strict_types=1);

return [
    'napopravku.module.name' => 'NaPopravku（RTA API）',
    'napopravku.module.description' => '通过 RTA API 与 NaPopravku 同步在线预约、排班、医生和服务',
    'napopravku.module.summary' => '适用于入驻 NaPopravku 的诊所：通过 RTA API 推送诊所/医生/服务和 30 天号源（每 10 分钟），并轮询入站预约。需要 clients、booking、catalog、workweeks。',

    'napopravku.perm.view' => 'NaPopravku：查看状态和同步日志',
    'napopravku.perm.edit' => 'NaPopravku：运行同步和编辑设置',

    'napopravku.menu.group' => 'NaPopravku',
    'napopravku.menu.status' => 'NaPopravku 状态',
    'napopravku.menu.settings' => 'NaPopravku 设置',

    'napopravku.title.status' => 'NaPopravku 集成（RTA API）',
    'napopravku.title.settings' => 'NaPopravku 设置',

    'napopravku.cron.poll_appointments' => 'NaPopravku：轮询入站预约',
    'napopravku.cron.push_schedule' => 'NaPopravku：推送空闲号源',
    'napopravku.cron.push_catalog' => 'NaPopravku：推送诊所、医生和服务',

    'napopravku.btn.ping' => '测试连接',
    'napopravku.btn.push_catalog' => '推送目录',
    'napopravku.btn.push_schedule' => '推送号源',
    'napopravku.btn.poll_appointments' => '轮询预约',
    'napopravku.btn.settings' => '设置',
    'napopravku.btn.save' => '保存',

    'napopravku.mode.stub' => '模拟（本地试运行，无出站 HTTP）',
    'napopravku.mode.live' => '正式（RTA API）',

    'napopravku.status.mode' => '模式',
    'napopravku.status.doctors_bound' => '已绑定医生',
    'napopravku.status.services_bound' => '已映射服务',
    'napopravku.status.appointments' => '来自 NaPopravku 的预约',

    'napopravku.section.doctors' => '已绑定专家',
    'napopravku.section.log' => '同步日志',
    'napopravku.section.api' => 'RTA API 连接',
    'napopravku.section.clinic' => '诊所',
    'napopravku.section.export' => '导出选项',

    'napopravku.col.doctor' => '专家',
    'napopravku.col.external_id' => 'MIS / RTA ID',
    'napopravku.col.specialty' => '专业',
    'napopravku.col.booking' => '在线预约',
    'napopravku.col.profile' => '资料页',
    'napopravku.col.time' => '时间',
    'napopravku.col.action' => '操作',
    'napopravku.col.status' => '状态',
    'napopravku.col.details' => '详情',

    'napopravku.empty.doctors' => '尚未绑定专家。请在员工编辑页配置 NaPopravku 部分。',
    'napopravku.empty.log' => '暂无同步日志。',

    'napopravku.field.mode' => '模式',
    'napopravku.field.api_base_url' => 'RTA API 基础 URL',
    'napopravku.field.api_token' => 'RTA API Bearer 令牌',
    'napopravku.field.token_hint' => '留空则保持当前值。',
    'napopravku.field.clinic_external_id' => '诊所外部 ID（mis_clinic_id）',
    'napopravku.field.clinic_name' => '诊所名称',
    'napopravku.field.horizon_days' => '号源导出范围（天）',
    'napopravku.field.slot_step_min' => '号源步长（分钟）',
    'napopravku.field.cron_enabled' => '启用 Cron 自动同步',

    'napopravku.user_edit.title' => 'NaPopravku（RTA API）',
    'napopravku.user_edit.booking_enabled' => '允许通过 NaPopravku 在线预约',
    'napopravku.user_edit.external_id' => '医生 ID（mis_doctor_id）',
    'napopravku.user_edit.profile_url' => 'NaPopravku 资料页 URL',
    'napopravku.user_edit.specialty' => '专业',
    'napopravku.user_edit.primary_product' => '主要咨询服务',
    'napopravku.user_edit.primary_product_none' => '— 未选择 —',

    'napopravku.yes' => '是',
    'napopravku.no' => '否',

    'napopravku.flash.saved' => 'NaPopravku 设置已保存。',
    'napopravku.flash.ping_ok' => '连接测试完成（模式：{mode}）。',
    'napopravku.flash.catalog_ok' => '目录已推送：{doctors} 位医生，{services} 项服务。',
    'napopravku.flash.schedule_ok' => '号源已推送：{doctors} 位医生，{slots} 个号源。',
    'napopravku.flash.poll_ok' => '预约已轮询：获取 {fetched} 条，创建 {created} 条。',
    'napopravku.flash.service_saved' => '服务映射已保存。',
    'napopravku.err.sync' => '同步错误：{msg}',
    'napopravku.err.action' => '未知操作。',
    'napopravku.module.offer' => 'NaPopravku',
    'napopravku.module.pitch' => '医生排班和来自平台的患者预约',
];
