<?php
// namespace backend\views\misdoc

use common\models\PatientDocument;
use yii\bootstrap5\ActiveForm;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var common\models\Branch $branch */
/** @var int $id */
/** @var array $tpl */
/** @var common\models\MisdocTemplate $model */
/** @var array $parts */
/** @var array<string,string> $kinds */
/** @var common\components\misdoc\DocLayout|null $layout */

$this->title = 'Шаблон МИС: ' . $tpl['name'];
$this->params['breadcrumbs'][] = ['label' => 'Документы из МИС', 'url' => ['index', 'branch' => $branch->id]];
$this->params['breadcrumbs'][] = $tpl['name'];
$opt = static fn (array $list) => array_map(static fn ($n) => $n, $list);
?>
<div class="misdoc-template">
    <h1 class="h3"><?= Html::encode($tpl['name']) ?> <span class="text-muted small">№ <?= (int) $id ?> · <?= Html::encode($kinds[$tpl['kind']] ?? $tpl['kind']) ?> · <?= Html::encode($branch->name) ?></span></h1>
    <div class="card mb-3"><div class="card-body small">
        <b>Как в МИС (письмо пациенту):</b> <?= $layout !== null ? Html::encode($layout->summary($parts)) : 'нет версии шаблона' ?>
        <?php if ($layout !== null): ?>
            <br>Страница: <?= Html::encode($layout->paper . ', ' . ($layout->orientation === 'landscape' ? 'альбомная' : 'книжная')) ?>, поля <?= Html::encode(implode('/', $layout->margins)) ?> мм,
            ширина вёрстки <?= (int) $layout->width ?> px<?= $layout->leftHeader !== '' ? ', левый верхний колонтитул «' . Html::encode($layout->leftHeader) . '»' : '' ?><?= $layout->leftFooter !== '' ? ', левый нижний «' . Html::encode($layout->leftFooter) . '»' : '' ?>,
            «Відправляти при затвердженні»: <?= $layout->sendAfterApproved === null ? 'не задано' : ($layout->sendAfterApproved ? 'да' : 'нет') ?>.
        <?php endif; ?>
        <div class="mt-1"><?= Html::a('Просмотр (PDF последнего документа)', ['preview', 'branch' => $branch->id, 'id' => $id], ['target' => '_blank', 'rel' => 'noopener']) ?></div>
    </div></div>

    <?php $form = ActiveForm::begin(); ?>
    <div class="row g-3">
        <div class="col-md-4"><?= $form->field($model, 'doc_type')->dropDownList(PatientDocument::typeLabels(), ['prompt' => '— «Другое» —']) ?></div>
        <div class="col-md-4"><?= $form->field($model, 'header_mode')->dropDownList(['mis' => 'как в МИС', 'none' => 'без шапки', 'part' => 'шапка МИС…']) ?></div>
        <div class="col-md-4"><?= $form->field($model, 'header_id')->dropDownList($opt($parts['header']), ['prompt' => '—']) ?></div>
        <div class="col-md-4"></div>
        <div class="col-md-4"><?= $form->field($model, 'footer_mode')->dropDownList(['mis' => 'как в МИС', 'none' => 'без подвала', 'part' => 'подвал МИС…']) ?></div>
        <div class="col-md-4"><?= $form->field($model, 'footer_id')->dropDownList($opt($parts['footer']), ['prompt' => '—']) ?></div>
        <div class="col-md-4"><?= $form->field($model, 'page_numbers')->dropDownList(['mis' => 'как в МИС', 'on' => 'ставить', 'off' => 'не ставить']) ?></div>
        <div class="col-md-4"><?= $form->field($model, 'first_page')->dropDownList(['mis' => 'как в МИС', 'on' => 'ставить', 'off' => 'не ставить']) ?></div>
    </div>
    <p class="small text-muted">Колонтитулы всегда берутся из МИС (у нас не хранятся): поменяли в МИС — документы собираются уже с новым. Всё «как в МИС» — переопределений нет.</p>
    <?= Html::submitButton('Сохранить', ['class' => 'btn btn-primary']) ?>
    <?= Html::a('Назад', ['index', 'branch' => $branch->id], ['class' => 'btn btn-outline-secondary']) ?>
    <?php ActiveForm::end(); ?>
</div>
