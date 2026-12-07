<?php
// namespace frontend\modules\medadmin\views\mis-doc

use common\components\mis\MisDocParts;
use common\models\MisDocPart;
use common\models\PatientDocument;
use frontend\modules\medadmin\Module;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var common\models\Patient $patient */
/** @var array{items: list<array>, errors: string[]} $data MisDocuments::listFor() */

$canTake = Module::can('mis-doc/take');
$types = PatientDocument::typeLabels();
// шапки и подвалы, загруженные из МИС (backend «Шапки документов МИС»), по подразделениям
$parts = [];
foreach (array_unique(array_column($data['items'], 'branch_id')) as $b) {
    $parts[$b] = [
        'header' => [0 => Yii::t('medadmin', 'без шапки')] + MisDocParts::options((int) $b, MisDocPart::HEADER),
        'footer' => [0 => Yii::t('medadmin', 'без подвала')] + MisDocParts::options((int) $b, MisDocPart::FOOTER),
    ];
}
?>
<?php foreach ($data['errors'] as $err): ?>
    <div class="alert alert-warning small"><?= Yii::t('medadmin', 'МИС недоступна: {error}', ['error' => Html::encode($err)]) ?></div>
<?php endforeach; ?>
<?php if ($data['items'] === []): ?>
    <p class="text-muted mb-0"><?= Yii::t('medadmin', 'В МИС нет документов этого пациента.') ?></p>
<?php else: ?>
    <div class="small text-muted mb-2"><?= Yii::t('medadmin', 'Документы пациента в МИС. «Взять» — PDF в карточку пациента (не публикуется сам).') ?></div>
    <div class="d-flex gap-2 align-items-center mb-2" id="mis-docs-filter">
        <input type="search" class="form-control form-control-sm" placeholder="<?= Html::encode(Yii::t('medadmin', 'поиск по названию')) ?>" style="max-width:18rem">
        <label class="small text-nowrap"><input type="checkbox" class="form-check-input"> <?= Yii::t('medadmin', 'только отправленные пациенту') ?></label>
        <span class="small text-muted ms-auto"><?= Yii::t('medadmin', 'документов: {n}', ['n' => count($data['items'])]) ?></span>
    </div>
    <div class="table-responsive" style="max-height:60vh;overflow:auto"><table class="table table-sm align-middle mb-0">
        <thead><tr><th><?= Yii::t('medadmin', 'Документ') ?></th><th><?= Yii::t('medadmin', 'Дата') ?></th><th><?= Yii::t('medadmin', 'Отправлен') ?></th><th></th></tr></thead>
        <tbody>
        <?php foreach ($data['items'] as $i => $it): [$hId, $fId] = MisDocParts::chosen((int) $it['branch_id'], (int) $it['template']); $p = $parts[$it['branch_id']]; ?>
            <tr data-name="<?= Html::encode(mb_strtolower($it['name'])) ?>" data-sent="<?= $it['sent'] ? '1' : '' ?>">
                <td>
                    <?= Html::a(Html::encode($it['name']), ['mis-doc/view', 'patientId' => $patient->id, 'branch' => $it['branch_id'], 'doc' => $it['doc_id']], ['target' => '_blank', 'rel' => 'noopener', 'class' => 'mis-doc-open', 'title' => Yii::t('medadmin', 'Открыть документ МИС')]) ?>
                    <?= $it['forbidden'] ? ' <span class="badge text-bg-warning">' . Yii::t('medadmin', 'закрыт в МИС') . '</span>' : '' ?>
                    <div class="small text-muted"><?= Html::encode($it['branch']) ?> · № <?= Html::encode($it['doc_id']) ?><?= $it['author'] !== '' ? ' · ' . Html::encode($it['author']) : '' ?></div>
                </td>
                <td class="small text-nowrap"><?= Html::encode((string) $it['date']) ?></td>
                <td class="small"><?= $it['sent'] ? Html::encode((string) ($it['sent_at'] ?? Yii::t('medadmin', 'да'))) : '<span class="text-muted">—</span>' ?><?= $it['emails'] !== [] ? '<div class="text-muted">' . Html::encode(implode(', ', $it['emails'])) . '</div>' : '' ?></td>
                <td class="text-end">
                    <?php if ($it['taken'] !== null): ?>
                        <span class="badge text-bg-success"><?= Yii::t('medadmin', 'в карточке') ?></span>
                    <?php elseif ($canTake): ?>
                        <?= Html::beginForm(['mis-doc/take', 'patientId' => $patient->id], 'post', ['class' => 'd-flex gap-1 justify-content-end align-items-center flex-wrap']) ?>
                            <?= Html::hiddenInput('branch', $it['branch_id']) ?><?= Html::hiddenInput('doc', $it['doc_id']) ?><?= Html::hiddenInput('name', $it['name']) ?>
                            <?= Html::dropDownList('doc_type', \common\components\mis\MisDocuments::guessType($it['name'], $types) ?? (isset($types['other']) ? 'other' : array_key_first($types)), $types, ['class' => 'form-select form-select-sm', 'style' => 'width:auto']) ?>
                            <?php if (count($p['header']) > 1 || count($p['footer']) > 1): ?>
                                <?= Html::dropDownList('header', isset($p['header'][$hId]) ? $hId : 0, $p['header'], ['class' => 'form-select form-select-sm mis-doc-part', 'style' => 'width:auto;max-width:11rem', 'title' => Yii::t('medadmin', 'Шапка документа')]) ?>
                                <?= Html::dropDownList('footer', isset($p['footer'][$fId]) ? $fId : 0, $p['footer'], ['class' => 'form-select form-select-sm mis-doc-part', 'style' => 'width:auto;max-width:11rem', 'title' => Yii::t('medadmin', 'Подвал документа')]) ?>
                            <?php endif; ?>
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
<script>
(function () {
    var box = document.getElementById('mis-docs-filter');
    if (!box) { return; }
    var q = box.querySelector('input[type=search]'), only = box.querySelector('input[type=checkbox]');
    function apply() {
        var t = q.value.trim().toLowerCase();
        box.parentNode.querySelectorAll('tr[data-name]').forEach(function (tr) {
            tr.hidden = (t !== '' && tr.getAttribute('data-name').indexOf(t) < 0) || (only.checked && !tr.getAttribute('data-sent'));
        });
    }
    q.addEventListener('input', apply);
    // выбранные шапка и подвал — и в ссылке «открыть», чтобы посмотреть до «Взять»
    box.parentNode.querySelectorAll('select.mis-doc-part').forEach(function (sel) {
        sel.addEventListener('change', function () {
            var tr = sel.closest('tr'), a = tr.querySelector('a.mis-doc-open'), f = sel.form;
            var u = new URL(a.href, location.href);
            u.searchParams.set('h', f.elements.header.value);
            u.searchParams.set('f', f.elements.footer.value);
            a.href = u.toString();
        });
    });
    only.addEventListener('change', apply);
})();
</script>
