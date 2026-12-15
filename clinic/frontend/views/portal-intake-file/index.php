<?php
// namespace frontend\views\portal-intake-file

use common\components\upload\UploadRules;
use common\components\upload\UploadStatus;
use yii\bootstrap5\LinkPager;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var yii\data\ActiveDataProvider $provider */
/** @var string $filter */
/** @var array<int,string> $names */
/** @var array<string,int> $counts */
/** @var bool $enabled */
/** @var list<string> $problems почему пациент может не видеть «Отправить своё» (\Medportal\PortalIntake\File\Fetch::problems) */

$this->title = Yii::t('medadmin', 'Файлы от пациентов');
$this->params['breadcrumbs'][] = $this->title;
$filters = ['open' => Yii::t('medadmin', 'Открытые'), 'review' => Yii::t('medadmin', 'Ожидают решения'), 'accepted' => Yii::t('medadmin', 'Принятые (перенести)'), 'closed' => Yii::t('medadmin', 'Рассмотренные')];
?>
<div class="medadmin-upload-index ma-page">
    <div class="card ma-head mb-3"><div class="card-body">
    <h1><?= Html::encode($this->title) ?></h1>
    <p class="text-muted"><?= Yii::t('medadmin', 'Исследования (ZIP) и документы, которые пациенты прислали через портал. Файлы проверяет воркер {worker}: структура архива и защита от zip-бомб, DICOM-заголовки, поиск дубликатов в PACS и среди присланного ранее.', ['worker' => '<code>portal-intake</code>']) ?>
        <?= Yii::t('medadmin', 'Принятый документ сразу становится документом пациента (вкладка «Документы», пометка «прислал пациент»).') ?> <?= Yii::t('medadmin', 'Принятое исследование в PACS автоматически не попадает: скачайте архив, выгрузите его в PACS и нажмите «Перенесено».') ?></p>
    <div class="ma-pills">
        <?php foreach ($filters as $code => $label): ?>
            <?= Html::a(Html::encode($label) . ' <span class="badge text-bg-light">' . (int) ($counts[$code] ?? 0) . '</span>', ['index', 'filter' => $code], ['class' => 'btn btn-sm ' . ($filter === $code ? 'btn-primary' : 'btn-outline-secondary')]) ?>
        <?php endforeach; ?>
    </div>

    </div></div>

    <?php if (!$enabled): ?><div class="alert alert-warning"><?= Yii::t('medadmin', 'Приём от пациентов отключён (настройка {key}, backend → Настройки системы). Уже присланное можно рассмотреть.', ['key' => '<code>portal_intake.file.enabled</code>']) ?></div><?php endif; ?>

    <?php if (!empty($problems)): ?><div class="alert alert-warning"><?php foreach ($problems as $pr): ?><div><?= Html::encode($pr) ?></div><?php endforeach; ?></div><?php endif; ?>

    <?php /* success уже показывает общий макет; здесь только danger, которого в макете нет */ ?>
    <?php if (Yii::$app->session->hasFlash('danger')): ?>
        <div class="alert alert-danger ma-flash" role="alert"><?= Html::encode(Yii::$app->session->getFlash('danger')) ?></div>
    <?php endif; ?>

    <?= $this->render('_table', ['rows' => $provider->getModels(), 'names' => $names, 'showPatient' => true, 'back' => null]) ?>
    <div class="mt-3"><?= LinkPager::widget(['pagination' => $provider->pagination]) ?></div>
</div>
