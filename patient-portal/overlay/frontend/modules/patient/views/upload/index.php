<?php
// namespace frontend\modules\patient\views\upload

use common\components\upload\UploadRules;
use common\components\upload\UploadStatus;
use yii\helpers\Html;
use yii\helpers\Url;
use common\components\web\ViewScript;

/** @var yii\web\View $this */
/** @var bool $enabled */
/** @var common\models\PatientUpload[] $rows */
/** @var array $cfg */
/** @var int $now */

$this->title = Yii::t('portal', 'Отправить своё');
$labels = UploadStatus::labelsPatient();
$badge = [UploadStatus::CREATED => 'secondary', UploadStatus::UPLOADED => 'info', UploadStatus::CHECKING => 'info', UploadStatus::REVIEW => 'warning', UploadStatus::ACCEPTED => 'success', UploadStatus::DONE => 'success',
    UploadStatus::REJECTED => 'danger', UploadStatus::DUPLICATE => 'secondary', UploadStatus::FAILED => 'danger', UploadStatus::CANCELLED => 'secondary'];
?>
<div class="patient-upload-index">
    <h2 class="section-title"><?= Yii::t('portal', 'Отправить своё') ?></h2>
    <?php if (!$enabled): ?>
        <div class="empty-box"><?= Yii::t('portal', 'Отправка файлов сейчас недоступна. Если нужно передать врачам исследование или документ, обратитесь к своему администратору.') ?></div>
    <?php else: ?>
        <p class="text-muted"><?= Yii::t('portal', 'Здесь можно передать клинике исследование из другого учреждения (диск в виде архива) или документ: выписку, анализы, заключение. Администратор клиники проверит файлы и, если всё в порядке, добавит их в вашу карточку.') ?></p>
        <div class="row g-3 mb-4">
            <div class="col-md-6"><div class="card h-100" data-card="study"><div class="card-body">
                <h3 class="h6"><?= Yii::t('portal', 'Исследование (архив)') ?></h3>
                <p class="small text-muted"><?= Html::encode(Yii::t('portal', 'Папка с исследованием (DICOM) одним архивом или образом диска (ZIP, RAR, 7z, TAR.GZ, ISO), до {max}. Снимки проверяются автоматически.', ['max' => UploadRules::human($cfg['max_study_bytes'])])) ?></p>
                <label class="form-label small mb-1"><?= Yii::t('portal', 'Дата исследования *') ?></label>
                <input type="date" class="form-control mb-2" data-field="date" max="<?= Html::encode(date('Y-m-d')) ?>" required>
                <div class="row g-2 mb-2">
                    <div class="col-12 col-sm-5"><label class="form-label small mb-1"><?= Yii::t('portal', 'Вид исследования') ?></label>
                        <select class="form-select" data-field="modality"><option value=""><?= Yii::t('portal', '— не знаю —') ?></option><?php foreach (UploadRules::MODALITIES as $code => $lbl): ?><option value="<?= Html::encode($code) ?>"><?= Html::encode(Yii::t('portal', $lbl[0])) ?></option><?php endforeach; ?></select></div>
                    <div class="col-12 col-sm-7"><label class="form-label small mb-1"><?= Yii::t('portal', 'Где проводилось (клиника)') ?></label><input type="text" class="form-control" data-field="clinic" maxlength="<?= (int) UploadRules::MAX_CLINIC ?>"></div>
                </div>
                <label class="form-label small mb-1"><?= Yii::t('portal', 'Комментарий') ?></label>
                <textarea class="form-control mb-2" rows="2" data-field="comment" maxlength="<?= (int) UploadRules::MAX_COMMENT ?>"></textarea>
                <label class="form-label small mb-1"><?= Yii::t('portal', 'Файл *') ?></label>
                <input type="file" class="form-control mb-2" data-file>
                <input type="text" class="form-control mb-1" data-field="password" maxlength="<?= (int) UploadRules::MAX_PASSWORD ?>" autocomplete="off" spellcheck="false" autocapitalize="off" autocorrect="off" data-lpignore="true" data-1p-ignore data-bwignore data-form-type="other" placeholder="<?= Html::encode(Yii::t('portal', 'Пароль к архиву (если он есть)')) ?>">
                <div class="form-text mb-2"><?= Yii::t('portal', 'Если архив защищён паролем, укажите его: пароль нужен только для проверки и хранится в зашифрованном виде до передачи клинике. Если забыли — добавите позже в списке ниже.') ?></div>
                <button type="button" class="btn btn-lisod" data-send="study"><?= Yii::t('portal', 'Отправить') ?></button>
            </div></div></div>
            <div class="col-md-6"><div class="card h-100" data-card="document"><div class="card-body">
                <h3 class="h6"><?= Yii::t('portal', 'Документ (PDF, JPEG, PNG)') ?></h3>
                <p class="small text-muted"><?= Html::encode(Yii::t('portal', 'Можно выбрать сразу несколько файлов (до 20), каждый до {max}. Каждый файл станет отдельным документом с одинаковыми типом, датой и комментарием. Фото страницы должно быть чётким; файл с паролем не принимается.', ['max' => UploadRules::human($cfg['max_doc_bytes'])])) ?></p>
                <label class="form-label small mb-1"><?= Yii::t('portal', 'Тип документа *') ?></label>
                <select class="form-select mb-2" data-field="doc_type"><?php foreach (UploadRules::DOC_TYPES as $code => $lbl): ?><option value="<?= Html::encode($code) ?>"><?= Html::encode(Yii::t('portal', $lbl[0])) ?></option><?php endforeach; ?></select>
                <label class="form-label small mb-1"><?= Yii::t('portal', 'Дата документа *') ?></label>
                <input type="date" class="form-control mb-2" data-field="date" max="<?= Html::encode(date('Y-m-d')) ?>" required>
                <label class="form-label small mb-1"><?= Yii::t('portal', 'Комментарий') ?></label>
                <textarea class="form-control mb-2" rows="2" data-field="comment" maxlength="<?= (int) UploadRules::MAX_COMMENT ?>"></textarea>
                <label class="form-label small mb-1"><?= Yii::t('portal', 'Файлы *') ?></label>
                <input type="file" class="form-control mb-2" data-file multiple accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png">
                <button type="button" class="btn btn-lisod" data-send="document"><?= Yii::t('portal', 'Отправить') ?></button>
            </div></div></div>
        </div>
        <div id="up-progress" class="mb-3" hidden>
            <div class="small mb-1" id="up-progress-text"></div>
            <div class="progress"><div class="progress-bar" id="up-progress-bar" style="width:0%"></div></div>
        </div>
        <div id="up-error" class="alert alert-danger" hidden></div>
    <?php endif; ?>

    <?php if ($rows !== []): ?>
        <h3 class="h6 mt-4"><?= Yii::t('portal', 'Мои отправки') ?></h3>
        <div class="card"><div class="card-body p-0">
            <table class="table mb-0 align-middle table-stack">
                <thead><tr><th class="ps-3"><?= Yii::t('portal', 'Файл') ?></th><th><?= Yii::t('portal', 'Дата') ?></th><th><?= Yii::t('portal', 'Состояние') ?></th><th class="pe-3"></th></tr></thead>
                <tbody>
                <?php foreach ($rows as $r): ?>
                    <tr>
                        <td class="ps-3"><?= Html::encode($r->filename) ?>
                            <div class="small text-muted"><?= $r->kind === UploadStatus::KIND_STUDY ? Yii::t('portal', 'Исследование') . ($r->modality && isset(UploadRules::MODALITIES[$r->modality]) ? ' · ' . Html::encode(UploadRules::label(UploadRules::MODALITIES, (string) $r->modality)) : '') : Yii::t('portal', 'Документ') . ($r->doc_type && isset(UploadRules::DOC_TYPES[$r->doc_type]) ? ' · ' . Html::encode(UploadRules::label(UploadRules::DOC_TYPES, (string) $r->doc_type)) : '') ?>
                                · <?= Html::encode(Yii::$app->formatter->asShortSize((int) $r->size, 1)) ?><?= $r->doc_date ? ' · ' . Html::encode(Yii::t('portal', 'от {date}', ['date' => date('d-m-Y', strtotime($r->doc_date))])) : '' ?><?= $r->clinic_name ? ' · ' . Html::encode($r->clinic_name) : '' ?></div>
                            <?php if ($r->comment): ?><div class="small text-muted"><?= Html::encode($r->comment) ?></div><?php endif; ?>
                            <?php if ($r->kind === UploadStatus::KIND_STUDY && ($r->status === UploadStatus::UPLOADED || ($r->status === UploadStatus::REJECTED && $r->reason_code === 'password_required'))): ?>
                                <?= Html::beginForm(['set-password'], 'post', ['class' => 'd-flex gap-2 mt-2', 'style' => 'max-width:26rem']) ?><?= Html::hiddenInput('uid', $r->upload_uid) ?>
                                <?= Html::textInput('password', '', ['class' => 'form-control form-control-sm', 'maxlength' => UploadRules::MAX_PASSWORD, 'autocomplete' => 'off', 'spellcheck' => 'false', 'autocapitalize' => 'off', 'autocorrect' => 'off', 'data-lpignore' => 'true', 'data-1p-ignore' => true, 'data-bwignore' => true, 'data-form-type' => 'other', 'placeholder' => $r->status === UploadStatus::UPLOADED ? Yii::t('portal', 'Добавить/изменить пароль к архиву') : Yii::t('portal', 'Укажите пароль к архиву'), 'required' => true]) ?>
                                <?= Html::submitButton($r->status === UploadStatus::UPLOADED ? Yii::t('portal', 'Сохранить') : Yii::t('portal', 'Проверить ещё раз'), ['class' => 'btn btn-sm btn-lisod text-nowrap']) ?><?= Html::endForm() ?>
                            <?php endif; ?>
                        </td>
                        <td class="text-nowrap" data-label="<?= Html::encode(Yii::t('portal', 'Дата')) ?>"><?= Html::encode(date('d-m-Y H:i', (int) $r->created_at)) ?></td>
                        <td data-label="<?= Html::encode(Yii::t('portal', 'Состояние')) ?>">
                            <span class="badge text-bg-<?= $badge[$r->status] ?? 'secondary' ?>"><?= Html::encode($labels[$r->status] ?? $r->status) ?></span>
                            <?php if ($r->reason): ?><div class="small text-muted mt-1"><?= Html::encode(\common\components\i18n\Tr::out($r->reason, 'portal')) ?></div><?php endif; ?>
                            <?php if ($r->status === UploadStatus::CREATED && $r->multipart_id): ?><div class="small text-muted mt-1"><?= Html::encode(Yii::t('portal', 'Файл загружен не полностью. Чтобы продолжить, выберите этот же файл в форме «Исследование (архив)» и нажмите «Отправить» (можно до {until}).', ['until' => date('d-m-Y H:i', (int) $r->expires_at)])) ?></div><?php endif; ?>
                        </td>
                        <td class="pe-3 text-nowrap">
                            <?php if (in_array($r->status, [UploadStatus::CREATED, UploadStatus::UPLOADED], true)): ?>
                                <?= Html::beginForm(['cancel'], 'post', ['class' => 'd-inline']) ?><?= Html::hiddenInput('uid', $r->upload_uid) ?><?= Html::submitButton(Yii::t('portal', 'Отменить'), ['class' => 'btn btn-sm btn-outline-lisod']) ?><?= Html::endForm() ?>
                            <?php elseif (in_array($r->status, UploadStatus::FINAL, true)): ?>
                                <?= Html::beginForm(['remove'], 'post', ['class' => 'd-inline']) ?><?= Html::hiddenInput('uid', $r->upload_uid) ?><?= Html::submitButton(Yii::t('portal', 'Убрать'), ['class' => 'btn btn-sm btn-outline-lisod']) ?><?= Html::endForm() ?>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div></div>
    <?php endif; ?>
</div>
<?php if ($enabled): ?>
<?php
$initUrl = Url::to(['init']);
$completeUrl = Url::to(['complete']);
$partsUrl = Url::to(['parts']);
ViewScript::js($this, '@frontend/modules/patient/assets/js/upload.js', ['initUrl' => Url::to(['init']), 'partsUrl' => Url::to(['parts']), 'completeUrl' => Url::to(['complete'])]);
?>
<?php endif; ?>
