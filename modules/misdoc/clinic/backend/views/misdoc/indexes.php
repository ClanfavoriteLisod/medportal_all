<?php
// namespace backend\views\misdoc

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var common\models\Branch $branch */
/** @var array<int, array{table: string, column: string, why: string, indexes: string[]}>|null $report */
/** @var string|null $error */

$this->title = 'Индексы МИС — ' . $branch->name;
$this->params['breadcrumbs'][] = ['label' => 'Документы из МИС', 'url' => ['index', 'branch' => $branch->id]];
$this->params['breadcrumbs'][] = 'Индексы МИС';
?>
<div class="misdoc-indexes">
    <h1 class="h3"><?= Html::encode($this->title) ?></h1>
    <p class="text-muted small">
        Только проверка: база МИС не наша, индексы мы не создаём. Без индекса запросы модуля к этой колонке читают таблицу целиком —
        это можно передать администратору МИС. Считается индекс, у которого эта колонка первая.
    </p>
    <?php if ($error !== null): ?>
        <div class="alert alert-danger">МИС недоступна: <?= Html::encode($error) ?></div>
    <?php elseif ($report === null): ?>
        <div class="alert alert-secondary">Для этого типа МИС проверка индексов не сделана.</div>
    <?php else: ?>
        <table class="table table-sm align-middle w-auto">
            <thead><tr><th>Таблица</th><th>Колонка</th><th>Индекс</th><th>Зачем модулю</th></tr></thead>
            <tbody>
            <?php foreach ($report as $r): ?>
                <tr>
                    <td><code>dbo.<?= Html::encode($r['table']) ?></code></td>
                    <td><code><?= Html::encode($r['column']) ?></code></td>
                    <td><?= $r['indexes'] === [] ? '<span class="badge text-bg-warning">нет</span>' : '<span class="badge text-bg-success">есть</span> <span class="small text-muted">' . Html::encode(implode(', ', $r['indexes'])) . '</span>' ?></td>
                    <td class="small"><?= Html::encode($r['why']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
    <?= Html::a('Назад', ['index', 'branch' => $branch->id], ['class' => 'btn btn-outline-secondary btn-sm']) ?>
</div>
