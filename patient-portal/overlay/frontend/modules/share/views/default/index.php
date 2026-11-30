<?php
// namespace frontend\modules\share\views\default

use yii\helpers\Html;
use yii\helpers\Url;
use common\components\web\ViewScript;

/** @var yii\web\View $this */
/** @var common\models\StudyShare $share */
/** @var common\models\Study $study */
/** @var common\models\Patient|null $patient */
/** @var common\models\Document[] $docs документы, прикреплённые к исследованию */

$this->title = Yii::t('portal', 'Исследование');
$fmt = Yii::$app->formatter;
$s = $study;
$gone = $s->expires_at !== null && (int) $s->expires_at <= time();
$ready = $s->status === 'ready' && !$gone;
$descs = array_values(array_filter($docs, static fn ($d) => $d->doc_type === 'description'));
$other = array_values(array_filter($docs, static fn ($d) => $d->doc_type !== 'description'));

$this->params['fromClinic'] = $share->fromClinic(); // подвал: ссылка от клиники — для пациента
?>
<div class="share-index">
    <div class="patient-card">
        <h1><?= Html::encode($patient !== null ? $patient->full_name : Yii::t('portal', 'Пациент')) ?></h1>
        <div class="meta"><?= $patient !== null && $patient->dob ? Html::encode(date('d-m-Y', strtotime($patient->dob))) : '' ?></div>
    </div>
    <p class="text-muted small mb-3"><?= $share->fromClinic() ? Yii::t('portal', 'Клиника подготовила для вас это исследование.') : Yii::t('portal', 'Пациент поделился с вами этим исследованием. Ссылка действует до <strong>{until}</strong>.', ['until' => Html::encode(date('d-m-Y H:i', (int) $share->expires_at))]) ?></p>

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

        <?php if ($descs === []): ?>
            <div class="study-row">
                <div><div class="what"><?= Yii::t('portal', 'Описание исследования') ?></div><div class="note"><?= Yii::t('portal', 'Описание появится здесь, когда врач его подготовит.') ?></div></div>
            </div>
        <?php endif; ?>
        <?php foreach ($descs as $d): ?>
            <div class="study-row">
                <div><div class="what"><?= Html::encode(Yii::t('portal', 'Описание исследования от {date}', ['date' => date('d-m-Y', strtotime($d->doc_date))])) ?></div><div class="note"><?= Html::encode($d->filename) ?></div></div>
                <div class="acts">
                    <?= Html::a(Yii::t('portal', 'Просмотреть'), ['/share/default/document', 'id' => $d->document_uid, 't' => $share->tag()], ['class' => 'btn btn-sm btn-outline-lisod', 'target' => '_blank', 'rel' => 'noopener']) ?>
                    <?= Html::a(Yii::t('portal', 'Скачать'), ['/share/default/document', 'id' => $d->document_uid, 'download' => 1, 't' => $share->tag()], ['class' => 'btn btn-sm btn-outline-lisod']) ?>
                </div>
            </div>
        <?php endforeach; ?>
        <?php foreach ($other as $d): ?>
            <div class="study-row">
                <div><div class="what"><?= Html::encode(Yii::t('portal', '{type} от {date}', ['type' => $d->typeLabel, 'date' => date('d-m-Y', strtotime($d->doc_date))])) ?></div><div class="note"><?= Html::encode($d->filename) ?></div></div>
                <div class="acts">
                    <?= Html::a(Yii::t('portal', 'Просмотреть'), ['/share/default/document', 'id' => $d->document_uid, 't' => $share->tag()], ['class' => 'btn btn-sm btn-outline-lisod', 'target' => '_blank', 'rel' => 'noopener']) ?>
                    <?= Html::a(Yii::t('portal', 'Скачать'), ['/share/default/document', 'id' => $d->document_uid, 'download' => 1, 't' => $share->tag()], ['class' => 'btn btn-sm btn-outline-lisod']) ?>
                </div>
            </div>
        <?php endforeach; ?>

        <div class="study-row">
            <div>
                <div class="what"><?= Yii::t('portal', 'Образ диска (снимки)') ?></div>
                <?php if ($ready): ?>
                    <div class="note"><?= $s->archive_size ? Html::encode($fmt->asShortSize((int) $s->archive_size, 1)) : '' ?><?= $s->expires_at ? ' · ' . Html::encode(Yii::t('portal', 'доступно до {date}', ['date' => date('d-m-Y', (int) $s->expires_at)])) : '' ?></div>
                <?php elseif ($s->status === 'expired' || $gone): ?>
                    <div class="note"><?= Yii::t('portal', 'Срок хранения архива истёк. Обратитесь к пациенту.') ?></div>
                <?php else: ?>
                    <div class="note"><?= Yii::t('portal', 'Архив появится здесь, когда будет готов.') ?></div>
                <?php endif; ?>
            </div>
            <?php if ($ready): ?>
                <div class="acts">
                    <?= Html::a(Yii::t('portal', 'Скачать архив'), ['/share/default/download', 't' => $share->tag()], ['class' => 'btn btn-sm btn-lisod']) ?>
                    <?= Html::button(Yii::t('portal', 'Пароль к архиву'), ['type' => 'button', 'class' => 'btn btn-sm btn-outline-lisod js-reveal-pw', 'data-url' => Url::to(['/share/default/password', 't' => $share->tag()])]) ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <p class="text-muted small mt-3">
        <?= Yii::t('portal', 'Архив защищён паролем. Распакуйте его программой 7-Zip или WinRAR и откройте файл <strong>VIEWER.html</strong> — снимки откроются в браузере.') ?>
        <?= Yii::t('portal', 'Это предварительный просмотр с пониженным качеством; для диагностики используйте полные снимки из папки <strong>DICOM</strong> в программе для DICOM.') ?>
    </p>
    <?= Html::beginForm(['/share/default/exit', 't' => $share->tag()], 'post', ['class' => 'mt-3']) ?>
    <?= Html::submitButton(Yii::t('portal', 'Закрыть'), ['class' => 'btn btn-sm btn-outline-secondary']) ?>
    <?= Html::endForm() ?>
</div>
<?php
ViewScript::js($this, '@frontend/modules/share/assets/js/index.js');
ViewScript::css($this, '@frontend/modules/share/assets/css/index.css');
