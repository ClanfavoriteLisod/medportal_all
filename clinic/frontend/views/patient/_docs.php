<?php
// namespace frontend\views\patient

use frontend\components\Cabinet;
use Medportal\Documents\Models\Document;
use Medportal\Documents\View as DocView;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var common\models\Patient $patient */
/** @var Document[] $docs документы пациента (без удалённых) */
/** @var array<string,string> $studyLabels study_iuid => подпись исследования («тип · дата») */
/** @var frontend\components\PatientViewHelper $ui общие куски разметки (диалоги) */

$canUpload = Cabinet::can('document/upload');
$canPublish = Cabinet::can('document/show');
$canDelete = Cabinet::can('document/delete');
$canFile = Cabinet::can('document/file');
// подписи прикреплений: исследования — «тип · дата», видео — название
$videoIds = [];
foreach ($docs as $d) {
    foreach ($d->links as $l) {
        if ($l->target === 'video') {
            $videoIds[] = (int) $l->target_id;
        }
    }
}
$videoTitles = $videoIds === [] ? [] : \common\models\VideoRecord::find()->select(['title', 'id'])->where(['id' => array_unique($videoIds)])->indexBy('id')->column();
$linkText = static fn ($l): string => match ($l->target) {
    'study' => Yii::t('medadmin', 'исследование') . ' ' . ($studyLabels[(string) $l->target_id] ?? (string) $l->target_id),
    'video' => Yii::t('medadmin', 'видео') . ' «' . ($videoTitles[(int) $l->target_id] ?? '#' . $l->target_id) . '»',
    default => Yii::t('medadmin', 'выгрузка') . ' #' . $l->target_id,
};
?>
    <div class="pv-pane d-none" id="pv-docs">
    <div class="card mb-3" id="documents"><div class="card-body">
        <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
            <div>
                <h2 class="h6 mb-1"><?= Yii::t('medadmin', 'Документы') ?></h2>
                <div class="form-text"><?= Yii::t('medadmin', 'Выписки, заключения, назначения. Видит ли документ пациент — в строке документа; показанный документ появляется в кабинете портала после выгрузки в облако.') ?></div>
            </div>
            <div class="d-flex gap-2 align-items-start">
            <?php if (\Medportal\Core\Modules\ModuleRegistry::isEnabled('mis_document') && \frontend\components\Cabinet::can('mis-document/list')): ?>
                <?= $this->render('@frontend/views/mis-document/_button', ['patient' => $patient]) ?>
            <?php endif; ?>
            <?php if ($canUpload): ?>
                <?= $ui->formDialog('dlg-doc-upload', Yii::t('medadmin', 'Загрузить'), Yii::t('medadmin', 'Загрузить документ'),
                    $this->render('_doc-upload', ['patient' => $patient, 'target' => '', 'targetId' => '']), 'btn-primary') ?>
            <?php endif; ?>
            </div>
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
                            <?php if ($d->links !== []): ?><div class="small"><?= Yii::t('medadmin', 'Прикреплён') ?>: <?= Html::encode(implode(', ', array_map($linkText, $d->links))) ?></div><?php endif; ?>
                            <?php if ((string) $d->comment !== ''): ?><div class="small">«<?= Html::encode((string) $d->comment) ?>»</div><?php endif; ?>
                            <?php foreach (DocView::notes($d) as $note): ?><div class="small text-warning-emphasis"><?= Html::encode($note) ?></div><?php endforeach; ?>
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
                                    Html::beginForm(['document/update', 'id' => $d->id], 'post') . $this->render('_doc-meta', ['d' => $d, 'defaultType' => null]) . '<div class="text-end">' . Html::submitButton(Yii::t('medadmin', 'Сохранить'), ['class' => 'btn btn-primary btn-sm']) . '</div>' . Html::endForm(), 'btn-outline-primary') ?>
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
