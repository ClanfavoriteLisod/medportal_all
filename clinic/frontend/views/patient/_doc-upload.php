<?php
// namespace frontend\views\patient

use Medportal\Documents\Actions;
use Medportal\Documents\View as DocView;
use yii\helpers\Html;

/** Форма «Загрузить документ» (вкладка «Документы» и колонка «Документы» исследования или видео — тогда документ сразу прикрепляется). */
/** @var common\models\Patient $patient */
/** @var string $target '' | study | video */
/** @var string $targetId */
?>
<?= Html::beginForm(['document/upload', 'patientId' => $patient->id], 'post', ['enctype' => 'multipart/form-data']) ?>
<?php if ($target !== ''): ?><?= Html::hiddenInput('target', $target) . Html::hiddenInput('target_id', $targetId) ?><?php endif; ?>
<?= $this->render('_doc-meta', ['d' => null, 'defaultType' => $target === 'study' && isset(DocView::types()['description']) ? 'description' : null]) ?>
<div class="mb-2"><label class="form-label small mb-0"><?= Html::encode(Yii::t('medadmin', 'Файлы (можно несколько; PDF, JPG, PNG, до {mb} МБ каждый)', ['mb' => (int) (Actions::maxBytes() / 1048576)])) ?></label>
    <?= Html::fileInput('files[]', null, ['class' => 'form-control form-control-sm', 'multiple' => true, 'required' => true, 'accept' => '.pdf,.jpg,.jpeg,.png']) ?></div>
<div class="form-check"><label><?= Html::checkbox('merge', false, ['class' => 'form-check-input', 'value' => 1]) ?> <span class="form-check-label"><?= Html::encode(Yii::t('medadmin', 'несколько фото — одним PDF')) ?></span></label></div>
<div class="form-check mb-3"><label><?= Html::hiddenInput('visible', 0) . Html::checkbox('visible', (bool) Yii::$app->settings->get('document.visible_on_upload'), ['class' => 'form-check-input', 'value' => 1, 'uncheck' => null]) ?> <span class="form-check-label"><?= Html::encode(Yii::t('medadmin', 'показать пациенту')) ?></span></label></div>
<div class="text-end"><?= Html::submitButton(Yii::t('medadmin', 'Загрузить'), ['class' => 'btn btn-primary btn-sm']) ?></div>
<?= Html::endForm() ?>
