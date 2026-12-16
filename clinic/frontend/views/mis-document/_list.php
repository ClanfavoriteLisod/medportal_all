<?php
// namespace frontend\views\mis-document

use Medportal\Mis\Document\Models\Item;
use frontend\components\Cabinet;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var common\models\Patient $patient */
/** @var list<array> $docs документы МИС (FinderInterface::documents + branch_id, branch, item, can_take, type; Medportal\Mis\Document\Actions::list) */
/** @var string[] $errors */

$canTake = Cabinet::can('mis-document/take');
$types = \Medportal\Documents\View::types();
$statusLabel = ['APR' => Yii::t('medadmin', 'утверждён'), 'PND' => Yii::t('medadmin', 'ждёт утверждения'), 'REJ' => Yii::t('medadmin', 'отклонён')];
?>
<?php foreach ($errors as $err): ?>
    <div class="alert alert-warning small"><?= Yii::t('medadmin', 'МИС недоступна: {error}', ['error' => Html::encode($err)]) ?></div>
<?php endforeach; ?>
<?php if ($docs === []): ?>
    <p class="text-muted mb-0"><?= Yii::t('medadmin', 'В МИС нет документов этого пациента.') ?></p>
<?php else: ?>
    <?php
    // по умолчанию — только те, что можно взять сейчас (настройки «Кнопка «Взять»», неподтверждённые; уже взятые — нет); остальные — по галочке
    $shown = static fn (array $it) => $it['can_take'] && ($it['item'] === null || !in_array($it['item']->state, [Item::TAKEN, Item::DELETED], true));
    $hiddenCount = count(array_filter($docs, static fn ($it) => !$shown($it)));
    ?>
    <div class="small text-muted mb-2"><?= Yii::t('medadmin', 'Документы пациента в МИС. «Открыть» — PDF так, как МИС отправляет на почту; «Взять» — в карточку пациента (пациенту не показывается сам; файл у нас не хранится — собирается из МИС при открытии и публикации).') ?></div>
    <div class="d-flex gap-2 align-items-center mb-2" id="mis-docs-filter">
        <input type="search" class="form-control form-control-sm" placeholder="<?= Html::encode(Yii::t('medadmin', 'поиск по названию')) ?>" style="max-width:18rem">
        <label class="small text-nowrap"><input type="checkbox" class="form-check-input" data-filter="sent"> <?= Yii::t('medadmin', 'только отправленные пациенту') ?></label>
        <?php if ($hiddenCount > 0): ?>
            <label class="small text-nowrap" title="<?= Html::encode(Yii::t('medadmin', 'Уже взятые в карточку и документы, которые взять нельзя: закрыты или не подтверждены в МИС (настройки модуля «Документы из МИС»)')) ?>"><input type="checkbox" class="form-check-input" data-filter="all"> <?= Yii::t('medadmin', 'показать все (ещё {n})', ['n' => $hiddenCount]) ?></label>
        <?php endif; ?>
        <span class="small text-muted ms-auto"><?= Yii::t('medadmin', 'документов: {n}', ['n' => count($docs) - $hiddenCount]) ?></span>
    </div>
    <div class="table-responsive" data-mis-docs-table style="max-height:60vh;overflow:auto"><table class="table table-sm align-middle mb-0">
        <thead><tr><th><?= Yii::t('medadmin', 'Документ') ?></th><th><?= Yii::t('medadmin', 'Дата') ?></th><th><?= Yii::t('medadmin', 'Отправлен') ?></th><th></th></tr></thead>
        <tbody>
        <?php foreach ($docs as $it): /** @var Item|null $item */ $item = $it['item']; ?>
            <tr data-name="<?= Html::encode(mb_strtolower($it['title'])) ?>" data-sent="<?= $it['sent'] ? '1' : '' ?>" data-extra="<?= $shown($it) ? '' : '1' ?>"<?= $shown($it) ? '' : ' hidden' ?>>
                <td>
                    <?= Html::a(Html::encode($it['title']), ['mis-document/open', 'patientId' => $patient->id, 'branch' => $it['branch_id'], 'doc' => $it['doc_id']], ['target' => '_blank', 'rel' => 'noopener', 'title' => Yii::t('medadmin', 'Открыть документ МИС')]) ?>
                    <?= $it['forbidden'] ? ' <span class="badge text-bg-warning">' . Yii::t('medadmin', 'закрыт в МИС') . '</span>' : '' ?>
                    <?= isset($statusLabel[$it['status']]) ? ' <span class="badge text-bg-light border">' . Html::encode($statusLabel[$it['status']]) . '</span>' : '' ?>
                    <div class="small text-muted"><?= Html::encode($it['branch']) ?> · № <?= (int) $it['doc_id'] ?><?= $it['author'] !== '' ? ' · ' . Html::encode($it['author']) : '' ?>
                        · <a href="#" data-mis-history="<?= Html::encode(\yii\helpers\Url::to(['mis-document/history', 'patientId' => $patient->id, 'branch' => $it['branch_id'], 'doc' => $it['doc_id']])) ?>"><?= Yii::t('medadmin', 'История в МИС') ?></a></div>
                    <div class="small" data-mis-history-box hidden></div>
                </td>
                <td class="small text-nowrap"><?= Html::encode((string) $it['date']) ?></td>
                <td class="small"><?= $it['sent'] ? Html::encode((string) ($it['sent_at'] ?? Yii::t('medadmin', 'да'))) : '<span class="text-muted">—</span>' ?><?= $it['emails'] !== [] ? '<div class="text-muted">' . Html::encode(implode(', ', $it['emails'])) . '</div>' : '' ?></td>
                <td class="text-end">
                    <?php if ($item !== null && $item->state === Item::TAKEN): ?>
                        <span class="badge text-bg-success"><?= $item->taken_by === 'auto' ? Yii::t('medadmin', 'в карточке (автоматически)') : Yii::t('medadmin', 'в карточке') ?></span>
                    <?php elseif ($item !== null && $item->state === Item::DELETED): ?>
                        <span class="badge text-bg-secondary"><?= Yii::t('medadmin', 'удалён из карточки (закрыт в МИС)') ?></span>
                    <?php else: ?>
                        <?php if ($item !== null && $item->state === Item::REMOVED): ?>
                            <div class="small text-muted mb-1"><?= Yii::t('medadmin', 'удалён сотрудником {date}', ['date' => $item->removed_at !== null ? date('d.m.Y H:i', (int) $item->removed_at) : '']) ?></div>
                        <?php endif; ?>
                        <?php if ($canTake && $it['can_take']): ?>
                        <?= Html::beginForm(['mis-document/take', 'patientId' => $patient->id], 'post', ['class' => 'd-flex gap-1 justify-content-end align-items-center flex-wrap']) ?>
                            <?= Html::hiddenInput('branch', $it['branch_id']) ?><?= Html::hiddenInput('doc', $it['doc_id']) ?>
                            <?= Html::dropDownList('type', $it['type'], $types, ['class' => 'form-select form-select-sm', 'style' => 'width:auto']) ?>
                            <?= Html::input('date', 'doc_date', substr((string) $it['date'], 0, 10) ?: date('Y-m-d'), ['class' => 'form-control form-control-sm', 'style' => 'width:auto', 'required' => true]) ?>
                            <?= Html::submitButton(Yii::t('medadmin', 'Взять'), ['class' => 'btn btn-primary btn-sm']) ?>
                        <?= Html::endForm() ?>
                        <?php endif; ?>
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
    var q = box.querySelector('input[type=search]'), only = box.querySelector('[data-filter=sent]'), all = box.querySelector('[data-filter=all]');
    function apply() {
        var t = q.value.trim().toLowerCase();
        box.parentNode.querySelectorAll('tr[data-name]').forEach(function (tr) {
            tr.hidden = (t !== '' && tr.getAttribute('data-name').indexOf(t) < 0) || (only.checked && !tr.getAttribute('data-sent'))
                || (!(all && all.checked) && tr.getAttribute('data-extra'));
        });
    }
    // обработчик — на таблице этого списка: окно открывают много раз, а контейнер окна один (обработчик на нём срабатывал бы по разу за каждое открытие)
    box.parentNode.querySelector('[data-mis-docs-table]').addEventListener('click', function (e) {
        var a = e.target.closest('[data-mis-history]');
        if (!a) { return; }
        e.preventDefault();
        var out = a.closest('td').querySelector('[data-mis-history-box]');
        if (!out.hidden) { out.hidden = true; return; }
        out.hidden = false;
        out.textContent = '…';
        fetch(a.getAttribute('data-mis-history'), {credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}})
            .then(function (r) { return r.text().then(function (t) { return {ok: r.ok, t: t}; }); })
            .then(function (x) { if (x.ok) { out.innerHTML = x.t; } else { out.textContent = x.t.replace(/<[^>]+>/g, ' ').slice(0, 300); } });
    });
    q.addEventListener('input', apply);
    only.addEventListener('change', apply);
    if (all) { all.addEventListener('change', apply); }
})();
</script>
