<?php
// namespace frontend\modules\patient\views\video

use yii\helpers\Html;
use yii\helpers\Url;

/** @var yii\web\View $this */
/** @var common\models\Video[] $videos */
/** @var array<string,array{src:string,poster:?string}|null> $urls */
/** @var array<string,common\models\Document[]> $docs video_uid => видимые документы под видео */

$this->title = Yii::t('portal', 'Мои видео');
?>
<div class="patient-video-index">
    <h2 class="section-title"><?= Yii::t('portal', 'Мои видео') ?></h2>

    <?php if ($videos === []): ?>
        <div class="empty-box"><?= Yii::t('portal', 'Пока видео нет. Когда клиника опубликует запись вашей процедуры, она появится здесь.') ?></div>
    <?php else: ?>
        <?php foreach ($videos as $v): $u = $urls[$v->video_uid] ?? null; ?>
            <div class="card mb-3 video-card"><div class="card-body">
                <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
                    <div>
                        <div class="fw-semibold"><?= Html::encode($v->title) ?></div>
                        <div class="text-muted small">
                            <?= $v->recorded_at ? Html::encode(date('d-m-Y H:i', (int) $v->recorded_at)) : '' ?>
                            <?= $v->durationText() !== '' ? ' · ' . Html::encode($v->durationText()) : '' ?>
                            <?= ' · ' . Html::encode(Yii::$app->formatter->asShortSize((int) $v->size, 1)) ?>
                            <?= $v->expires_at ? ' · ' . Html::encode(Yii::t('portal', 'доступно до {date}', ['date' => date('d-m-Y', (int) $v->expires_at)])) : '' ?>
                        </div>
                    </div>
                    <?php if ($u !== null): ?>
                        <?= Html::a(Yii::t('portal', 'Скачать'), ['/patient/video/download', 'id' => $v->video_uid], ['class' => 'btn btn-sm btn-outline-lisod']) ?>
                    <?php endif; ?>
                </div>
                <?php if ($u === null): ?>
                    <div class="alert alert-warning mb-0"><?= Yii::t('portal', 'Видео временно недоступно. Обратитесь к своему администратору.') ?></div>
                <?php else: ?>
                    <video class="w-100 rounded bg-black" style="max-height:70vh" controls playsinline preload="metadata" controlsList="nodownload"
                           src="<?= Html::encode($u['src']) ?>"<?= $u['poster'] ? ' poster="' . Html::encode($u['poster']) . '"' : '' ?>
                           data-played="<?= Html::encode(Url::to(['/patient/video/played', 'id' => $v->video_uid])) ?>"></video>
                <?php endif; ?>
                <?php if (!empty($docs[$v->video_uid])): ?>
                    <div class="mt-2">
                        <div class="small text-muted mb-1"><?= Yii::t('portal', 'Документы к видео') ?></div>
                        <?php foreach ($docs[$v->video_uid] as $d): ?>
                            <div class="d-flex flex-wrap align-items-center gap-2 small mb-1">
                                <span><?= Html::encode($d->typeLabel) ?> · <?= Html::encode($d->filename) ?></span>
                                <?= Html::a(Yii::t('portal', 'Просмотреть'), ['/patient/document/file', 'id' => $d->document_uid], ['class' => 'btn btn-sm btn-lisod py-0', 'target' => '_blank', 'rel' => 'noopener']) ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div></div>
        <?php endforeach; ?>
    <?php endif; ?>
</div>
<?php \common\components\web\ViewScript::js($this, '@frontend/modules/patient/assets/js/video.js'); ?>
