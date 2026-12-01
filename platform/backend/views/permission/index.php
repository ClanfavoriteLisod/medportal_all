<?php
// namespace backend\views\permission

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var array $rows строки: permission (Item), roles (string[]), protected */

$this->title = 'Права';
$this->params['breadcrumbs'][] = $this->title;
?>
<div class="permission-index">

    <h1><?= Html::encode($this->title) ?></h1>

    <div class="alert alert-info">
        Право что-то ограничивает только тогда, когда на него ссылается код —
        <code>'roles' => ['имяПрава']</code> в <code>AccessControl</code> или
        <code>Yii::$app->user->can('имяПрава')</code>. Встроенные:
        <strong>manageSystem</strong> — весь Backend, <strong>accessFrontend</strong> — Frontend.
        Новое право само по себе ничего не закроет и не откроет, пока его не подключат в контроллере.
    </div>

    <p><?= Html::a('Добавить право', ['create'], ['class' => 'btn btn-success']) ?></p>

    <div class="card">
        <div class="card-body p-0">
            <table class="table table-striped table-sm mb-0">
                <thead>
                <tr>
                    <th class="ps-3">Право</th>
                    <th>Описание</th>
                    <th>В ролях</th>
                    <th class="pe-3"></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $row): ?>
                    <?php $permission = $row['permission']; ?>
                    <tr>
                        <td class="ps-3">
                            <strong><?= Html::encode($permission->name) ?></strong>
                            <?php if ($row['protected']): ?>
                                <span class="badge bg-light text-dark" title="Встроенное: нельзя переименовать и удалить">встроенное</span>
                            <?php endif; ?>
                        </td>
                        <td><?= Html::encode($permission->description) ?></td>
                        <td>
                            <?php foreach ($row['roles'] as $roleName): ?>
                                <span class="badge bg-secondary"><?= Html::encode($roleName) ?></span>
                            <?php endforeach; ?>
                            <?php if (empty($row['roles'])): ?>
                                <span class="text-muted">—</span>
                            <?php endif; ?>
                        </td>
                        <td class="pe-3">
                            <?= Html::a('Изменить', ['update', 'name' => $permission->name]) ?>
                            <?php if (!$row['protected']): ?>
                                <?= Html::a('Удалить', ['delete', 'name' => $permission->name], [
                                    'class' => 'text-danger ms-2',
                                    'data-method' => 'post',
                                    'data-confirm' => 'Удалить это право (и убрать из всех ролей)?',
                                ]) ?>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (empty($rows)): ?>
                    <tr><td colspan="4" class="text-muted ps-3">Прав пока нет — выполните <code>php yii rbac/init</code>.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

</div>
