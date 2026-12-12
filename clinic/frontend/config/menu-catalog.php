<?php

declare(strict_types=1);

/**
 * Все возможные пункты меню frontend клиники — для редактора меню (backend → Система → Меню; NavMenu::catalog).
 * Ключи те же, что в app-menu.php: разделы кабинета сотрудника (ModuleRegistry::sections('workplace')). Что увидит сотрудник — решают права.
 */
use common\modules\ModuleRegistry;

$items = ['home' => []];
foreach (ModuleRegistry::sections('workplace') as $key => $sec) {
    $items[$key] = ['label' => $sec['label'], 'route' => 'medadmin/' . $sec['route']];
}

return ['main' => ['items' => $items]];
