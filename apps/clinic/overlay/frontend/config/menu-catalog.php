<?php

declare(strict_types=1);

/**
 * Все возможные пункты меню frontend клиники — для редактора меню (backend → Система → Меню; NavMenu::catalog).
 * Ключи те же, что в app-menu.php: разделы кабинета и рабочих мест (ModuleRegistry::sections('workplace')) и «Рабочие места»
 * (wp-<код>). Что из этого увидит сотрудник — решает app-menu.php (права, текущее рабочее место) и правки редактора.
 */
use common\modules\ModuleRegistry;

$items = ['home' => []];
foreach (ModuleRegistry::sections('workplace') as $key => $sec) {
    $items[$key] = ['label' => $sec['label'], 'route' => '<рабочее место>/' . $sec['route']];
}
$places = ['wp-medadmin' => ['label' => Yii::t('medadmin', 'Мед.администраторы'), 'route' => 'medadmin/default/index']];
if (ModuleRegistry::isEnabled('workplace')) {
    foreach (\common\models\Workplace::find()->orderBy(['title' => SORT_ASC])->all() as $w) {
        $places['wp-' . $w->code] = ['label' => (string) $w->title, 'route' => $w->code . '/default/index'];
    }
}

return [
    'main' => ['items' => $items],
    'workplaces' => ['title' => Yii::t('medadmin', 'Рабочие места'), 'order' => 20, 'items' => $places],
];
