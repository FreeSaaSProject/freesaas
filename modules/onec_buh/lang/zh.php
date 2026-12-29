<?php
declare(strict_types=1);
return [
    'onec_buh.module.name' => '1C：会计',
    'onec_buh.module.description' => '面向 1C 中枢的 1C 会计字段映射：现金和银行单据进入资金账。草稿。',
    'onec_buh.module.summary' => '与 1C 中枢（onec）一同启用，将会计中的支出单据导入资金账。默认启用现金支出凭证；银行和收入单据默认关闭，因为同一笔资金可能已经来自医疗系统或 banks 模块——每条资金流只选一个来源。不会请求客户、员工或付款用途。草稿：名称尚未与真实数据库核对。',
    'onec_buh.module.offer' => '1C：会计',
    'onec_buh.module.pitch' => '现金和银行单据进入资金核算',
];
