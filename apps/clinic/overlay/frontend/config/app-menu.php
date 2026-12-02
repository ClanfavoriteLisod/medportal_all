<?php

declare(strict_types=1);

/**
 * Меню frontend клиники поверх frontend/config/menu.php основы (формат — common\components\web\NavMenu):
 * мед.администратору «Главная» не нужна — его разделы из MedadminMenu (тот же список отдаёт API).
 */
$items = ['home' => ['visible' => !Yii::$app->user->can('accessMedadmin')]];
foreach (\common\components\menu\MedadminMenu::items() as $item) {
    $items[$item['key']] = ['label' => $item['label'], 'route' => $item['route']];
}

return ['main' => ['items' => $items]];
