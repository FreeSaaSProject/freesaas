<?php
declare(strict_types=1);

return [
    'norms.module.name' => 'Нормы расхода',
    'norms.menu.list' => 'Штатные потребления',
    'norms.perm.view' => 'Нормы (просмотр)',
    'norms.perm.edit' => 'Нормы (редактирование)',
    'norms.list.empty' => 'Норм не найдено',
    'norms.col.proc' => 'Процедура',
    'norms.col.good' => 'Материал',
    'norms.col.qtyu' => 'Кол-во (legacy)',
    'norms.col.qtyu2' => 'Кол-во расходных ед.',
    'norms.edit.title_new' => 'Новая норма',
    'norms.edit.title' => 'Норма #{id}',
    'norms.embed.title' => 'Штатные потребления материалов',
    'norms.embed.add' => 'Добавить норму',
    'norms.err.not_found' => 'Норма #{id} не найдена',
    'norms.err.proc_required' => 'Выберите процедуру',
    'norms.err.good_required' => 'Выберите материал',
    'norms.module.description' => 'Нормы расхода по умолчанию (base_good_defaults); встраивается в редактирование товара.',
    'norms.module.summary' => 'Включайте для норм расхода на товарах. Требует catalog. Мягко — логика остатков stocks. Полезно, когда списаниям/процедурам нужны дефолтные нормы.',
    'norms.perm.delete' => 'Удаление норм',
    'norms.module.offer' => 'Нормы расхода на услугу',
    'norms.module.pitch' => 'Материалы списываются сами по нормам услуги',
];
