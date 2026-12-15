<?php

declare(strict_types=1);

/**
 * Меню frontend клиники поверх frontend/config/menu.php основы (формат — common\components\web\NavMenu):
 * разделы кабинета сотрудника из MedadminMenu — одно меню для всех, пункты по правам; «Главная» сотруднику с кабинетом не нужна.
 * У «Файлы от пациентов» — счётчик ждущих решения.
 */
use common\components\menu\MedadminMenu;

$sections = MedadminMenu::items();
$items = ['home' => ['visible' => $sections === []]];
foreach ($sections as $item) {
    $items[$item['key']] = ['label' => $item['label'], 'route' => $item['route']];
}
if (isset($items['portal-intake-file'])) { // ждут решения; дольше portal_intake.file.remind_days — жёлтым (напоминание, spec/PORTAL-INTAKE.md, раздел 7)
    $waiting = \Medportal\PortalIntake\File\Retention::waiting();
    if ($waiting > 0) {
        $items['portal-intake-file']['badge'] = [$waiting, \Medportal\PortalIntake\File\Retention::overdue() > 0 ? 'warning' : 'secondary'];
    }
}

return ['main' => ['items' => $items]];
