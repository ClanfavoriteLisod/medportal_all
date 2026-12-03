<?php
// namespace frontend\modules\medadmin\views\patient

/** Вкладка «От пациента» карточки пациента (UploadsBlock). */
/** @var yii\web\View $this */
/** @var common\models\Patient $patient */
/** @var common\models\PatientUpload[] $uploads */
?>
    <div class="pv-pane d-none" id="pv-uploads">
        <div class="card ma-intro mb-3"><div class="card-body">
            <h2 class="h6"><?= Yii::t('medadmin', 'Отправлено пациентом') ?></h2>
            <div class="form-text"><?= Yii::t('medadmin', 'Исследования (ZIP) и документы, которые пациент прислал через портал: проверка, пароль архива (если указан), решение. Общий список — «От пациентов».') ?></div>
        </div></div>
            <div data-pv-block="uploads"><?= $this->render('@frontend/modules/medadmin/views/upload/_table', ['rows' => $uploads, 'names' => [], 'showPatient' => false, 'back' => (int) $patient->id]) ?></div>
    </div>
