<?php
// namespace backend\views\access-group

use common\models\AccessGroup;
use yii\helpers\Html;
use yii\bootstrap5\ActiveForm;

/** @var yii\web\View $this */
/** @var AccessGroup $model */
/** @var string $q строка поиска по каталогу */
/** @var array<int,array{dn:string,cn:string,description:string}> $found */
/** @var string|null $searchError */

$this->title = 'Новая группа доступа';
$this->params['breadcrumbs'][] = ['label' => 'Группы доступа', 'url' => ['index']];
$this->params['breadcrumbs'][] = $this->title;
?>
<div class="access-group-create">
    <h1><?= Html::encode($this->title) ?></h1>

    <div class="card mb-3">
        <div class="card-header fw-semibold">Найти группу в каталоге</div>
        <div class="card-body">
            <?= Html::beginForm(['create'], 'get', ['class' => 'd-flex gap-2 mb-2']) ?>
            <?= Html::textInput('q', $q, ['class' => 'form-control', 'placeholder' => 'часть имени группы, например Endoscopy']) ?>
            <?= Html::submitButton('Найти', ['class' => 'btn btn-outline-primary']) ?>
            <?= Html::endForm() ?>
            <?php if ($searchError !== null): ?>
                <div class="alert alert-danger mb-0"><?= Html::encode($searchError) ?></div>
            <?php elseif ($q !== '' && $found === []): ?>
                <div class="text-muted">Ничего не найдено.</div>
            <?php endif; ?>
            <?php if ($found !== []): ?>
                <table class="table table-sm mb-0 align-middle">
                    <tbody>
                    <?php foreach ($found as $f): ?>
                        <tr>
                            <td><?= Html::encode($f['cn']) ?>
                                <div class="small text-muted text-break"><?= Html::encode($f['dn']) ?></div>
                                <?= $f['description'] !== '' ? '<div class="small">' . Html::encode($f['description']) . '</div>' : '' ?></td>
                            <td class="text-end"><?= Html::a('Выбрать', ['create', 'q' => $q, 'name' => $f['cn'], 'title' => $f['description'] !== '' ? $f['description'] : $f['cn'], 'dn' => $f['dn']], ['class' => 'btn btn-outline-secondary btn-sm']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    </div>

    <div class="card">
        <div class="card-body">
            <?php $form = ActiveForm::begin(['action' => ['create']]); ?>
            <?= $form->field($model, 'name')->hint('Имя роли RBAC; удобно — как группа каталога (G_Endoscopy_unit). После создания не меняется.') ?>
            <?= $form->field($model, 'title') ?>
            <?= $form->field($model, 'description')->textarea(['rows' => 2]) ?>
            <?= $form->field($model, 'dnText')->textarea(['rows' => 3])->hint('Пусто — роль выдаётся вручную. Полный DN или просто CN группы; несколько — по одной в строке.') ?>
            <?= Html::submitButton('Создать', ['class' => 'btn btn-primary']) ?>
            <?php ActiveForm::end(); ?>
        </div>
    </div>
</div>
