<?php
// namespace backend\views\access-group

use common\models\AccessGroup;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var AccessGroup[] $groups */
/** @var array<string,array{0:int,1:int}> $counts роль => [участников, прав] */
/** @var array<string,yii\rbac\Role> $loose роли RBAC без группы */

$this->title = 'Группы доступа';
$this->params['breadcrumbs'][] = $this->title;
?>
<div class="access-group-index">
    <div class="d-flex justify-content-between align-items-center mb-2">
        <h1 class="mb-0"><?= Html::encode($this->title) ?></h1>
        <?= Html::a('Добавить группу', ['create'], ['class' => 'btn btn-primary']) ?>
    </div>
    <p class="text-muted">
        Группа доступа — роль с набором прав. Если к ней привязана группа каталога (AD), сотрудники получают и теряют роль сами:
        при каждом входе и при импорте <code>php yii ldap-sync/import</code>. Без группы каталога роль выдаётся вручную
        (Администрирование → Пользователи). Дополнительные права одному сотруднику — «Права пользователей».
    </p>

    <?php foreach (['success', 'danger'] as $type): ?>
        <?php if (Yii::$app->session->hasFlash($type)): ?>
            <div class="alert alert-<?= $type ?>"><?= Html::encode(Yii::$app->session->getFlash($type)) ?></div>
        <?php endif; ?>
    <?php endforeach; ?>

    <div class="card mb-3">
        <div class="card-body p-0">
            <table class="table table-striped table-sm mb-0 align-middle">
                <thead><tr><th class="ps-3">Группа</th><th>Роль</th><th>Группы каталога</th><th>Участников</th><th>Прав</th><th class="pe-3"></th></tr></thead>
                <tbody>
                <?php foreach ($groups as $g): [$users, $perms] = $counts[$g->name]; ?>
                    <tr>
                        <td class="ps-3"><?= Html::encode($g->title) ?>
                            <?= $g->description ? '<div class="small text-muted">' . Html::encode($g->description) . '</div>' : '' ?></td>
                        <td><code><?= Html::encode($g->name) ?></code></td>
                        <td class="small text-break"><?= ($dns = $g->dns()) !== [] ? implode('<br>', array_map([Html::class, 'encode'], $dns)) : '<span class="text-muted">вручную</span>' ?></td>
                        <td><?= (int) $users ?></td>
                        <td><?= (int) $perms ?></td>
                        <td class="pe-3 text-end"><?= Html::a('Открыть', ['update', 'id' => $g->id], ['class' => 'btn btn-outline-secondary btn-sm']) ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($groups === []): ?>
                    <tr><td colspan="6" class="ps-3 text-muted">Групп пока нет.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <?php if ($loose !== []): ?>
        <div class="card">
            <div class="card-header fw-semibold">Роли без группы</div>
            <div class="card-body p-0">
                <table class="table table-sm mb-0 align-middle">
                    <tbody>
                    <?php foreach ($loose as $name => $role): ?>
                        <tr>
                            <td class="ps-3"><code><?= Html::encode($name) ?></code> <span class="text-muted"><?= Html::encode((string) $role->description) ?></span></td>
                            <td class="pe-3 text-end"><?= Html::a('Сделать группой', ['create', 'name' => $name, 'title' => (string) ($role->description ?: $name)], ['class' => 'btn btn-outline-secondary btn-sm']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>
</div>
