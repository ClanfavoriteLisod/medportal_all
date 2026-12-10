<?php
// namespace frontend\modules\medadmin\views\video

use common\components\video\VideoActions;
use common\models\VideoRecord;
use yii\bootstrap5\LinkPager;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var yii\data\ActiveDataProvider $provider */
/** @var string $status фильтр: '' — все, work — в работе, иначе статус */
/** @var bool $own только записи этого рабочего места */

$this->title = Yii::t('medadmin', 'Записи');
$this->params['breadcrumbs'][] = $this->title;
$fmt = Yii::$app->formatter;
$w = \frontend\modules\medadmin\Module::current()?->workplaceModel();
$canPublish = \frontend\modules\medadmin\Module::can('video/publish');
$userId = (int) Yii::$app->user->id;
$filters = ['' => Yii::t('medadmin', 'Все'), 'work' => Yii::t('medadmin', 'В работе'), VideoRecord::REVIEW => Yii::t('medadmin', 'на проверке'), VideoRecord::PUBLISHED => Yii::t('medadmin', 'опубликовано'), VideoRecord::FAILED => Yii::t('medadmin', 'ошибка')];
?>
<div class="medadmin-video-index ma-page">
    <div class="card ma-head mb-3"><div class="card-body">
        <h1><?= Html::encode($this->title) ?></h1>
        <p class="text-muted mb-2"><?= $own ? Yii::t('medadmin', 'Видео процедур, привязанные на этом рабочем месте, новые сверху. Добавить видео — в карточке пациента, вкладка «Видео».') : Yii::t('medadmin', 'Все видео процедур, новые сверху. Добавить видео — в карточке пациента, вкладка «Видео».') ?></p>
        <div class="ma-pills">
            <?php foreach ($filters as $code => $label): ?>
                <?= Html::a(Html::encode($label), ['index', 'status' => $code], ['class' => 'btn btn-sm ' . ($status === (string) $code ? 'btn-primary' : 'btn-outline-secondary')]) ?>
            <?php endforeach; ?>
        </div>
    </div></div>

    <?php if (Yii::$app->session->hasFlash('danger')): ?>
        <div class="alert alert-danger ma-flash" role="alert"><?= Html::encode(Yii::$app->session->getFlash('danger')) ?></div>
    <?php endif; ?>

    <div class="card"><div class="card-body">
    <?php if ($provider->getTotalCount() === 0): ?>
        <p class="text-muted mb-0"><?= Yii::t('medadmin', 'Записей нет.') ?></p>
    <?php else: ?>
        <div class="table-responsive"><table class="table table-sm align-middle">
            <thead><tr>
                <th><?= Yii::t('medadmin', 'Дата записи') ?></th><th><?= Yii::t('medadmin', 'Пациент') ?></th><th><?= Yii::t('medadmin', 'Название') ?></th>
                <th><?= Yii::t('medadmin', 'Статус') ?></th><th><?= Yii::t('medadmin', 'Врач') ?></th><?= $own ? '' : '<th>' . Yii::t('medadmin', 'Рабочее место') . '</th>' ?><th><?= Yii::t('medadmin', 'Привязано') ?></th><th></th>
            </tr></thead>
            <tbody>
            <?php foreach ($provider->getModels() as $r): /** @var VideoRecord $r */ ?>
                <tr>
                    <td class="text-nowrap"><?= $r->recorded_at ? $fmt->asDatetime($r->recorded_at, 'php:d.m.Y H:i') : '—' ?></td>
                    <td><?= Html::a(Html::encode(VideoActions::patientName($r->patient)), ['patient/view', 'id' => $r->patient_id, '#' => 'videos']) ?></td>
                    <td><?= Html::encode($r->title) ?></td>
                    <td><span class="badge text-bg-<?= $r->statusTone() ?>"><?= Html::encode($r->statusLabel()) ?><?= $r->progress !== null && in_array($r->status, VideoRecord::ACTIVE, true) ? ' ' . (int) $r->progress . '%' : '' ?></span><?php if ($r->status === VideoRecord::FAILED && (string) $r->error !== ''): ?><div class="small text-danger"><?= Html::encode(\common\components\i18n\Tr::out((string) $r->error)) ?></div><?php endif; ?></td>
                    <td class="small"><?= Html::encode($r->doctor?->getDisplayName() ?? '—') ?></td>
                    <?= $own ? '' : '<td class="small">' . Html::encode($r->workplace?->title ?? Yii::t('medadmin', 'Мед.администраторы')) . '</td>' ?>
                    <td class="small text-nowrap"><?= $fmt->asDatetime($r->created_at, 'php:d.m.Y H:i') ?></td>
                    <td class="text-end text-nowrap">
                        <?php if ($r->storage_key !== null): ?><?= Html::a(VideoActions::staffPlayer() ? Yii::t('medadmin', 'Смотреть') : Yii::t('medadmin', 'Скачать'), ['watch', 'id' => $r->id], ['class' => 'btn btn-outline-secondary btn-sm', 'target' => '_blank', 'rel' => 'noopener']) ?><?php endif; ?>
                        <?php if ($canPublish && VideoActions::canPublish($r, $w, $userId)): ?>
                            <?= Html::beginForm(['publish', 'id' => $r->id], 'post', ['class' => 'd-inline'] + ($r->patient !== null ? \common\components\cabinet\CabinetAuto::formAttrs($this, $r->patient) : [])) ?><?= Html::submitButton(Yii::t('medadmin', 'Опубликовать'), ['class' => 'btn btn-success btn-sm']) ?><?= Html::endForm() ?>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?= LinkPager::widget(['pagination' => $provider->getPagination()]) ?>
    <?php endif; ?>
    </div></div>
</div>
