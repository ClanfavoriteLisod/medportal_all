<?php
// namespace frontend\views\patient

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var array{archive:array,doc:array} $avail наличие файлов в текущем хранилище: id => [ok|missing|unknown, ошибка] */
/** @var array<string,string> $delivery study_iuid => queued|sent|dead|old (последняя команда исследования порталу) */
/** @var array $docs документы пациента (PatientController::documentList) */
/** @var array $events история действий: ['cabinet'|'study'|'upload'|'doc' => ...] (PatientEvent::forPatient) */
/** @var array{configured:bool,ids:string[],studies:array,error:?string} $pacs */
/** @var common\models\Patient $patient */
/** @var array<string,string> $studyLabels study_iuid => подпись исследования («тип · дата») */
/** @var frontend\components\PatientViewHelper $ui общие куски разметки (диалоги, формы) */
?>
    <div class="pv-pane d-none" id="pv-studies">
    <div class="card ma-intro mb-3"><div class="card-body">
        <h2 class="h6"><?= Yii::t('medadmin', 'Исследования в PACS') ?></h2>
        <div class="form-text mb-1"><?= Yii::t('medadmin', 'Пациент в кабинете видит только подтверждённые исследования (исследование целиком).') ?></div>
        <div class="form-text mb-2"><?= Yii::t('medadmin', 'Поиск по началу MOID:') ?> <?= Html::encode(implode(', ', array_map(static fn ($i) => $i . '…', $pacs['ids'])) ?: '—') ?> (12345, 12345-P, 12345a …)</div>
        </div></div>
        <?php if (!$pacs['configured']): ?>
            <div class="card"><div class="card-body text-muted"><?= Yii::t('medadmin', 'Подключение к PACS не настроено (backend → Интеграции → PACS).') ?></div></div>
        <?php elseif ($pacs['error'] !== null): ?>
            <div class="card"><div class="card-body text-danger"><?= Html::encode(\common\components\i18n\Tr::out($pacs['error'])) ?></div></div>
        <?php elseif ($pacs['studies'] === []): ?>
            <div class="card"><div class="card-body text-muted"><?= Yii::t('medadmin', 'Исследований не найдено.') ?></div></div>
        <?php else: ?>
            <?php foreach ($pacs['warnings'] ?? [] as $w): ?><div class="alert alert-warning py-2"><?= Html::encode($w) ?></div><?php endforeach; ?>
            <?php
            $mods = [];
            foreach ($pacs['studies'] as $st0) { foreach (explode('\\', (string) ($st0['mods_in_study'] ?? '')) as $m0) { if (trim($m0) !== '') { $mods[trim($m0)] = true; } } }
            ksort($mods);
            ?>
            <?php if (count($pacs['studies']) > 1): ?>
            <div class="card mb-3" data-pv-keep data-pv-flt data-tpl="<?= Html::encode(Yii::t('medadmin', 'Показано {n} из {total}')) ?>"><div class="card-body"><div class="row g-3 align-items-end">
    <div class="col-12"><span class="pv-cap mb-0"><?= Yii::t('medadmin', 'Фильтр списка исследований') ?></span></div>
                <div class="col-xl-4 col-lg-6"><label class="form-label small mb-1"><?= Yii::t('medadmin', 'Дата исследования') ?></label>
                    <div class="input-group"><span class="input-group-text"><?= Yii::t('medadmin', 'с') ?></span><input type="date" class="form-control" data-f="sf"><span class="input-group-text"><?= Yii::t('medadmin', 'по') ?></span><input type="date" class="form-control" data-f="st"></div></div>
                <div class="col-xl-4 col-lg-6"><label class="form-label small mb-1"><?= Yii::t('medadmin', 'Добавлено в PACS') ?></label>
                    <div class="input-group"><span class="input-group-text"><?= Yii::t('medadmin', 'с') ?></span><input type="date" class="form-control" data-f="af"><span class="input-group-text"><?= Yii::t('medadmin', 'по') ?></span><input type="date" class="form-control" data-f="at"></div></div>
                <div class="col-lg-2 col-md-6"><label class="form-label small mb-1"><?= Yii::t('medadmin', 'Модальность') ?></label>
                    <select class="form-select" data-f="mod"><option value=""><?= Yii::t('medadmin', 'Все') ?></option><?php foreach (array_keys($mods) as $m1): ?><option value="<?= Html::encode($m1) ?>"><?= Html::encode($m1) ?></option><?php endforeach; ?></select></div>
                <div class="col-xl-2 col-lg-6 d-flex align-items-center gap-2"><span class="small text-muted" data-flt-count></span><button type="button" class="btn btn-outline-secondary d-none" data-flt-reset><?= Yii::t('medadmin', 'Сбросить') ?></button></div>
            </div></div></div>
            <?php endif; ?>
            <?php if (\frontend\components\Cabinet::can('study-export/create')): ?>
            <div class="card mb-3" data-pv-keep><div class="card-body">
                <?= Html::beginForm(['/study-export/create', 'patient' => $patient->id], 'post', ['id' => 'pv-export-form', 'class' => 'row g-2 align-items-end']) ?>
                    <div class="col-12"><span class="pv-cap mb-0"><?= Yii::t('medadmin', 'Выгрузка для описания') ?></span>
                        <div class="form-text"><?= Yii::t('medadmin', 'Отметьте исследования галочками: они соберутся в один архив, получатель получит письмо со ссылкой.') ?></div></div>
                    <div class="col-lg-4"><label class="form-label small mb-1"><?= Yii::t('medadmin', 'Кому письмо') ?></label>
                        <?= Html::dropDownList('recipient', (int) Yii::$app->user->id, \common\components\export\StudyExportService::recipients((int) Yii::$app->user->id), ['class' => 'form-select']) ?></div>
                    <div class="col-lg-5"><label class="form-label small mb-1"><?= Yii::t('medadmin', 'Комментарий в письме') ?></label>
                        <input type="text" name="comment" maxlength="500" class="form-control"></div>
                    <div class="col-lg-3"><button type="submit" class="btn btn-primary w-100"><?= Yii::t('medadmin', 'Выгрузить для описания') ?></button></div>
                <?= Html::endForm() ?>
            </div></div>
            <?php endif; ?>
            <div class="ma-rows">
            <?php foreach ($pacs['studies'] as $st): ?>
<?= $this->render('_study', ['avail' => $avail, 'delivery' => $delivery, 'docs' => $docs, 'events' => $events, 'patient' => $patient, 'st' => $st, 'studyLabels' => $studyLabels, 'ui' => $ui]) ?>
            <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
