<?php
// namespace backend\views\role

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var array $rows строки: role (Item), permissions (string[]), usersCount, protected */

$this->title = 'Роли';
$this->params['breadcrumbs'][] = $this->title;
?>
<div class="role-index">

    <h1><?= Html::encode($this->title) ?></h1>

    <p><?= Html::a('Добавить роль', ['create'], ['class' => 'btn btn-success']) ?></p>

    <div class="card">
        <div class="card-body p-0">
            <table class="table table-striped table-sm mb-0">
                <thead>
                <tr>
                    <th class="ps-3">Роль</th>
                    <th>Описание</th>
                    <th>Права</th>
                    <th>Пользователей</th>
                    <th class="pe-3"></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $row): ?>
                    <?php $role = $row['role']; ?>
                    <tr>
                        <td class="ps-3">
                            <strong><?= Html::encode($role->name) ?></strong>
                            <?php if ($row['protected']): ?>
                                <span class="badge bg-light text-dark" title="Встроенная: нельзя переименовать и удалить">встроенная</span>
                            <?php endif; ?>
                        </td>
                        <td><?= Html::encode($role->description) ?></td>
                        <td>
                            <?php foreach ($row['permissions'] as $permissionName): ?>
                                <span class="badge bg-secondary"><?= Html::encode($permissionName) ?></span>
                            <?php endforeach; ?>
                            <?php if (empty($row['permissions'])): ?>
                                <span class="text-muted">—</span>
                            <?php endif; ?>
                        </td>
                        <td><?= (int) $row['usersCount'] ?></td>
                        <td class="pe-3">
                            <?= Html::a('Изменить', ['update', 'name' => $role->name]) ?>
                            <?php if (!$row['protected']): ?>
                                <?= Html::a('Удалить', ['delete', 'name' => $role->name], [
                                    'class' => 'text-danger ms-2',
                                    'data-method' => 'post',
                                    'data-confirm' => 'Удалить эту роль?',
                                ]) ?>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (empty($rows)): ?>
                    <tr><td colspan="5" class="text-muted ps-3">Ролей пока нет — выполните <code>php yii rbac/init</code>.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

</div>
