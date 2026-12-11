<?php
// namespace frontend\modules\medadmin\views\mis-doc

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var common\models\Patient $patient */
?>
<div class="mt-2">
    <button type="button" class="btn btn-outline-primary btn-sm" data-mis-docs="<?= Html::encode(\yii\helpers\Url::to(['mis-doc/list', 'patientId' => $patient->id])) ?>"><?= Yii::t('medadmin', 'Документы из МИС') ?></button>
    <dialog class="pv-dialog" id="mis-docs-dialog"><div class="pv-dialog-head"><h3 class="h6 mb-0"><?= Yii::t('medadmin', 'Документы из МИС') ?></h3>
        <button type="button" class="btn-close" data-pv-close aria-label="<?= Html::encode(Yii::t('medadmin', 'Закрыть')) ?>"></button></div>
        <div class="pv-dialog-form" id="mis-docs-body"></div></dialog>
</div>
<?php $this->registerJs(<<<'JS'
document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-mis-docs]');
    if (!b) { return; }
    var dlg = document.getElementById('mis-docs-dialog'), body = document.getElementById('mis-docs-body');
    body.innerHTML = '<div class="text-muted small">…</div>';
    if (dlg.showModal) { dlg.showModal(); } else { dlg.setAttribute('open', ''); }
    fetch(b.getAttribute('data-mis-docs'), {credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}})
        .then(function (r) { return r.text().then(function (t) { return {ok: r.ok, t: t}; }); })
        .then(function (x) {
            body.innerHTML = x.ok ? x.t : '<div class="alert alert-danger small">' + x.t.replace(/<[^>]+>/g, ' ').slice(0, 300) + '</div>';
            // innerHTML скрипты не запускает — фильтр списка подключаем заново
            body.querySelectorAll('script').forEach(function (old) { var n = document.createElement('script'); n.text = old.text; old.replaceWith(n); });
        })
        .catch(function (err) { body.textContent = String(err); });
});
JS); ?>
