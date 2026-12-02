<?php
// namespace frontend\modules\medadmin\views\patient

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var array<string,array{html:string,more:bool,next:int}> $feeds первые порции журналов: events и activity */
/** @var common\models\PortalActivity[] $activity последние действия пациента на портале */
/** @var array $activityNames подписи исследований и документов для журнала */
/** @var int $loginFailed24 неудачных попыток входа за сутки */
/** @var common\models\Patient $patient */
?>
    <div class="pv-pane d-none" id="pv-activity">
            <div class="row g-3">
                <div class="col-xl-6"><div class="card"><div class="card-body">
                    <h2 class="h6"><?= Yii::t('medadmin', 'Действия сотрудников') ?></h2>
                    <div class="pv-feed" data-pv-feed="events" data-next="<?= (int) $feeds['events']['next'] ?>" data-more="<?= $feeds['events']['more'] ? '1' : '0' ?>">
                        <table class="table table-sm align-middle mb-0">
                            <thead><tr><th><?= Yii::t('medadmin', 'Когда') ?></th><th><?= Yii::t('medadmin', 'Кто') ?></th><th><?= Yii::t('medadmin', 'Раздел') ?></th><th><?= Yii::t('medadmin', 'Событие') ?></th></tr></thead>
                            <tbody><?= $feeds['events']['html'] ?: '<tr><td colspan="4" class="text-muted">' . Yii::t('medadmin', 'Записей нет.') . '</td></tr>' ?></tbody>
                        </table>
                        <div class="pv-feed-more<?= $feeds['events']['more'] ? '' : ' d-none' ?>"><button type="button" class="btn btn-sm btn-outline-secondary" data-pv-feed-more><?= Yii::t('medadmin', 'Показать ещё') ?></button></div>
                    </div>
                </div></div></div>
                <div class="col-xl-6" data-pv-block="activity"><div class="card"><div class="card-body">
                    <h2 class="h6"><?= Yii::t('medadmin', 'Активность пациента на портале') ?> <a class="small fw-normal ms-2" href="<?= Html::encode(\yii\helpers\Url::to(['/medadmin/patient/activity', 'patient' => (int) $patient->id])) ?>"><?= Yii::t('medadmin', 'вся активность с фильтрами') ?></a></h2>
                    <div class="pv-feed" data-pv-feed="activity" data-next="<?= (int) $feeds['activity']['next'] ?>" data-more="<?= $feeds['activity']['more'] ? '1' : '0' ?>">
                        <table class="table table-sm align-middle mb-0">
                            <thead><tr><th><?= Yii::t('medadmin', 'Когда') ?></th><th><?= Yii::t('medadmin', 'Событие') ?></th><th>IP</th></tr></thead>
                            <tbody><?= $feeds['activity']['html'] ?: '<tr><td colspan="3" class="text-muted">' . Yii::t('medadmin', 'Записей нет.') . '</td></tr>' ?></tbody>
                        </table>
                        <div class="pv-feed-more<?= $feeds['activity']['more'] ? '' : ' d-none' ?>"><button type="button" class="btn btn-sm btn-outline-secondary" data-pv-feed-more><?= Yii::t('medadmin', 'Показать ещё') ?></button></div>
                    </div>
                </div></div></div>
            </div>
    </div>
