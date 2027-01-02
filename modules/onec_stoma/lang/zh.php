<?php
declare(strict_types=1);
return [
    'onec_stoma.module.name' => '1C：医学.口腔',
    'onec_stoma.module.description' => '面向 1C 中枢的 1C：医学.口腔字段映射：患者、医生、服务和就诊。拉取使用 OData；推送使用官方 HTTP 预约接口。草稿。',
    'onec_stoma.module.summary' => '与 1C 中枢（onec）一同启用，适用于在 1C：医学.口腔中管理患者和预约的口腔诊所。草稿：OData 名称尚未与真实数据库核对。推送默认关闭；在连接上开启后，客户和预约经 /hs/api/v1/ 写回。',
    'onec_stoma.module.offer' => '1C 口腔',
    'onec_stoma.module.pitch' => '来自 1C 口腔的患者、医生、服务和就诊',
];
