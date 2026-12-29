<?php
declare(strict_types=1);
return [
    'onec_bit_umc.module.name' => '1C：BIT.UMC（医疗信息系统）',
    'onec_bit_umc.module.description' => '面向 1C 中枢的 BIT.UMC 配置字段映射：患者、医生、服务、就诊、收款、退款。草稿。',
    'onec_bit_umc.module.summary' => '与 1C 中枢（onec）一同启用，适用于在 BIT.UMC 中管理患者和收银的诊所。草稿：对象和字段名称尚未与真实数据库核对——请先对照 $metadata，并在 var/onec/overrides/onec_bit_umc.json 中修正。在假名化模式下，姓名、地址和诊断永远不会被请求。',
    'onec_bit_umc.module.offer' => '1C：BIT.UMC（医疗）',
    'onec_bit_umc.module.pitch' => '来自 BIT.UMC 的患者、医生、服务、就诊和付款',
];
