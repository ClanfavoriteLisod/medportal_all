<?php
// namespace backend\views\worker-status

use common\components\worker\WorkerJobList;
use yii\helpers\Html;

/** @var array<int,array<string,mixed>> $items */
/** @var string $worker */
/** @var string $filter */
/** @var int $page */
/** @var int $perPage */
/** @var int $total */
/** @var int $now */

$pages = max(1, (int) ceil($total / $perPage));
$from = $total === 0 ? 0 : ($page - 1) * $perPage + 1;
$to = min($total, $page * $perPage);
?>
<div class="ws-hist-bar">
    <?php foreach (WorkerJobList::FILTERS as $code => $label): ?>
        <button type="button" class="btn btn-sm <?= $filter === $code ? 'btn-primary' : 'btn-outline-secondary' ?> ws-hist-go" data-filter="<?= Html::encode($code) ?>" data-page="1"><?= Html::encode($label) ?></button>
    <?php endforeach; ?>
    <span class="ms-auto small text-muted"><?= $total === 0 ? 'Заданий нет' : 'Показано ' . $from . '–' . $to . ' из ' . $total ?></span>
</div>
<?= $this->render('_jobs', ['items' => $items, 'name' => $worker, 'now' => $now]) ?>
<?php if ($pages > 1): ?>
    <div class="ws-hist-pager">
        <button type="button" class="btn btn-sm btn-outline-secondary ws-hist-go" data-filter="<?= Html::encode($filter) ?>" data-page="<?= $page - 1 ?>"<?= $page <= 1 ? ' disabled' : '' ?>>← Новее</button>
        <span class="small text-muted">страница <?= (int) $page ?> из <?= (int) $pages ?></span>
        <button type="button" class="btn btn-sm btn-outline-secondary ws-hist-go" data-filter="<?= Html::encode($filter) ?>" data-page="<?= $page + 1 ?>"<?= $page >= $pages ? ' disabled' : '' ?>>Старее →</button>
    </div>
<?php endif; ?>
