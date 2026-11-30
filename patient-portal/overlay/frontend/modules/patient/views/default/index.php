<?php
// namespace frontend\modules\patient\views\default

use yii\helpers\Html;
use common\components\web\ViewScript;

/** @var yii\web\View $this */
/** @var common\models\Patient $patient */
/** @var common\models\Study[] $studies */
/** @var array<string,common\models\Document[]> $docs документы с описанием, прикреплённые к исследованиям (study_uid => документы) */

$this->title = Yii::t('portal', 'Мои исследования');
$fmt = Yii::$app->formatter;
?>
<div class="patient-default-index">
    <div class="patient-card">
        <h1><?= Html::encode($patient->full_name) ?></h1>
        <div class="meta"><?= $patient->dob ? Html::encode(date('d-m-Y', strtotime($patient->dob))) : '' ?></div>
    </div>

    <h2 class="section-title"><?= Yii::t('portal', 'Мои исследования') ?></h2>

    <?php if ($studies === []): ?>
        <div class="empty-box"><?= Yii::t('portal', 'Пока исследований нет. Когда клиника подготовит архив, он появится здесь.') ?></div>
    <?php else: ?>
        <?php foreach ($studies as $i => $s): ?>
            <?php $gone = $s->expires_at !== null && (int) $s->expires_at <= time(); $ready = $s->status === 'ready' && !$gone; $sdocs = $docs[$s->study_uid] ?? []; ?>
            <div class="study">
                <div class="study-head">
                    <span class="date"><?= Html::encode($s->study_date ? date('d-m-Y', strtotime($s->study_date)) : '—') ?></span>
                    <span><?= $s->modality ? '<span class="modality">' . Html::encode($s->modality) . '</span>' : '' ?><?= Html::encode($s->description ?: Yii::t('portal', 'Исследование')) ?></span>
                    <span class="state">
                        <?php if ($ready): ?><span class="badge text-bg-success"><?= Yii::t('portal', 'Готово') ?></span>
                        <?php elseif ($s->status === 'expired' || $gone): ?><span class="badge text-bg-secondary"><?= Yii::t('portal', 'Срок хранения истёк') ?></span>
                        <?php else: ?><span class="badge text-bg-info"><?= Yii::t('portal', 'Готовится') ?></span><?php endif; ?>
                    </span>
                </div>

                <?php $descs = array_values(array_filter($sdocs, static fn ($d) => $d->doc_type === 'description')); $sdocs = array_values(array_filter($sdocs, static fn ($d) => $d->doc_type !== 'description')); ?>
                <?php if ($descs === []): // описания ещё нет — один ряд-заглушка; когда есть, каждое описание — свой ряд «Опис дослідження від …» с кнопками ?>
                <div class="study-row">
                    <div><div class="what"><?= Yii::t('portal', 'Описание исследования') ?></div>
                        <div class="note"><?= Yii::t('portal', 'Описание появится здесь, когда врач его подготовит.') ?></div>
                    </div>
                </div>
                <?php endif; ?>
                <?php foreach ($descs as $d): ?>
                    <div class="study-row">
                        <div><div class="what"><?= Yii::t('portal', 'Описание исследования от {date}', ['date' => date('d-m-Y', strtotime($d->doc_date))]) ?></div><div class="note"><?= Html::encode($d->filename) ?><?= $d->comment ? ' · ' . Html::encode($d->comment) : '' ?></div></div>
                        <div class="acts">
                            <?= Html::a(Yii::t('portal', 'Просмотреть'), ['/patient/document/file', 'id' => $d->document_uid], ['class' => 'btn btn-sm btn-outline-lisod', 'target' => '_blank', 'rel' => 'noopener']) ?>
                            <?= Html::a(Yii::t('portal', 'Скачать'), ['/patient/document/file', 'id' => $d->document_uid, 'download' => 1], ['class' => 'btn btn-sm btn-outline-lisod']) ?>
                        </div>
                    </div>
                <?php endforeach; ?>
                <?php foreach ($sdocs as $d): ?>
                    <div class="study-row">
                        <div><div class="what"><?= Html::encode(Yii::t('portal', '{type} от {date}', ['type' => $d->typeLabel, 'date' => date('d-m-Y', strtotime($d->doc_date))])) ?><?= $d->from_patient ? ' <span class="text-muted small fw-normal">· ' . Html::encode(Yii::t('portal', 'отправлено вами')) . '</span>' : '' ?></div><?php if ($d->comment): ?><div class="note"><?= Html::encode($d->comment) ?></div><?php endif; ?></div>
                        <div class="acts">
                            <?= Html::a(Yii::t('portal', 'Просмотреть'), ['/patient/document/file', 'id' => $d->document_uid], ['class' => 'btn btn-sm btn-outline-lisod', 'target' => '_blank', 'rel' => 'noopener']) ?>
                            <?= Html::a(Yii::t('portal', 'Скачать'), ['/patient/document/file', 'id' => $d->document_uid, 'download' => 1], ['class' => 'btn btn-sm btn-outline-lisod']) ?>
                        </div>
                    </div>
                <?php endforeach; ?>

                <div class="study-row">
                    <div>
                        <div class="what"><?= Yii::t('portal', 'Образ диска (снимки)') ?></div>
                        <?php if ($ready): ?>
                            <div class="note"><?= $s->archive_size ? Html::encode($fmt->asShortSize((int) $s->archive_size, 1)) : '' ?><?= $s->expires_at ? ' · ' . Html::encode(Yii::t('portal', 'доступно до {date}', ['date' => date('d-m-Y', (int) $s->expires_at)])) : '' ?></div>
                        <?php elseif ($s->status === 'expired' && $s->can_rebuild): ?>
                            <div class="note"><?= Yii::t('portal', 'Срок хранения архива истёк. Его можно подготовить снова кнопкой «Подготовить образ».') ?></div>
                        <?php elseif ($s->status === 'expired' || $gone): ?>
                            <div class="note"><?= Yii::t('portal', 'Срок хранения архива истёк. Обратитесь в клинику, чтобы подготовить его снова.') ?></div>
                        <?php else: ?>
                            <div class="note"><?= Yii::t('portal', 'Архив появится здесь, когда будет готов.') ?></div>
                        <?php endif; ?>
                    </div>
                    <?php if ($ready): ?>
                        <div class="acts">
                            <?= Html::a(Yii::t('portal', 'Скачать архив'), ['/patient/study/download', 'uid' => $s->study_uid], ['class' => 'btn btn-sm btn-lisod']) ?>
                            <?php if (\common\components\portal\ShareAuth::enabled()): ?>
                                <?= Html::button(Yii::t('portal', 'Поделиться'), ['type' => 'button', 'class' => 'btn btn-sm btn-outline-lisod js-share', 'title' => Yii::t('portal', 'Дать врачу ссылку на это исследование'), 'data-state' => \yii\helpers\Url::to(['/patient/share/state', 'uid' => $s->study_uid]), 'data-open' => \yii\helpers\Url::to(['/patient/share/open-access', 'uid' => $s->study_uid]), 'data-close' => \yii\helpers\Url::to(['/patient/share/close-access', 'uid' => $s->study_uid]), 'data-title' => (string) ($s->description ?: Yii::t('portal', 'Исследование'))]) ?>
                            <?php endif; ?>
                            <?= Html::button(Yii::t('portal', 'Пароль к архиву'), ['type' => 'button', 'class' => 'btn btn-sm btn-outline-lisod js-reveal-pw', 'data-url' => \yii\helpers\Url::to(['/patient/study/reveal-password', 'uid' => $s->study_uid])]) ?>
                        </div>
                    <?php elseif ($s->status === 'expired' && $s->can_rebuild): ?>
                        <div class="acts">
                            <?= Html::beginForm(['/patient/study/rebuild', 'uid' => $s->study_uid], 'post', ['class' => 'd-inline']) ?>
                            <?= Html::submitButton(Yii::t('portal', 'Подготовить образ'), ['class' => 'btn btn-sm btn-lisod']) ?>
                            <?= Html::endForm() ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
        <p class="text-muted small mt-3">
            <?= Yii::t('portal', 'Архив защищён паролем (его можно посмотреть кнопкой «Пароль к архиву»). Распакуйте архив программой 7-Zip или WinRAR — стандартный «Проводник» Windows такой архив может не открыть.') ?>
            <?= Yii::t('portal', 'Чтобы посмотреть снимки, дважды щёлкните файл <strong>VIEWER.html</strong>: он откроется в браузере, интернет и дополнительные программы не нужны.') ?>
            <?= Yii::t('portal', 'Это предварительный просмотр с пониженным качеством. Полные снимки лежат в папке <strong>DICOM</strong> — их можно показать врачу или открыть в программе для DICOM.') ?>
        </p>
    <?php endif; ?>
</div>
<?php
ViewScript::js($this, '@frontend/modules/patient/assets/js/home.js');
ViewScript::css($this, '@frontend/modules/patient/assets/css/home.css');
