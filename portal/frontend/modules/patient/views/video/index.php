<?php
// namespace frontend\modules\patient\views\video

use yii\helpers\Html;
use yii\helpers\Url;
use common\components\web\ViewScript;

/** @var yii\web\View $this */
/** @var common\models\Video[] $videos */
/** @var array<string,array{src:string,poster:?string}|null> $urls */
/** @var array<string,common\models\Document[]> $docs video_uid => видимые документы под видео */
/** @var bool $player плеер включён (video.portal_player); нет — только «Скачать» */

// Карточки — как на «Мои исследования» (.study): шапка с датой и названием, ряды «Запись процедуры» и документы.
// Плеер скрыт, открывается кнопкой «Смотреть» под рядом записи (не огромная обложка на всю страницу).
$this->title = Yii::t('portal', 'Мои видео');
$fmt = Yii::$app->formatter;
?>
<div class="patient-video-index">
    <h2 class="section-title"><?= Yii::t('portal', 'Мои видео') ?></h2>

    <?php if ($videos === []): ?>
        <div class="empty-box"><?= Yii::t('portal', 'Пока видео нет. Когда клиника опубликует запись вашей процедуры, она появится здесь.') ?></div>
    <?php else: ?>
        <?php foreach ($videos as $v): $u = $urls[$v->video_uid] ?? null; $pid = 'vp-' . $v->video_uid; ?>
            <div class="study">
                <div class="study-head">
                    <span class="date"><?= $v->recorded_at ? Html::encode(date('d-m-Y', (int) $v->recorded_at)) : '—' ?></span>
                    <span><span class="modality"><?= Yii::t('portal', 'Видео') ?></span><?= Html::encode($v->titleText()) ?></span>
                    <span class="state">
                        <?php if ($u !== null): ?><span class="badge text-bg-success"><?= Yii::t('portal', 'Готово') ?></span>
                        <?php else: ?><span class="badge text-bg-secondary"><?= Yii::t('portal', 'Недоступно') ?></span><?php endif; ?>
                    </span>
                </div>

                <div class="study-row">
                    <div class="vid-what">
                        <?php if ($u !== null && $u['poster']): ?>
                            <img class="vid-thumb" src="<?= Html::encode($u['poster']) ?>" alt="" loading="lazy">
                        <?php endif; ?>
                        <div>
                            <div class="what"><?= Yii::t('portal', 'Запись процедуры') ?></div>
                            <?php if ($u === null): ?>
                                <div class="note"><?= Yii::t('portal', 'Видео временно недоступно. Обратитесь к своему администратору.') ?></div>
                            <?php else: ?>
                                <div class="note"><?= Html::encode(implode(' · ', array_filter([
                                    $v->recorded_at ? date('H:i', (int) $v->recorded_at) : '',
                                    $v->durationText(),
                                    $fmt->asShortSize((int) $v->size, 1),
                                    $v->expires_at ? Yii::t('portal', 'доступно до {date}', ['date' => date('d-m-Y', (int) $v->expires_at)]) : '',
                                ]))) ?></div>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php if ($u !== null): ?>
                        <div class="acts">
                            <?php if ($player): ?>
                                <?= Html::button(Yii::t('portal', 'Смотреть'), ['type' => 'button', 'class' => 'btn btn-sm btn-lisod js-vid-toggle', 'aria-controls' => $pid, 'aria-expanded' => 'false',
                                    'data-show' => Yii::t('portal', 'Смотреть'), 'data-hide' => Yii::t('portal', 'Свернуть')]) ?>
                            <?php endif; ?>
                            <?= Html::a(Yii::t('portal', 'Скачать'), ['/patient/video/download', 'id' => $v->video_uid], ['class' => 'btn btn-sm btn-outline-lisod']) ?>
                        </div>
                    <?php endif; ?>
                </div>
                <?php if ($u !== null && $player): // preload="none": файл из хранилища грузится только после «Смотреть» ?>
                    <div class="vid-player" id="<?= $pid ?>" hidden>
                        <video controls playsinline preload="none" controlsList="nodownload" src="<?= Html::encode($u['src']) ?>"<?= $u['poster'] ? ' poster="' . Html::encode($u['poster']) . '"' : '' ?>
                               data-played="<?= Html::encode(Url::to(['/patient/video/played', 'id' => $v->video_uid])) ?>"></video>
                    </div>
                <?php endif; ?>

                <?php foreach ($docs[$v->video_uid] ?? [] as $d): ?>
                    <div class="study-row">
                        <div><div class="what"><?= Html::encode(Yii::t('portal', '{type} от {date}', ['type' => $d->typeLabel, 'date' => date('d-m-Y', strtotime($d->doc_date))])) ?></div><?php if ($d->comment): ?><div class="note"><?= Html::encode($d->comment) ?></div><?php endif; ?></div>
                        <div class="acts">
                            <?= Html::a(Yii::t('portal', 'Просмотреть'), ['/patient/document/file', 'id' => $d->document_uid], ['class' => 'btn btn-sm btn-outline-lisod', 'target' => '_blank', 'rel' => 'noopener']) ?>
                            <?= Html::a(Yii::t('portal', 'Скачать'), ['/patient/document/file', 'id' => $d->document_uid, 'download' => 1], ['class' => 'btn btn-sm btn-outline-lisod']) ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
</div>
<?php
ViewScript::js($this, '@frontend/modules/patient/assets/js/video.js');
ViewScript::css($this, '@frontend/modules/patient/assets/css/video.css');
