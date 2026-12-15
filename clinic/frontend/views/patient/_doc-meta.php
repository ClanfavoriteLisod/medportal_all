<?php
// namespace frontend\views\patient

use Medportal\Documents\View as DocView;
use yii\helpers\Html;

/** Поля документа: тип, дата, название, комментарий (загрузка и «Изменить»). */
/** @var Medportal\Documents\Models\Document|null $d */
/** @var string|null $defaultType тип по умолчанию для нового документа */
?>
<div class="row g-2 mb-2">
    <div class="col-6"><label class="form-label small mb-0"><?= Html::encode(Yii::t('medadmin', 'Тип')) ?></label>
        <?= Html::dropDownList('type', $d?->type ?? ($defaultType ?? null), DocView::types(), ['class' => 'form-select form-select-sm', 'required' => true, 'prompt' => $d === null && ($defaultType ?? null) === null ? '' : null]) ?></div>
    <div class="col-6"><label class="form-label small mb-0"><?= Html::encode(Yii::t('medadmin', 'Дата документа')) ?></label>
        <?= Html::input('date', 'doc_date', $d !== null ? substr((string) $d->doc_date, 0, 10) : date('Y-m-d'), ['class' => 'form-control form-control-sm', 'required' => true]) ?></div>
</div>
<div class="mb-2"><label class="form-label small mb-0"><?= Html::encode(Yii::t('medadmin', 'Название (необязательно)')) ?></label>
    <?= Html::textInput('title', $d?->title, ['class' => 'form-control form-control-sm', 'maxlength' => 255]) ?></div>
<div class="mb-2"><label class="form-label small mb-0"><?= Html::encode(Yii::t('medadmin', 'Комментарий')) ?></label>
    <?= Html::textarea('comment', $d?->comment, ['class' => 'form-control form-control-sm', 'rows' => 2, 'maxlength' => 1000]) ?></div>
