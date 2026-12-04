<?php
// namespace backend\views\ops

use common\components\ops\JobRunner;
use common\models\SystemJob;
use yii\helpers\Html;
use yii\helpers\Url;

/** @var yii\web\View $this */
/** @var SystemJob $job */

$types = JobRunner::handlers();
$title = isset($types[$job->type]) ? (new $types[$job->type]())->title() : $job->type;
$this->title = 'Заявка #' . $job->id . ': ' . $title;
$this->params['breadcrumbs'][] = ['label' => 'Задания', 'url' => ['index']];
$this->params['breadcrumbs'][] = '#' . $job->id;
?>
<div class="ops-view" data-poll="<?= Html::encode(Url::to(['poll', 'id' => $job->id])) ?>" data-finished="<?= $job->isFinished() ? '1' : '0' ?>">
    <h1 class="h4"><?= Html::encode($this->title) ?></h1>
    <p>
        <span class="badge text-bg-<?= $job->statusTone() ?>" id="ops-status"><?= Html::encode(SystemJob::statusLabels()[$job->status] ?? $job->status) ?></span>
        <span class="text-muted small" id="ops-step"><?= Html::encode((string) $job->step) ?></span>
        <span class="text-danger small d-none" id="ops-dead">Исполнитель не отвечает — проверьте службу (см. «Задания»).</span>
    </p>
    <div class="small text-muted mb-2">Поставил: <?= Html::encode($job->creator?->username ?? '—') ?>, <?= Html::encode(date('d.m.Y H:i:s', (int) $job->created_at)) ?>
        <?= $job->started_at ? ' · начата ' . Html::encode(date('H:i:s', (int) $job->started_at)) : '' ?><?= $job->finished_at ? ' · закончена ' . Html::encode(date('H:i:s', (int) $job->finished_at)) : '' ?></div>
    <pre class="border rounded p-2 bg-light small" style="max-height:60vh;overflow:auto;white-space:pre-wrap" id="ops-log"><?= Html::encode((string) $job->log) ?></pre>
    <?= Html::a('← Все задания', ['index'], ['class' => 'btn btn-outline-secondary btn-sm']) ?>
</div>
<?php
$this->registerJs(<<<'JS'
(function () {
  var box = document.querySelector('.ops-view');
  if (!box || box.dataset.finished === '1') { return; }
  var log = document.getElementById('ops-log');
  function tick() {
    fetch(box.dataset.poll, { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (d) {
      var st = document.getElementById('ops-status');
      st.textContent = d.label; st.className = 'badge text-bg-' + d.tone;
      document.getElementById('ops-step').textContent = d.step;
      document.getElementById('ops-dead').classList.toggle('d-none', d.alive || d.finished);
      var bottom = log.scrollTop + log.clientHeight >= log.scrollHeight - 20;
      log.textContent = d.log;
      if (bottom) { log.scrollTop = log.scrollHeight; }
      if (!d.finished) { setTimeout(tick, 2000); }
    }).catch(function () { setTimeout(tick, 5000); });
  }
  setTimeout(tick, 1000);
})();
JS);
