<?php
// namespace backend\views\worker-status

use yii\helpers\Html;

/** «Убрать из списка» устаревший воркер (после отключения службы). @var string $name */
?>
<?= Html::beginForm(['/worker-status/forget'], 'post', ['class' => 'd-inline ms-1', 'onsubmit' => "return confirm('Службу уже отключили? Если она ещё включена, воркер появится в списке снова.')"]) ?>
<?= Html::hiddenInput('name', $name) ?>
<?= Html::submitButton('Убрать из списка', ['class' => 'btn btn-sm btn-outline-danger py-0', 'title' => 'Служба отключена — убрать запись о воркере']) ?>
<?= Html::endForm() ?>
