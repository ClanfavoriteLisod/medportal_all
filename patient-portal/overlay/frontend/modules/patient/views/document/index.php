<?php
// namespace frontend\modules\patient\views\document

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var common\models\Document[] $docs */
/** @var array<string,array> $links document_uid => исследования, к которым документ прикреплён */

$this->title = Yii::t('portal', 'Мои документы');
?>
<div class="patient-document-index">
    <h2 class="section-title"><?= Yii::t('portal', 'Мои документы') ?></h2>

    <?php if ($docs === []): ?>
        <div class="empty-box"><?= Yii::t('portal', 'Пока документов нет. Когда клиника добавит выписку, назначение или заключение, они появятся здесь.') ?></div>
    <?php else: ?>
        <div class="card"><div class="card-body p-0">
            <table class="table mb-0 align-middle doc-table table-stack">
                <thead><tr><th class="ps-3"><?= Yii::t('portal', 'Дата') ?></th><th><?= Yii::t('portal', 'Тип') ?></th><th><?= Yii::t('portal', 'Комментарий') ?></th><th class="pe-3"></th></tr></thead>
                <tbody>
                <?php foreach ($docs as $d): ?>
                    <tr>
                        <td class="ps-3 text-nowrap" data-label="<?= Html::encode(Yii::t('portal', 'Дата')) ?>"><?= Html::encode(date('d-m-Y', strtotime($d->doc_date))) ?></td>
                        <td data-label="<?= Html::encode(Yii::t('portal', 'Тип')) ?>"><?= Html::encode($d->typeLabel) ?><?php if ($d->from_patient): ?><div class="text-muted small"><?= Yii::t('portal', 'отправлено вами') ?></div><?php endif; ?></td>
                        <td>
                            <div><?= Html::encode($d->filename) ?></div>
                            <?php if ($d->comment): ?><div class="small"><?= Html::encode($d->comment) ?></div><?php endif; ?>
                            <?php foreach ($links[$d->document_uid] ?? [] as $st): ?>
                                <div class="text-muted small"><?= Html::encode(Yii::t('portal', 'к исследованию {study}', ['study' => trim(($st['study_date'] ? date('d-m-Y', strtotime($st['study_date'])) : '') . ' ' . ($st['modality'] ?? ''))])) ?></div>
                            <?php endforeach; ?>
                            <div class="text-muted small"><?= Html::encode(Yii::$app->formatter->asShortSize((int) $d->size, 1)) ?><?= $d->expires_at ? ' · ' . Html::encode(Yii::t('portal', 'доступен до {date}', ['date' => date('d-m-Y', (int) $d->expires_at)])) : '' ?></div>
                        </td>
                        <td class="pe-3 text-nowrap">
                            <?= Html::a(Yii::t('portal', 'Просмотреть'), ['/patient/document/file', 'id' => $d->document_uid], ['class' => 'btn btn-sm btn-lisod', 'target' => '_blank', 'rel' => 'noopener']) ?>
                            <?= Html::a(Yii::t('portal', 'Скачать'), ['/patient/document/file', 'id' => $d->document_uid, 'download' => 1], ['class' => 'btn btn-sm btn-outline-lisod']) ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div></div>
    <?php endif; ?>
</div>
