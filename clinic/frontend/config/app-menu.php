<?php

declare(strict_types=1);

/**
 * Меню frontend клиники поверх frontend/config/menu.php основы (формат — common\components\web\NavMenu):
 * разделы кабинета сотрудника из MedadminMenu — одно меню для всех, пункты по правам; «Главная» сотруднику с кабинетом не нужна.
 * У «Файлы от пациентов» — счётчик ждущих решения, у «Проблемные карточки МИС» — на проверке.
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
if (isset($items['patient-import-issue'])) { // проблемные карточки МИС на проверке (spec/PATIENT-MERGE.md, 13.1)
    $review = Yii::$app->db->getTableSchema('{{%patient_import_issue}}') === null ? 0 : (new \common\components\mis\PatientImportIssueStore())->counts()['review'];
    if ($review > 0) {
        $items['patient-import-issue']['badge'] = [$review, 'warning'];
    }
}

return ['main' => ['items' => $items]];
