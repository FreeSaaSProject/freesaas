<?php
declare(strict_types=1);
return [
    'onec_bit_umc.module.name' => '1C：BIT.UMC（医疗信息系统）',
    'onec_bit_umc.module.description' => '面向 1C 中枢的 BIT.UMC 配置字段映射：患者、医生、服务与价格、就诊、收款、退款、分院、排班、预约、礼品卡、工资计提。草稿。',
    'onec_bit_umc.module.summary' => '与 1C 中枢（onec）一同启用，适用于在 BIT.UMC 中管理患者和收银的诊所。草稿：对象名称已与 BIT.UMC KORP 2.1.25 的 $metadata 核对，金额仍需与 1C 报表对账。在假名化模式下，患者只是单据中的引用，姓名、电话和备注不会被请求。实名模式需要发布客户目录和联系信息寄存器。1C 未开放的可选对象会被跳过。',
    'onec_bit_umc.module.offer' => '1C：BIT.UMC（医疗）',
    'onec_bit_umc.module.pitch' => '来自 BIT.UMC 的患者、医生、服务、就诊和付款',
    'onec_bit_umc.change.branch_cash.title' => '1C：按分院记录收款与支出',
    'onec_bit_umc.change.branch_cash.benefit' => '来自 1C 的患者付款和对外付款记入对应分院账户，支出会出现在流水中。',
    'onec_bit_umc.change.real_map.title' => 'BIT.UMC：映射已对照诊所库',
    'onec_bit_umc.change.real_map.benefit' => '拉取读取员工、目录、服务单据和预约。写回会在 1C 中创建预约。',
    'onec_bit_umc.change.header_sum.title' => 'BIT.UMC：就诊金额取自单据合计',
    'onec_bit_umc.change.header_sum.benefit' => '就诊流水写入单据金额。没有现金或刷卡行的退款使用单据合计。',
    'onec_bit_umc.change.pay_kinds.title' => 'BIT.UMC：付款方式与现金分开',
    'onec_bit_umc.change.pay_kinds.benefit' => '现金和刷卡进入台账。礼品卡和公司承担的付款单独统计。',
    'onec_bit_umc.change.warehouses.title' => 'BIT.UMC：从目录加载仓库',
    'onec_bit_umc.change.warehouses.benefit' => '仓库卡片从 1C 加载。仓库单据上的结存暂不入账。',
    'onec_bit_umc.change.insurance.title' => 'BIT.UMC：保单与保险就诊',
    'onec_bit_umc.change.insurance.benefit' => '保单种类、协议和保单从 1C 加载。带保险往来单位的就诊进入单独流水。',
    'onec_bit_umc.change.staff_positions.title' => 'BIT.UMC：员工职位',
    'onec_bit_umc.change.staff_positions.benefit' => '员工列表显示 1C 中已填写的职位。',
];
