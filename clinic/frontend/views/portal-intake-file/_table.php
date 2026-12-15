<?php
// namespace frontend\views\portal-intake-file

use common\components\upload\UploadRules;
use common\components\upload\UploadStatus;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var Medportal\PortalIntake\File\Models\IntakeFile[] $rows */
/** @var array<int,string> $names */
/** @var bool $showPatient показывать колонку «Пациент» (на странице «От пациентов» — да, в карточке пациента — нет) */
/** @var int|null $back ИД пациента: после действия вернуться в его карточку (на вкладку «От пациента») */
/** @var array<string,string> $studyLabels исследования пациента для «прикрепить» при принятии документа (UID => подпись; в карточке; на общей странице — нет) */

$studyLabels ??= [];
$docsOn = \common\modules\ModuleRegistry::isEnabled('document');
$docTypes = $docsOn ? \Medportal\Documents\View::types() : [];

$tone = [UploadStatus::UPLOADED => 'info', UploadStatus::CHECKING => 'primary', UploadStatus::REVIEW => 'warning', UploadStatus::ACCEPTED => 'success', UploadStatus::DONE => 'success', UploadStatus::REJECTED => 'danger',
    UploadStatus::DUPLICATE => 'secondary', UploadStatus::FAILED => 'danger'];
$mb = static fn(int $b): string => $b >= 1073741824 ? round($b / 1073741824, 1) . ' ' . Yii::t('medadmin', 'ГБ') : max(1, round($b / 1048576, 1)) . ' ' . Yii::t('medadmin', 'МБ');
?>
<div class="ma-rows">
<?php foreach ($rows as $u): ?>
    <?php $rep = $u->report(); ?>
    <div class="card ma-row"><div class="card-body"><div class="row g-3">
        <div class="col-xl-5 col-md-6"><div class="pv-sub">
            <div class="pv-cap"><?= Yii::t('medadmin', 'Что прислали') ?></div>
            <?php if ($showPatient): ?><div class="pv-study-title mb-1"><?= $u->patient_id ? Html::a(Html::encode($names[$u->patient_id] ?? '#' . $u->patient_id), ['patient/view', 'id' => $u->patient_id]) : '—' ?><div class="small text-muted"><?= Html::encode((string) $u->moid) ?></div></div><?php endif; ?>
            <div>
                        <strong><?= $u->kind === UploadStatus::KIND_STUDY ? Yii::t('medadmin', 'Исследование') : Yii::t('medadmin', 'Документ') ?></strong> · <?= Html::encode($u->filename) ?>
                        <div class="small"><?= $u->kind === UploadStatus::KIND_DOCUMENT && $u->doc_type && isset(UploadRules::DOC_TYPES[$u->doc_type]) ? Html::encode(UploadRules::label(UploadRules::DOC_TYPES, (string) $u->doc_type)) . ' · ' : '' ?><?= $u->doc_date ? Yii::t('medadmin', 'от {date}', ['date' => Html::encode(date('d.m.Y', strtotime($u->doc_date)))]) : '' ?><?= $u->modality && isset(UploadRules::MODALITIES[$u->modality]) ? ' · ' . Html::encode(UploadRules::label(UploadRules::MODALITIES, (string) $u->modality)) : '' ?><?= $u->clinic_name ? ' · ' . Html::encode($u->clinic_name) : '' ?></div>
                        <?php if ($u->comment): ?><div class="small text-muted">«<?= Html::encode($u->comment) ?>»</div><?php endif; ?>
                        <div class="small text-muted"><?= Html::encode($mb((int) $u->size)) ?><?= !empty($rep['normalized']) ? ' → PDF ' . Html::encode($mb((int) $u->result_size)) . ' (' . Yii::t('medadmin', 'приведено') . ')' : '' ?><?php if ($u->hasFile()): ?><?= $u->local_path ? ' · ' . Yii::t('medadmin', 'файл на сервере клиники (папка приёма) и копия в буфере') : ($u->storage_code !== null ? ' · ' . Yii::t('medadmin', 'в буфере: {storage}', ['storage' => Html::encode(\common\components\storage\StorageRegistry::label($u->storage_code))]) : '') ?><?= $u->keepUntil() !== null ? ' · ' . Yii::t('medadmin', $u->local_path ? 'оба файла будут удалены {date}' : 'файл в буфере до {date}', ['date' => date('d.m.Y H:i', $u->keepUntil())]) : '' ?><?php endif; ?></div>
                        <?php if (!$u->rejectedByAdmin() && $u->plainPassword() !== null): ?>
                            <div class="small mt-1"><?= Yii::t('medadmin', 'Пароль архива (указал пациент):') ?> <code class="user-select-all fs-6"><?= Html::encode((string) $u->plainPassword()) ?></code></div>
                        <?php endif; ?>
                    </div>
        </div></div>
        <div class="col-xl-3 col-md-6"><div class="pv-sub">
            <div class="pv-cap"><?= Yii::t('medadmin', 'Состояние') ?></div>
            <div class="small text-muted mb-2"><?= Yii::t('medadmin', 'Получено:') ?> <?= Html::encode(date('d.m.Y H:i', (int) ($u->uploaded_at ?: $u->created_at))) ?></div>
            <div>
                        <span class="badge text-bg-<?= $tone[$u->status] ?? 'secondary' ?>"><?= Html::encode($u->statusLabel()) ?></span>
                        <?php if ($u->patient_removed_at): ?><div class="small text-danger fw-semibold mt-1"><?= Yii::t('medadmin', 'пациент убрал отправку, файл в буфере удалён') ?> (<?= Html::encode(date('d.m.Y H:i', (int) $u->patient_removed_at)) ?>)</div><?php elseif (!$u->hasFile() && in_array($u->status, [UploadStatus::ACCEPTED, UploadStatus::DONE, UploadStatus::REJECTED, UploadStatus::DUPLICATE], true)): ?><div class="small text-danger fw-semibold mt-1"><?= Yii::t('medadmin', 'файл удалён из буфера') ?></div><?php endif; ?>
                        <?php if ($u->identityIssues() !== []): ?>
                            <div class="alert alert-danger py-1 px-2 small mt-2 mb-1"><strong><?= Yii::t('medadmin', 'Возможно, это исследование другого пациента') ?></strong>
                                <?php foreach ($u->identityIssues() as $w): ?><div><?= Html::encode(\common\components\i18n\Tr::out($w)) ?></div><?php endforeach; ?>
                                <div><?= Yii::t('medadmin', 'Сверьте данные в отчёте проверки с карточкой пациента, прежде чем принимать.') ?></div></div>
                        <?php endif; ?>
                        <?php if ($u->reason): ?><div class="small text-muted mt-1"><?= Html::encode(\common\components\i18n\Tr::out($u->reason)) ?></div><?php endif; ?>
                        <?php if ($u->error): ?><div class="small text-danger mt-1"><?= Html::encode(\common\components\i18n\Tr::out($u->error)) ?></div><?php endif; ?>
                        <?php if ($u->status === UploadStatus::ACCEPTED && $u->queue_error): ?><div class="small text-danger mt-1"><?= Yii::t('medadmin', 'Программа загрузки в PACS не смогла отправить: {error}', ['error' => Html::encode(\common\components\i18n\Tr::out($u->queue_error))]) ?></div><?php endif; ?>
                        <?php if ($u->status === UploadStatus::ACCEPTED && \Medportal\PortalIntake\File\PacsQueue::claimed($u)): ?><div class="small text-muted mt-1"><?= Yii::t('medadmin', 'В работе у программы загрузки в PACS: {client}', ['client' => Html::encode((string) $u->queue_client)]) ?></div><?php endif; ?>
                        <?php if ($u->document_id): ?><div class="small mt-1"><?= Html::a(Yii::t('medadmin', 'Документ пациента'), ['patient/view', 'id' => $u->patient_id, 'tab' => 'docs']) ?></div><?php endif; ?>
                        <?php if ((int) $u->result_sent === 0 && !in_array($u->status, [UploadStatus::UPLOADED, UploadStatus::CHECKING], true)): ?><div class="small text-muted"><?= Yii::t('medadmin', 'порталу ещё не сообщено') ?></div><?php endif; ?>
                    </div>
        </div></div>
        <div class="col-xl-4 col-md-12"><div class="pv-sub">
            <div class="pv-cap"><?= Yii::t('medadmin', 'Действия') ?></div>
            <div class="pv-actions">
                        <?php $studyUid = $u->studyUid(); ?>
                        <?php if ($studyUid !== null): ?>
                            <?= Html::a(Yii::t('medadmin', 'К исследованию'), ['patient/view', 'id' => $u->patient_id, '#' => 'study-' . $studyUid], ['class' => 'btn btn-sm btn-outline-secondary', 'title' => Yii::t('medadmin', 'Открыть вкладку исследований и подсветить это исследование')]) ?>
                        <?php endif; ?>
                        <?php if ($u->canFetch()): ?>
                            <?php if ($u->previewMime() !== null): ?>
                                <?= Html::a(Yii::t('medadmin', 'Просмотр'), ['portal-intake-file/view', 'id' => $u->id], ['class' => 'btn btn-sm btn-outline-primary', 'target' => '_blank', 'rel' => 'noopener']) ?>
                            <?php endif; ?>
                            <?= Html::a(Yii::t('medadmin', 'Скачать'), ['portal-intake-file/download', 'id' => $u->id, 'back' => $back], ['class' => 'btn btn-sm btn-outline-primary']) ?>
                        <?php endif; ?>
                        <?php if ($u->rejectedByAdmin()): ?>
                            <?php if (\frontend\components\Cabinet::can('portal-intake-file/restore')): ?><?= Html::beginForm(['portal-intake-file/restore', 'id' => $u->id, 'back' => $back], 'post', ['class' => 'd-inline']) ?><?= Html::submitButton(Yii::t('medadmin', 'Вернуть'), ['class' => 'btn btn-sm btn-outline-success', 'title' => Yii::t('medadmin', 'Вернуть на рассмотрение, чтобы принять и обработать'), 'data-confirm' => Yii::t('medadmin', 'Вернуть отправку на рассмотрение?')]) ?><?= Html::endForm() ?><?php endif; ?>
                        <?php endif; ?>
                        <?php if ($u->status === UploadStatus::REVIEW && $u->kind === UploadStatus::KIND_DOCUMENT && \frontend\components\Cabinet::can('portal-intake-file/accept')): ?>
                            <?php if (!$docsOn): ?>
                                <div class="small text-muted"><?= Yii::t('medadmin', 'Принять документ можно при включённом модуле «Документы».') ?></div>
                            <?php else: ?>
                            <details class="d-inline-block align-middle"><summary class="btn btn-sm btn-success"><?= Yii::t('medadmin', 'Принять') ?></summary>
                                <?= Html::beginForm(['portal-intake-file/accept', 'id' => $u->id, 'back' => $back], 'post', ['class' => 'mt-1', 'style' => 'min-width:18rem']) ?>
                                <?= Html::dropDownList('type', isset($docTypes[(string) $u->doc_type]) ? (string) $u->doc_type : null, $docTypes, ['class' => 'form-select form-select-sm mb-1', 'prompt' => Yii::t('medadmin', 'Тип документа'), 'required' => true]) ?>
                                <?= Html::input('date', 'doc_date', $u->doc_date ?: date('Y-m-d'), ['class' => 'form-control form-control-sm mb-1', 'required' => true, 'max' => date('Y-m-d')]) ?>
                                <?= Html::textInput('title', '', ['class' => 'form-control form-control-sm mb-1', 'maxlength' => 255, 'placeholder' => Yii::t('medadmin', 'Название (необязательно; пусто — по типу)')]) ?>
                                <?= Html::textInput('comment', (string) $u->comment, ['class' => 'form-control form-control-sm mb-1', 'maxlength' => 500, 'placeholder' => Yii::t('medadmin', 'Комментарий')]) ?>
                                <?php $attach = []; foreach ($studyLabels as $uid => $label) { $attach[Yii::t('medadmin', 'Исследование')]['study:' . $uid] = $label; }
                                foreach (\common\models\VideoRecord::alive()->andWhere(['patient_id' => (int) $u->patient_id])->orderBy(['id' => SORT_DESC])->limit(50)->all() as $vr) { $attach[Yii::t('medadmin', 'Видео')]['video:' . $vr->id] = (string) $vr->title . ' · ' . date('d.m.Y', (int) $vr->created_at); } ?>
                                <?php if ($attach !== []): ?><?= Html::dropDownList('attach', null, $attach, ['class' => 'form-select form-select-sm mb-1', 'prompt' => Yii::t('medadmin', 'Не прикреплять')]) ?><?php endif; ?>
                                <?= Html::submitButton(Yii::t('medadmin', 'Принять в документы пациента'), ['class' => 'btn btn-sm btn-success']) ?>
                                <div class="form-text"><?= (bool) Yii::$app->settings->get('portal_intake.file.document_visible') ? Yii::t('medadmin', 'Пациент сразу увидит документ в кабинете.') : Yii::t('medadmin', 'Пациенту документ не показывается: показать — во вкладке «Документы».') ?></div>
                                <?= Html::endForm() ?>
                            </details>
                            <?php endif; ?>
                        <?php elseif ($u->status === UploadStatus::REVIEW): ?>
                            <?php if (\frontend\components\Cabinet::can('portal-intake-file/accept')): ?><?= Html::beginForm(['portal-intake-file/accept', 'id' => $u->id, 'back' => $back], 'post', ['class' => 'd-inline']) ?><?= Html::submitButton(Yii::t('medadmin', 'Принять'), ['class' => 'btn btn-sm btn-success']) ?><?= Html::endForm() ?><?php endif; ?>
                        <?php elseif ($u->status === UploadStatus::ACCEPTED): ?>
                            <?php if (\frontend\components\Cabinet::can('portal-intake-file/done')): ?><?= Html::beginForm(['portal-intake-file/done', 'id' => $u->id, 'back' => $back], 'post', ['class' => 'd-inline']) ?><?= Html::submitButton(Yii::t('medadmin', 'Перенесено'), ['class' => 'btn btn-sm btn-success', 'data-confirm' => Yii::t('medadmin', 'Файл уже перенесён в {target}? Отправка перейдёт в «Рассмотренные», файл останется в буфере до конца срока хранения.', ['target' => $u->kind === UploadStatus::KIND_STUDY ? 'PACS' : Yii::t('medadmin', 'МИС')])]) ?><?= Html::endForm() ?><?php endif; ?>
                        <?php endif; ?>
                        <?php if (in_array($u->status, [UploadStatus::REVIEW, UploadStatus::ACCEPTED], true) && \frontend\components\Cabinet::can('portal-intake-file/reject')): ?>
                            <details class="d-inline-block align-middle"><summary class="btn btn-sm btn-outline-danger"><?= Yii::t('medadmin', 'Отклонить') ?></summary>
                                <?php if (\frontend\components\Cabinet::can('portal-intake-file/reject')): ?>
                                <?= Html::beginForm(['portal-intake-file/reject', 'id' => $u->id, 'back' => $back], 'post', ['class' => 'mt-1', 'style' => 'min-width:16rem']) ?>
                                <?= Html::textarea('reason', '', ['class' => 'form-control form-control-sm mb-1', 'rows' => 2, 'maxlength' => 300, 'placeholder' => Yii::t('medadmin', 'Причина для пациента (на украинском, увидит в кабинете)')]) ?>
                                <?= Html::submitButton(Yii::t('medadmin', 'Отклонить'), ['class' => 'btn btn-sm btn-danger']) ?>
                                <?= Html::endForm() ?>
                                <?php endif; ?>
                            </details>
                        <?php endif; ?>
                    </div>
        </div></div>
        <?php if ($rep !== [] && (!empty($rep['studies']) || !empty($rep['warnings']) || !empty($rep['errors']) || $u->kind === UploadStatus::KIND_DOCUMENT)): ?>
        <div class="col-12"><div class="pv-sub">
                    <details <?= $u->status === UploadStatus::REVIEW ? 'open' : '' ?>><summary class="small text-muted"><?= Yii::t('medadmin', 'Отчёт проверки') ?></summary>
                        <?php if ($u->kind === UploadStatus::KIND_STUDY): ?>
                            <div class="small mb-1"><?= Yii::t('medadmin', 'Файлов в архиве: {files}, DICOM: {dicom}, распаковано б: {unpacked} (сжатый: {compressed})', ['files' => (int) ($rep['files'] ?? 0), 'dicom' => (int) ($rep['dicom_files'] ?? 0), 'unpacked' => Html::encode($mb((int) ($rep['unpacked'] ?? 0))), 'compressed' => Html::encode($mb((int) ($rep['compressed'] ?? 0)))]) ?></div>
                            <?php if (!empty($rep['studies'])): ?>
                            <table class="table table-sm table-bordered w-auto mb-1 small"><thead><tr><th><?= Yii::t('medadmin', 'Исследование') ?></th><th><?= Yii::t('medadmin', 'Модальность') ?></th><th><?= Yii::t('medadmin', 'Дата') ?></th><th><?= Yii::t('medadmin', 'Описание') ?></th><th><?= Yii::t('medadmin', 'Серий') ?></th><th><?= Yii::t('medadmin', 'Снимков') ?></th><th><?= Yii::t('medadmin', 'В клинике') ?></th></tr></thead><tbody>
                            <?php foreach ($rep['studies'] as $s): ?>
                                <tr><td><code><?= Html::encode($s['uid']) ?></code></td><td><?= Html::encode(implode(', ', (array) ($s['modality'] ?? []))) ?></td><td><?= Html::encode((string) ($s['date'] ?? '')) ?></td><td><?= Html::encode((string) ($s['description'] ?? '')) ?></td><td><?= (int) ($s['series'] ?? 0) ?></td><td><?= (int) ($s['instances'] ?? 0) ?></td>
                                    <td><?= ($s['known'] ?? null) === 'pacs' ? '<span class="badge text-bg-warning">' . Yii::t('medadmin', 'уже в PACS') . '</span>' : (($s['known'] ?? null) === 'upload' ? '<span class="badge text-bg-warning">' . Yii::t('medadmin', 'уже присылали') . '</span>' : '<span class="text-muted">' . Yii::t('medadmin', 'нет') . '</span>') ?></td></tr>
                            <?php endforeach; ?>
                            </tbody></table>
                            <?php endif; ?>
                            <?php foreach ($rep['patients'] ?? [] as $p): ?>
                                <div class="small text-muted"><?= Yii::t('medadmin', 'В снимках: {who} ({n} файлов)', ['who' => Html::encode(($p['name'] ?: '—') . ($p['id'] !== '' ? ' · ID ' . $p['id'] : '') . ($p['dob'] ? ' · ' . Yii::t('medadmin', 'ДР') . ' ' . $p['dob'] : '')), 'n' => (int) $p['files']]) ?></div>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <div class="small"><?= Yii::t('medadmin', 'Тип: {type}, страниц: {pages}', ['type' => Html::encode(strtoupper((string) ($rep['type'] ?? ''))), 'pages' => (int) ($rep['pages'] ?? 0)]) ?><?= !empty($rep['width']) ? ', ' . (int) $rep['width'] . '×' . (int) $rep['height'] . ' px' : '' ?><?= !empty($rep['normalized']) ? ' · ' . Yii::t('medadmin', 'приведено к PDF') : '' ?></div>
                        <?php endif; ?>
                        <?php foreach ($rep['warnings'] ?? [] as $w): ?><div class="small text-warning-emphasis">⚠ <?= Html::encode(\common\components\i18n\Tr::out($w)) ?></div><?php endforeach; ?>
                        <?php foreach ($rep['errors'] ?? [] as $w): ?><div class="small text-danger">✖ <?= Html::encode(\common\components\i18n\Tr::out($w)) ?></div><?php endforeach; ?>
                    </details>
        </div></div>
        <?php endif; ?>
    </div></div></div>
<?php endforeach; ?>
<?php if ($rows === []): ?>
    <div class="card"><div class="card-body text-muted"><?= Yii::t('medadmin', 'В этом списке отправок нет.') ?></div></div>
<?php endif; ?>
</div>
