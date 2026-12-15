<?php
// namespace frontend\views\patient

/** Вкладка «От пациента» карточки пациента (PortalIntakeFileBlock). */
/** @var yii\web\View $this */
/** @var common\models\Patient $patient */
/** @var Medportal\PortalIntake\File\Models\IntakeFile[] $uploads */
/** @var array<string,string> $studyLabels исследования пациента (для «прикрепить» при принятии документа) */

$studyLabels ??= [];
?>
    <div class="pv-pane d-none" id="pv-portal-intake-file">
        <div class="card ma-intro mb-3"><div class="card-body">
            <h2 class="h6"><?= Yii::t('medadmin', 'Отправлено пациентом') ?></h2>
            <div class="form-text"><?= Yii::t('medadmin', 'Исследования (ZIP) и документы, которые пациент прислал через портал: проверка, пароль архива (если указан), решение. Общий список — «Файлы от пациентов».') ?></div>
        </div></div>
            <div data-pv-block="portal-intake-file"><?= $this->render('@frontend/views/portal-intake-file/_table', ['rows' => $uploads, 'names' => [], 'showPatient' => false, 'back' => (int) $patient->id, 'studyLabels' => $studyLabels]) ?></div>
    </div>
