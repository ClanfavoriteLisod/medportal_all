<?php
// namespace frontend\modules\medadmin\views\patient

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var array{archive:array,doc:array} $avail наличие файлов в текущем хранилище: id => [ok|missing|unknown, ошибка] */
/** @var array $docs документы пациента (PatientController::documentList) */
/** @var array $events история действий: ['cabinet'|'study'|'upload'|'doc' => ...] (PatientEvent::forPatient) */
/** @var common\models\Patient $patient */
/** @var array<string,string> $studyLabels study_iuid => подпись исследования («тип · дата») */
/** @var frontend\modules\medadmin\components\PatientViewHelper $ui общие куски разметки (диалоги, формы) */
?>
    <div class="pv-pane d-none" id="pv-docs">
    <div class="card mb-3" id="documents"><div class="card-body">
        <h2 class="h6 mb-1"><?= Yii::t('medadmin', 'Добавить документ') ?></h2>
        <div class="form-text mb-2"><?= Yii::t('medadmin', 'Выписки, назначения, заключения. Файл хранится на сервере клиники, копия для пациента — в облаке на срок хранения. Документ можно прикрепить к исследованию (кнопка «К исследованию» в строке документа).') ?></div>
        <?php if (\frontend\modules\medadmin\Module::can('document/upload')): ?>
        <?= Html::beginForm(['document/upload', 'patientId' => $patient->id], 'post', ['enctype' => 'multipart/form-data', 'class' => 'row g-2 align-items-end']) ?>
            <div class="col-md-3"><label class="form-label"><?= Yii::t('medadmin', 'Файлы (PDF, JPG, PNG)') ?></label><?= Html::fileInput('file[]', null, ['multiple' => true, 'class' => 'form-control', 'accept' => '.pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png', 'required' => true]) ?></div>
            <div class="col-md-2"><label class="form-label"><?= Yii::t('medadmin', 'Тип') ?></label><?= Html::dropDownList('doc_type', 'other', \common\models\PatientDocument::typeLabels(), ['class' => 'form-select']) ?></div>
            <div class="col-md-2"><label class="form-label"><?= Yii::t('medadmin', 'Дата документа') ?></label><?= Html::input('date', 'doc_date', date('Y-m-d'), ['class' => 'form-control', 'required' => true]) ?></div>
            <div class="col-md-3"><label class="form-label"><?= Yii::t('medadmin', 'Комментарий') ?></label><?= Html::textInput('comment', '', ['class' => 'form-control', 'maxlength' => 300]) ?></div>
            <div class="col-md-2">
                <div class="form-check"><input type="checkbox" class="form-check-input" id="doc-merge" name="merge" value="1"><label class="form-check-label" for="doc-merge"><?= Yii::t('medadmin', 'фото — одним PDF') ?></label></div>
                <?= Html::submitButton(Yii::t('medadmin', 'Добавить'), ['class' => 'btn btn-primary btn-sm w-100 mt-1']) ?>
            </div>
        <?= Html::endForm() ?>
        <?php endif; ?>
        <?php if (\common\modules\ModuleRegistry::isEnabled('mis') && \frontend\modules\medadmin\Module::can('mis-doc/list') && class_exists(\common\components\mis\MisDocuments::class)): ?>
            <div class="mt-2">
                <button type="button" class="btn btn-outline-primary btn-sm" data-mis-docs="<?= Html::encode(\yii\helpers\Url::to(['mis-doc/list', 'patientId' => $patient->id])) ?>"><?= Yii::t('medadmin', 'Документы из МИС') ?></button>
                <dialog class="pv-dialog" id="mis-docs-dialog"><div class="pv-dialog-head"><h3 class="h6 mb-0"><?= Yii::t('medadmin', 'Документы из МИС') ?></h3>
                    <button type="button" class="btn-close" data-pv-close aria-label="<?= Html::encode(Yii::t('medadmin', 'Закрыть')) ?>"></button></div>
                    <div class="pv-dialog-form" id="mis-docs-body"></div></dialog>
            </div>
            <?php $this->registerJs(<<<'JS'
document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-mis-docs]');
    if (!b) { return; }
    var dlg = document.getElementById('mis-docs-dialog'), body = document.getElementById('mis-docs-body');
    body.innerHTML = '<div class="text-muted small">…</div>';
    if (dlg.showModal) { dlg.showModal(); } else { dlg.setAttribute('open', ''); }
    fetch(b.getAttribute('data-mis-docs'), {credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}})
        .then(function (r) { return r.text().then(function (t) { return {ok: r.ok, t: t}; }); })
        .then(function (x) {
            body.innerHTML = x.ok ? x.t : '<div class="alert alert-danger small">' + x.t.replace(/<[^>]+>/g, ' ').slice(0, 300) + '</div>';
            // innerHTML скрипты не запускает — фильтр списка подключаем заново
            body.querySelectorAll('script').forEach(function (old) { var n = document.createElement('script'); n.text = old.text; old.replaceWith(n); });
        })
        .catch(function (err) { body.textContent = String(err); });
});
JS); ?>
        <?php endif; ?>
    </div></div>

    <?php if ($docs['total'] > 0): ?>
        <div class="card mb-3"><div class="card-body">
            <?= Html::beginForm(['view', 'id' => $patient->id, '#' => 'documents'], 'get', ['class' => 'row g-2 align-items-end']) ?>
            <?= Html::hiddenInput('id', $patient->id) ?>
            <div class="col-12"><span class="pv-cap mb-0"><?= Yii::t('medadmin', 'Фильтр списка документов') ?></span></div>
            <div class="col-auto"><label class="form-label small mb-0"><?= Yii::t('medadmin', 'Тип') ?></label><?= Html::dropDownList('dtype', $docs['filter']['dtype'], \common\models\PatientDocument::typeLabels(), ['class' => 'form-select form-select-sm', 'prompt' => Yii::t('medadmin', 'Все типы')]) ?></div>
            <div class="col-auto"><label class="form-label small mb-0"><?= Yii::t('medadmin', 'Статус') ?></label><?= Html::dropDownList('dstatus', $docs['filter']['dstatus'], ['published' => Yii::t('medadmin', 'опубликовано'), 'sending' => Yii::t('medadmin', 'передаётся'), 'not_published' => Yii::t('medadmin', 'не опубликовано'), 'hidden' => Yii::t('medadmin', 'скрыто'), 'expired' => Yii::t('medadmin', 'срок истёк'), 'error' => Yii::t('medadmin', 'ошибка')], ['class' => 'form-select form-select-sm', 'prompt' => Yii::t('medadmin', 'Все статусы')]) ?></div>
            <div class="col-auto"><label class="form-label small mb-0"><?= Yii::t('medadmin', 'Дата документа от') ?></label><?= Html::input('date', 'dfrom', $docs['filter']['dfrom'], ['class' => 'form-control form-control-sm']) ?></div>
            <div class="col-auto"><label class="form-label small mb-0"><?= Yii::t('medadmin', 'до') ?></label><?= Html::input('date', 'dto', $docs['filter']['dto'], ['class' => 'form-control form-control-sm']) ?></div>
            <div class="col-auto"><?= Html::submitButton(Yii::t('medadmin', 'Применить'), ['class' => 'btn btn-outline-secondary btn-sm']) ?> <?= Html::a(Yii::t('medadmin', 'Сбросить'), ['view', 'id' => $patient->id, '#' => 'documents'], ['class' => 'btn btn-link btn-sm']) ?></div>
            <?= Html::endForm() ?>
        </div></div>
    <?php endif; ?>

        <?php if ($docs['items'] === []): ?>
            <div class="card"><div class="card-body text-muted"><?= $docs['total'] > 0 ? Yii::t('medadmin', 'По фильтру ничего не найдено.') : Yii::t('medadmin', 'Документов пока нет.') ?></div></div>
        <?php else: ?>
            <div class="ma-rows">
                <?php foreach ($docs['items'] as $d): ?>
<?= $this->render('_document', ['avail' => $avail, 'd' => $d, 'docs' => $docs, 'events' => $events, 'patient' => $patient, 'studyLabels' => $studyLabels, 'ui' => $ui]) ?>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

    </div>
