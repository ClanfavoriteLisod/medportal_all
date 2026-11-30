<?php
// namespace backend\views\staff-identifier

use yii\helpers\Html;
use yii\bootstrap5\ActiveForm;

/** @var yii\web\View $this */
/** @var common\models\StaffBranchId $model */
/** @var common\models\StaffBranchId[] $rows */
/** @var array<int,string> $users */
/** @var array<int,string> $branches */

$this->title = 'Идентификаторы сотрудников в МИС';
$this->params['breadcrumbs'][] = $this->title;
?>
<div class="staff-identifier-index">

    <h1><?= Html::encode($this->title) ?></h1>
    <p class="text-muted">
        По этим идентификаторам ответственный администратор из МИС (главной клиники и филиала) сопоставляется с учётной записью
        сотрудника (А-20, А-21). У сотрудника — по одному идентификатору на подразделение.
    </p>

    <?php if (Yii::$app->session->hasFlash('success')): ?>
        <div class="alert alert-success"><?= Html::encode(Yii::$app->session->getFlash('success')) ?></div>
    <?php endif; ?>

    <div class="card mb-4">
        <div class="card-body">
            <?php $form = ActiveForm::begin(); ?>
            <div class="row g-3 align-items-end">
                <div class="col-md-4"><?= $form->field($model, 'user_id')->dropDownList($users, ['prompt' => '— выберите —']) ?></div>
                <div class="col-md-3"><?= $form->field($model, 'branch_id')->dropDownList($branches, ['prompt' => '— выберите —']) ?></div>
                <div class="col-md-3"><?= $form->field($model, 'mis_staff_id')->textInput(['maxlength' => true]) ?></div>
                <div class="col-md-2 mb-3"><?= Html::submitButton('Сохранить', ['class' => 'btn btn-primary']) ?></div>
            </div>
            <?php ActiveForm::end(); ?>
        </div>
    </div>

    <div class="card">
        <div class="card-body p-0">
            <table class="table table-striped table-sm mb-0">
                <thead>
                <tr>
                    <th class="ps-3">Сотрудник</th>
                    <th>Подразделение</th>
                    <th>Идентификатор в МИС</th>
                    <th class="pe-3"></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $row): ?>
                    <tr>
                        <td class="ps-3"><?= Html::encode($row->user->displayName) ?> <span class="text-muted">(<?= Html::encode($row->user->username) ?>)</span></td>
                        <td><?= Html::encode($row->branch->name) ?></td>
                        <td><code><?= Html::encode($row->mis_staff_id) ?></code></td>
                        <td class="pe-3">
                            <?= Html::beginForm(['delete', 'id' => $row->id], 'post', ['class' => 'd-inline']) ?>
                            <?= Html::submitButton('Удалить', ['class' => 'btn btn-link btn-sm text-danger p-0', 'data-confirm' => 'Удалить идентификатор?']) ?>
                            <?= Html::endForm() ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (empty($rows)): ?>
                    <tr><td colspan="4" class="ps-3 text-muted">Пока ничего не заведено.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
