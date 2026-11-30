<?php
// namespace frontend\modules\medadmin\views\download

use yii\bootstrap5\LinkPager;
use yii\helpers\Html;
use common\models\PacsDownloadJob;
use common\models\StudyArchive;

/** @var yii\web\View $this */
/** @var yii\data\ActiveDataProvider $provider */
/** @var string $status */
/** @var array<int,string> $names */
/** @var array<int,common\models\StudyArchive> $archives */

$this->title = Yii::t('medadmin', 'Загрузки из PACS');
$this->params['breadcrumbs'][] = $this->title;
$labels = PacsDownloadJob::statusLabels();
$class = ['queued' => 'info', 'running' => 'primary', 'downloaded' => 'warning', 'compressing' => 'primary', 'compressed' => 'warning', 'preparing' => 'primary', 'done' => 'success', 'error' => 'danger', 'cancelled' => 'secondary'];
?>
<div class="medadmin-download-index ma-page">
    <div class="card ma-head mb-3"><div class="card-body">
    <h1><?= Html::encode($this->title) ?></h1>
    <p class="text-muted"><?= Yii::t('medadmin', 'Очередь загрузки подтверждённых исследований. При ошибке или расхождении количества файлов задание помечается ошибкой: причина указана в строке задания; задание можно повторить.') ?></p>

    <div class="ma-pills">
        <?= Html::a(Yii::t('medadmin', 'Все'), ['index'], ['class' => 'btn btn-sm ' . ($status === '' ? 'btn-primary' : 'btn-outline-secondary')]) ?>
        <?php foreach ($labels as $code => $label): ?>
            <?= Html::a(Html::encode($label), ['index', 'status' => $code], ['class' => 'btn btn-sm ' . ($status === $code ? 'btn-primary' : 'btn-outline-secondary')]) ?>
        <?php endforeach; ?>
    </div>

    </div></div>

    <?php /* success уже показывает общий макет; здесь только danger, которого в макете нет */ ?>
    <?php if (Yii::$app->session->hasFlash('danger')): ?>
        <div class="alert alert-danger ma-flash" role="alert"><?= Html::encode(Yii::$app->session->getFlash('danger')) ?></div>
    <?php endif; ?>

    <?= $this->render('_table', ['jobs' => $provider->getModels(), 'names' => $names, 'archives' => $archives, 'showPatient' => true, 'back' => null]) ?>
    <div class="mt-3"><?= LinkPager::widget(['pagination' => $provider->pagination]) ?></div>
</div>
