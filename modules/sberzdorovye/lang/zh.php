<?php
declare(strict_types=1);

return [
    'sberzdorovye.module.name' => 'SberZdorovye（合作伙伴 API）',
    'sberzdorovye.module.description' => 'SberZdorovye 的在线预约和拉取式 JSON API（诊所、医生、服务、号源、预约单）',
    'sberzdorovye.module.summary' => '适用于入驻 SberZdorovye 的诊所：提供令牌认证的拉取端点，涵盖诊所、医生、服务、号源以及预约的创建/取消/状态。需要 clients、booking、catalog、workweeks。',

    'sberzdorovye.perm.view' => 'SberZdorovye：查看状态和日志',
    'sberzdorovye.perm.edit' => 'SberZdorovye：预览数据源和编辑设置',

    'sberzdorovye.menu.group' => 'SberZdorovye',
    'sberzdorovye.menu.status' => 'SberZdorovye 状态',
    'sberzdorovye.menu.settings' => 'SberZdorovye 设置',

    'sberzdorovye.title.status' => 'SberZdorovye 集成',
    'sberzdorovye.title.settings' => 'SberZdorovye 设置',

    'sberzdorovye.btn.preview_feed' => '预览数据源',
    'sberzdorovye.btn.settings' => '设置',
    'sberzdorovye.btn.save' => '保存',

    'sberzdorovye.mode.stub' => '模拟（本地试运行）',
    'sberzdorovye.mode.live' => '正式（Partner API）',

    'sberzdorovye.status.mode' => '模式',
    'sberzdorovye.status.doctors_bound' => '已绑定医生',
    'sberzdorovye.status.services_bound' => '已映射服务',
    'sberzdorovye.status.appointments' => '来自 SberZdorovye 的预约',

    'sberzdorovye.section.doctors' => '已绑定专家',
    'sberzdorovye.section.log' => '交换日志',
    'sberzdorovye.section.api' => 'Partner API 令牌',
    'sberzdorovye.section.clinic' => '诊所',
    'sberzdorovye.section.export' => '排班选项',

    'sberzdorovye.col.doctor' => '专家',
    'sberzdorovye.col.external_id' => '医生 ID',
    'sberzdorovye.col.specialty' => '专业',
    'sberzdorovye.col.booking' => '在线预约',
    'sberzdorovye.col.profile' => '资料页',
    'sberzdorovye.col.time' => '时间',
    'sberzdorovye.col.action' => '操作',
    'sberzdorovye.col.status' => '状态',
    'sberzdorovye.col.details' => '详情',

    'sberzdorovye.empty.doctors' => '尚未绑定专家。请在员工编辑页配置 SberZdorovye 部分。',
    'sberzdorovye.empty.log' => '暂无交换日志。',

    'sberzdorovye.field.mode' => '模式',
    'sberzdorovye.field.api_token' => 'API 令牌（X-Sberzdorovye-Token / Bearer）',
    'sberzdorovye.field.token_hint' => '留空则保持当前值。',
    'sberzdorovye.field.clinic_external_id' => '诊所外部 ID',
    'sberzdorovye.field.clinic_name' => '诊所名称',
    'sberzdorovye.field.horizon_days' => '号源范围（天）',
    'sberzdorovye.field.slot_step_min' => '号源步长（分钟）',

    'sberzdorovye.user_edit.title' => 'SberZdorovye（合作伙伴 API）',
    'sberzdorovye.user_edit.booking_enabled' => '允许通过 SberZdorovye 在线预约',
    'sberzdorovye.user_edit.external_id' => 'SberZdorovye 中的医生 ID',
    'sberzdorovye.user_edit.profile_url' => 'SberZdorovye 资料页 URL',
    'sberzdorovye.user_edit.specialty' => '专业',
    'sberzdorovye.user_edit.primary_product' => '主要咨询服务',
    'sberzdorovye.user_edit.primary_product_none' => '— 未选择 —',

    'sberzdorovye.yes' => '是',
    'sberzdorovye.no' => '否',

    'sberzdorovye.flash.saved' => 'SberZdorovye 设置已保存。',
    'sberzdorovye.flash.preview_ok' => '数据源已预览：{doctors} 位医生，{services} 项服务，{slots} 个号源。',
    'sberzdorovye.flash.service_saved' => '服务映射已保存。',
    'sberzdorovye.err.action' => '未知操作。',
    'sberzdorovye.module.offer' => 'SberZdorovye',
    'sberzdorovye.module.pitch' => '医生排班和来自平台的患者预约',
];
