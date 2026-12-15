<?php
// namespace frontend\views\patient

use frontend\components\Cabinet;
use Medportal\Documents\Actions;
use Medportal\Documents\Models\Document;
use Medportal\Documents\View as DocView;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var common\models\Patient $patient */
/** @var Document[] $docs документы пациента (без удалённых) */
/** @var frontend\components\PatientViewHelper $ui общие куски разметки (диалоги) */

$canUpload = Cabinet::can('document/upload');
$canPublish = Cabinet::can('document/show');
$canDelete = Cabinet::can('document/delete');
$canFile = Cabinet::can('document/file');
$types = DocView::types();
$maxMb = (int) (Actions::maxBytes() / 1048576);
$visibleDefault = (bool) Yii::$app->settings->get('document.visible_on_upload');
$metaFields = static function (?Document $d) use ($types): string {
    return '<div class="row g-2 mb-2"><div class="col-6"><label class="form-label small mb-0">' . Html::encode(Yii::t('medadmin', 'Тип')) . '</label>'
        . Html::dropDownList('type', $d?->type, $types, ['class' => 'form-select form-select-sm', 'required' => true, 'prompt' => $d === null ? '' : null]) . '</div>'
        . '<div class="col-6"><label class="form-label small mb-0">' . Html::encode(Yii::t('medadmin', 'Дата документа')) . '</label>'
        . Html::input('date', 'doc_date', $d !== null ? substr((string) $d->doc_date, 0, 10) : date('Y-m-d'), ['class' => 'form-control form-control-sm', 'required' => true]) . '</div></div>'
        . '<div class="mb-2"><label class="form-label small mb-0">' . Html::encode(Yii::t('medadmin', 'Название (необязательно)')) . '</label>'
        . Html::textInput('title', $d?->title, ['class' => 'form-control form-control-sm', 'maxlength' => 255]) . '</div>'
        . '<div class="mb-2"><label class="form-label small mb-0">' . Html::encode(Yii::t('medadmin', 'Комментарий')) . '</label>'
        . Html::textarea('comment', $d?->comment, ['class' => 'form-control form-control-sm', 'rows' => 2, 'maxlength' => 1000]) . '</div>';
};
?>
    <div class="pv-pane d-none" id="pv-docs">
    <div class="card mb-3" id="documents"><div class="card-body">
        <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
            <div>
                <h2 class="h6 mb-1"><?= Yii::t('medadmin', 'Документы') ?></h2>
                <div class="form-text"><?= Yii::t('medadmin', 'Выписки, заключения, назначения. Видит ли документ пациент — в строке документа; показанный документ появляется в кабинете портала после выгрузки в облако.') ?></div>
            </div>
            <?php if ($canUpload): ?>
                <?= $ui->formDialog('dlg-doc-upload', Yii::t('medadmin', 'Загрузить'), Yii::t('medadmin', 'Загрузить документ'),
                    Html::beginForm(['document/upload', 'patientId' => $patient->id], 'post', ['enctype' => 'multipart/form-data'])
                    . $metaFields(null)
                    . '<div class="mb-2"><label class="form-label small mb-0">' . Html::encode(Yii::t('medadmin', 'Файлы (можно несколько; PDF, JPG, PNG, до {mb} МБ каждый)', ['mb' => $maxMb])) . '</label>'
                    . Html::fileInput('files[]', null, ['class' => 'form-control form-control-sm', 'multiple' => true, 'required' => true, 'accept' => '.pdf,.jpg,.jpeg,.png']) . '</div>'
                    . '<div class="form-check"><label>' . Html::checkbox('merge', false, ['class' => 'form-check-input', 'value' => 1]) . ' <span class="form-check-label">' . Html::encode(Yii::t('medadmin', 'несколько фото — одним PDF')) . '</span></label></div>'
                    . '<div class="form-check mb-3"><label>' . Html::hiddenInput('visible', 0) . Html::checkbox('visible', $visibleDefault, ['class' => 'form-check-input', 'value' => 1, 'uncheck' => null]) . ' <span class="form-check-label">' . Html::encode(Yii::t('medadmin', 'показать пациенту')) . '</span></label></div>'
                    . '<div class="text-end">' . Html::submitButton(Yii::t('medadmin', 'Загрузить'), ['class' => 'btn btn-primary btn-sm']) . '</div>' . Html::endForm(), 'btn-primary') ?>
            <?php endif; ?>
        </div>
        <?php if ($docs === []): ?>
            <p class="text-muted mb-0"><?= Yii::t('medadmin', 'Документов пока нет.') ?></p>
        <?php else: ?>
            <div class="table-responsive"><table class="table table-sm align-middle mb-0">
                <thead><tr><th><?= Yii::t('medadmin', 'Документ') ?></th><th><?= Yii::t('medadmin', 'Пациент') ?></th><th class="text-end"><?= Yii::t('medadmin', 'Действия') ?></th></tr></thead>
                <tbody>
                <?php foreach ($docs as $d): $v = $d->current; [$visLabel, $visTone] = DocView::visibility($d); $reason = DocView::reason($d); $src = DocView::source($d); ?>
                    <tr id="doc-<?= (int) $d->id ?>">
                        <td>
                            <div><?= $canFile ? Html::a(Html::encode(DocView::title($d)), ['document/file', 'id' => $d->id], ['target' => '_blank', 'rel' => 'noopener']) : Html::encode(DocView::title($d)) ?></div>
                            <div class="small text-muted"><?= Html::encode(DocView::typeLabel($d)) ?> · <?= Html::encode(date('d.m.Y', (int) strtotime($d->doc_date))) ?><?= $v !== null ? ' · ' . Html::encode($v->filename) . ' · ' . Yii::$app->formatter->asShortSize((int) $v->size, 1) : '' ?><?= (int) $d->version > 1 ? ' · ' . Yii::t('medadmin', 'версия {n}', ['n' => (int) $d->version]) : '' ?><?= $src !== '' ? ' · ' . Html::encode($src) : '' ?></div>
                            <?php if ((string) $d->comment !== ''): ?><div class="small">«<?= Html::encode((string) $d->comment) ?>»</div><?php endif; ?>
                        </td>
                        <td><span class="badge text-bg-<?= $visTone ?>"><?= Html::encode($visLabel) ?></span><?= $reason !== '' ? '<div class="small text-muted">' . Html::encode($reason) . '</div>' : '' ?></td>
                        <td class="text-end text-nowrap">
                            <?php if ($canPublish): ?>
                                <?php if ($d->visibility === Document::HIDDEN): ?>
                                    <?= Html::beginForm(['document/show', 'id' => $d->id], 'post', ['class' => 'd-inline']) . Html::submitButton(Yii::t('medadmin', 'Показать'), ['class' => 'btn btn-sm btn-outline-success']) . Html::endForm() ?>
                                <?php elseif ($d->visibility === Document::ERROR): ?>
                                    <?= Html::beginForm(['document/retry', 'id' => $d->id], 'post', ['class' => 'd-inline']) . Html::submitButton(Yii::t('medadmin', 'Повторить'), ['class' => 'btn btn-sm btn-outline-primary']) . Html::endForm() ?>
                                <?php endif; ?>
                                <?php if ($d->visibility !== Document::HIDDEN): ?>
                                    <?= Html::beginForm(['document/hide', 'id' => $d->id], 'post', ['class' => 'd-inline']) . Html::submitButton(Yii::t('medadmin', 'Скрыть'), ['class' => 'btn btn-sm btn-outline-secondary']) . Html::endForm() ?>
                                <?php endif; ?>
                            <?php endif; ?>
                            <?php if ($canUpload): ?>
                                <?= $ui->formDialog('dlg-doc-edit-' . (int) $d->id, Yii::t('medadmin', 'Изменить'), Yii::t('medadmin', 'Изменить документ'),
                                    Html::beginForm(['document/update', 'id' => $d->id], 'post') . $metaFields($d) . '<div class="text-end">' . Html::submitButton(Yii::t('medadmin', 'Сохранить'), ['class' => 'btn btn-primary btn-sm']) . '</div>' . Html::endForm(), 'btn-outline-primary') ?>
                                <?php if ($d->source !== Document::MIS): ?>
                                    <?= $ui->formDialog('dlg-doc-replace-' . (int) $d->id, Yii::t('medadmin', 'Заменить файл'), Yii::t('medadmin', 'Заменить файл документа'),
                                        Html::beginForm(['document/replace', 'id' => $d->id], 'post', ['enctype' => 'multipart/form-data'])
                                        . '<div class="mb-3">' . Html::fileInput('file', null, ['class' => 'form-control form-control-sm', 'required' => true, 'accept' => '.pdf,.jpg,.jpeg,.png']) . '</div>'
                                        . '<div class="text-end">' . Html::submitButton(Yii::t('medadmin', 'Заменить'), ['class' => 'btn btn-primary btn-sm']) . '</div>' . Html::endForm(), 'btn-outline-primary',
                                        Html::encode(Yii::t('medadmin', 'Новая версия файла; прежняя остаётся в истории. Если пациент видит документ, он получит новую версию.'))) ?>
                                <?php endif; ?>
                            <?php endif; ?>
                            <?php if ($canDelete): ?>
                                <?= Html::beginForm(['document/delete', 'id' => $d->id], 'post', ['class' => 'd-inline']) . Html::submitButton(Yii::t('medadmin', 'Удалить'), ['class' => 'btn btn-sm btn-outline-danger', 'data-confirm' => Yii::t('medadmin', 'Удалить документ? Он исчезнет у пациента, файлы будут удалены.')]) . Html::endForm() ?>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
    </div></div>
    </div>
