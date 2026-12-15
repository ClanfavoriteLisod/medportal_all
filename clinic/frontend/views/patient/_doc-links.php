<?php
// namespace frontend\views\patient

use frontend\components\Cabinet;
use Medportal\Documents\Models\Document;
use Medportal\Documents\View as DocView;
use yii\helpers\Html;

/** Колонка «Документы» в блоке исследования или видео: прикреплённые документы, «Прикрепить» (из документов пациента), «Загрузить» (сразу прикреплённым). */
/** @var yii\web\View $this */
/** @var common\models\Patient $patient */
/** @var Document[] $docs документы пациента (PatientCard::documents) */
/** @var string $target study | video */
/** @var string $targetId StudyInstanceUID или id видео */
/** @var string $hint подпись объекта в окнах (HTML) */
/** @var frontend\components\PatientViewHelper $ui */

$linked = array_values(array_filter($docs, static function (Document $d) use ($target, $targetId): bool {
    foreach ($d->links as $l) {
        if ($l->target === $target && (string) $l->target_id === $targetId) {
            return true;
        }
    }

    return false;
}));
$linkedIds = array_map(static fn (Document $d): int => (int) $d->id, $linked);
$key = substr(md5($target . ':' . $targetId), 0, 10);
$canAttach = Cabinet::can('document/link');
$canUpload = Cabinet::can('document/upload');
?>
                    <div class="col-xl-3 col-md-6"><div class="pv-sub"><div class="pv-cap"><?= Yii::t('medadmin', 'Документы') ?></div>
                        <?php foreach ($linked as $d): [$visLabel, $visTone] = DocView::visibility($d); ?>
                            <div class="pv-doc">
                                <?= Cabinet::can('document/file') ? Html::a(Html::encode(DocView::title($d)), ['document/file', 'id' => $d->id], ['class' => 'pv-doc-name', 'target' => '_blank', 'rel' => 'noopener']) : '<span class="pv-doc-name">' . Html::encode(DocView::title($d)) . '</span>' ?>
                                <span class="badge text-bg-<?= $visTone ?> fw-normal"><?= Html::encode($visLabel) ?></span>
                                <?php if ($canAttach): ?><?= Html::beginForm(['document/unlink', 'id' => $d->id], 'post', ['class' => 'd-inline']) . Html::hiddenInput('target', $target) . Html::hiddenInput('target_id', $targetId) . Html::submitButton(Yii::t('medadmin', 'открепить'), ['class' => 'btn btn-sm btn-outline-secondary', 'data-confirm' => Yii::t('medadmin', 'Открепить документ? Из документов пациента он не удаляется.')]) . Html::endForm() ?><?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                        <?php if ($linked === []): ?><div class="text-muted small"><?= Yii::t('medadmin', 'Прикреплённых документов нет.') ?></div><?php endif; ?>
                        <div class="pv-foot">
                            <?php if ($canAttach):
                                $items = '';
                                foreach ($docs as $x) {
                                    if (!in_array((int) $x->id, $linkedIds, true)) {
                                        $items .= '<label class="pv-pick"><input type="checkbox" class="form-check-input" name="docs[]" value="' . (int) $x->id . '"> <span>' . Html::encode(DocView::title($x) . ' — ' . DocView::typeLabel($x)) . '</span></label>';
                                    }
                                }
                                $body = $items === ''
                                    ? '<div class="text-muted small">' . Html::encode($docs === [] ? Yii::t('medadmin', 'У пациента ещё нет документов — загрузите файл.') : Yii::t('medadmin', 'Все документы пациента уже прикреплены.')) . '</div>'
                                    : Html::beginForm(['document/link', 'patientId' => $patient->id], 'post') . Html::hiddenInput('target', $target) . Html::hiddenInput('target_id', $targetId)
                                        . '<div class="pv-picklist mb-3">' . $items . '</div><div class="text-end">' . Html::submitButton(Yii::t('medadmin', 'Прикрепить'), ['class' => 'btn btn-primary btn-sm']) . '</div>' . Html::endForm();
                                ?>
                                <?= $ui->formDialog('dlg-dl-' . $key, Yii::t('medadmin', 'Прикрепить'), Yii::t('medadmin', 'Прикрепить документы'), $body, 'btn-outline-primary', $hint) ?>
                            <?php endif; ?>
                            <?php if ($canUpload): ?>
                                <?= $ui->formDialog('dlg-du-' . $key, Yii::t('medadmin', 'Загрузить'), Yii::t('medadmin', 'Загрузить документ'), $this->render('_doc-upload', ['patient' => $patient, 'target' => $target, 'targetId' => $targetId]), 'btn-outline-primary', $hint) ?>
                            <?php endif; ?>
                        </div>
                    </div></div>
