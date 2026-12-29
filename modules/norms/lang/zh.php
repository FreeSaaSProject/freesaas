<?php
declare(strict_types=1);

return [
    'norms.module.name' => '消耗定额',
    'norms.menu.list' => '标准消耗定额',
    'norms.perm.view' => '定额（查看）',
    'norms.perm.edit' => '定额（编辑）',
    'norms.list.empty' => '未找到定额',
    'norms.col.proc' => '疗程',
    'norms.col.good' => '材料',
    'norms.col.qtyu' => '数量（旧版）',
    'norms.col.qtyu2' => '使用单位',
    'norms.edit.title_new' => '新建定额',
    'norms.edit.title' => '定额 #{id}',
    'norms.embed.title' => '标准材料消耗定额',
    'norms.embed.add' => '添加定额',
    'norms.err.not_found' => '未找到定额 #{id}',
    'norms.err.proc_required' => '请选择项目商品',
    'norms.err.good_required' => '请选择材料',
    'norms.module.description' => '默认消耗量（base_good_defaults）；嵌入 catalog 商品编辑页。',
    'norms.module.summary' => '启用后可为商品设置默认材料定额。需要 catalog。stocks 余量逻辑可选使用。当 procedures/writeoffs 需要知道默认消耗量时很有用。',
    'norms.perm.delete' => '删除定额',
    'norms.module.offer' => '服务耗材定额',
    'norms.module.pitch' => '按服务定额自动核销物料',
];
