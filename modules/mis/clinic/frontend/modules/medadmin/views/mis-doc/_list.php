<?php
// namespace frontend\modules\medadmin\views\mis-doc

use common\models\PatientDocument;
use frontend\modules\medadmin\Module;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var common\models\Patient $patient */
/** @var array{items: list<array>, errors: string[]} $data MisDocuments::listFor() */

$canTake = Module::can('mis-doc/take');
$types = PatientDocument::typeLabels();
?>
<?php foreach ($data['errors'] as $err): ?>
    <div class="alert alert-warning small"><?= Yii::t('medadmin', 'МИС недоступна: {error}', ['error' => Html::encode($err)]) ?></div>
<?php endforeach; ?>
<?php if ($data['items'] === []): ?>
    <p class="text-muted mb-0"><?= Yii::t('medadmin', 'В МИС нет документов, отправленных этому пациенту.') ?></p>
<?php else: ?>
    <div class="small text-muted mb-2"><?= Yii::t('medadmin', 'Документы, которые из МИС отправляли пациенту на почту. «Взять» — PDF в карточку пациента (не публикуется сам).') ?></div>
    <div class="table-responsive"><table class="table table-sm align-middle mb-0">
        <thead><tr><th><?= Yii::t('medadmin', 'Документ') ?></th><th><?= Yii::t('medadmin', 'Создан') ?></th><th><?= Yii::t('medadmin', 'Отправлен') ?></th><th></th></tr></thead>
        <tbody>
        <?php foreach ($data['items'] as $i => $it): ?>
            <tr>
                <td>
                    <?= Html::a(Html::encode($it['name']), ['mis-doc/view', 'patientId' => $patient->id, 'branch' => $it['branch_id'], 'doc' => $it['doc_id']], ['target' => '_blank', 'rel' => 'noopener', 'title' => Yii::t('medadmin', 'Открыть документ МИС')]) ?>
                    <div class="small text-muted"><?= Html::encode($it['branch']) ?> · № <?= Html::encode($it['doc_id']) ?><?= $it['author'] !== '' ? ' · ' . Html::encode($it['author']) : '' ?></div>
                </td>
                <td class="small text-nowrap"><?= Html::encode((string) $it['date']) ?></td>
                <td class="small"><?= Html::encode((string) $it['sent_at']) ?><?= $it['emails'] !== [] ? '<div class="text-muted">' . Html::encode(implode(', ', $it['emails'])) . '</div>' : '' ?></td>
                <td class="text-end">
                    <?php if ($it['taken'] !== null): ?>
                        <span class="badge text-bg-success"><?= Yii::t('medadmin', 'в карточке') ?></span>
                    <?php elseif ($canTake): ?>
                        <?= Html::beginForm(['mis-doc/take', 'patientId' => $patient->id], 'post', ['class' => 'd-flex gap-1 justify-content-end align-items-center flex-wrap']) ?>
                            <?= Html::hiddenInput('branch', $it['branch_id']) ?><?= Html::hiddenInput('doc', $it['doc_id']) ?><?= Html::hiddenInput('name', $it['name']) ?>
                            <?= Html::dropDownList('doc_type', isset($types['other']) ? 'other' : array_key_first($types), $types, ['class' => 'form-select form-select-sm', 'style' => 'width:auto']) ?>
                            <?= Html::input('date', 'doc_date', substr((string) $it['date'], 0, 10) ?: date('Y-m-d'), ['class' => 'form-control form-control-sm', 'style' => 'width:auto', 'required' => true]) ?>
                            <?= Html::submitButton(Yii::t('medadmin', 'Взять'), ['class' => 'btn btn-primary btn-sm']) ?>
                        <?= Html::endForm() ?>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
<?php endif; ?>
