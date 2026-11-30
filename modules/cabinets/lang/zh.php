<?php
declare(strict_types=1);

return [
    'cabinets.module.name' => '房间',
    'cabinets.menu.group' => '字典',
    'cabinets.menu.list' => '房间',
    'cabinets.perm.view' => '房间（查看）',
    'cabinets.perm.edit' => '房间（编辑）',
    'cabinets.search_placeholder' => '搜索：名称、说明、id',
    'cabinets.empty' => '未找到房间',
    'cabinets.col.name' => '名称',
    'cabinets.col.descr' => '说明',
    'cabinets.col.limit_min' => '下限',
    'cabinets.col.limit_max' => '上限',
    'cabinets.edit.title_new' => '新建房间',
    'cabinets.edit.title' => '房间：{name}',
    'cabinets.edit.heading_new' => '新建房间',
    'cabinets.edit.sec_main' => '基本信息',
    'cabinets.err.not_found' => '未找到房间 #{id}',
    'cabinets.err.name_required' => '必须填写名称',
    'cabinets.err.name_too_long' => '名称过长',
    'cabinets.err.limits' => '下限不能大于上限',
    'cabinets.user_edit.cabinets' => '房间',
    'cabinets.user_edit.no_cabinets' => '房间列表为空。',
    'cabinets.module.description' => '房间字典（base_cabinets），供库存和员工 skin 使用。',
    'cabinets.module.summary' => '当仓库或日历需要分配房间时启用。stocks、calendar、workweeks 可选使用。未启用时，部分 ID_CABINET 字段会回退为默认值。',
    'cabinets.perm.delete' => '删除房间',
];
