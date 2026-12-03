<?php

declare(strict_types=1);

/**
 * Меню frontend клиники поверх frontend/config/menu.php основы (формат — common\components\web\NavMenu):
 * разделы кабинета или рабочего места из MedadminMenu (тот же список отдаёт API); «Главная» сотруднику с кабинетом не нужна;
 * доступно несколько кабинетов (мед.администраторы, рабочие места) — раздел «Рабочие места» для перехода между ними.
 */
use common\components\menu\MedadminMenu;

$mounts = MedadminMenu::mounts();
$items = ['home' => ['visible' => $mounts === []]];
foreach (MedadminMenu::items() as $item) {
    $items[$item['key']] = ['label' => $item['label'], 'route' => $item['route']];
}
$menu = ['main' => ['items' => $items]];
if (count($mounts) > 1) {
    $places = [];
    foreach ($mounts as $code => $title) {
        $places['wp-' . $code] = ['label' => $title, 'route' => $code . '/default/index'];
    }
    $menu['workplaces'] = ['title' => Yii::t('medadmin', 'Рабочие места'), 'order' => 20, 'items' => $places];
}

return $menu;
