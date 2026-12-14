<?php

declare(strict_types=1);

/**
 * Меню frontend клиники поверх frontend/config/menu.php основы (формат — common\components\web\NavMenu):
 * разделы кабинета сотрудника из MedadminMenu — одно меню для всех, пункты по правам; «Главная» сотруднику с кабинетом не нужна.
 */
use common\components\menu\MedadminMenu;

$sections = MedadminMenu::items();
$items = ['home' => ['visible' => $sections === []]];
foreach ($sections as $item) {
    $items[$item['key']] = ['label' => $item['label'], 'route' => $item['route']];
}

return ['main' => ['items' => $items]];
