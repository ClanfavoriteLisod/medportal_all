<?php
// namespace frontend\modules\medadmin\views\patient

/** Вкладка «Загрузки из PACS» карточки пациента (DownloadsBlock). */
/** @var yii\web\View $this */
/** @var common\models\Patient $patient */
/** @var common\models\PacsDownloadJob[] $jobs */
/** @var array<int,common\models\StudyArchive> $jobArchives */
/** @var array<string,string> $studyLabels */
?>
    <div class="pv-pane d-none" id="pv-downloads">
        <div class="card ma-intro mb-3"><div class="card-body">
            <h2 class="h6"><?= Yii::t('medadmin', 'Загрузки из') ?> PACS</h2>
            <div class="form-text"><?= Yii::t('medadmin', 'Задания загрузки подтверждённых исследований этого пациента: ход, архив, пароль, выгрузка в хранилище. Общая очередь — «Загрузки».') ?></div>
        </div></div>
            <div data-pv-block="downloads"><?= $this->render('@frontend/modules/medadmin/views/download/_table', ['jobs' => $jobs, 'names' => [], 'archives' => $jobArchives, 'labels' => $studyLabels, 'showPatient' => false, 'back' => (int) $patient->id]) ?></div>
    </div>
