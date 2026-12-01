<?php
// namespace backend\views\user-access

use common\modules\ModuleRegistry;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var common\models\User $user */
/** @var string[] $roles роли пользователя */
/** @var array<string,common\models\AccessGroup> $groups роль => группа */
/** @var array $grants личные права (access_grant) */
/** @var array<string,array<string,string>> $permissions модуль => [право => подпись] */

$this->title = $user->username;
$this->params['breadcrumbs'][] = ['label' => 'Права пользователей', 'url' => ['index']];
$this->params['breadcrumbs'][] = $this->title;

$options = [];
foreach ($permissions as $moduleId => $list) {
    $label = $moduleId === '' ? 'Общие' : (ModuleRegistry::get($moduleId)?->title() ?? $moduleId);
    foreach ($list as $name => $title) {
        $options[$label][$name] = $title . ' (' . $name . ')';
    }
}
?>
<div class="user-access-view">
    <h1><?= Html::encode($this->title) ?> <span class="fs-5 text-muted"><?= Html::encode((string) ($user->displayName ?? '')) ?></span></h1>

    <?php foreach (['success', 'danger'] as $type): ?>
        <?php if (Yii::$app->session->hasFlash($type)): ?>
            <div class="alert alert-<?= $type ?>"><?= Html::encode(Yii::$app->session->getFlash($type)) ?></div>
        <?php endif; ?>
    <?php endforeach; ?>

    <h2 class="h5">Группы</h2>
    <?php if ($roles === []): ?>
        <p class="text-muted">Ни в одной.</p>
    <?php else: ?>
        <ul>
            <?php foreach ($roles as $r): ?>
                <li>
                    <?php if (isset($groups[$r])): ?>
                        <?= Html::a(Html::encode($groups[$r]->title), ['/access-group/update', 'id' => $groups[$r]->id]) ?>
                        <span class="small text-muted"><?= $groups[$r]->dns() !== [] ? 'из каталога' : 'вручную' ?></span>
                    <?php else: ?>
                        <code><?= Html::encode($r) ?></code> <span class="small text-muted">роль без группы</span>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
        <p class="small text-muted">Группы каталога меняются в каталоге; ручные — Администрирование → Пользователи.</p>
    <?php endif; ?>

    <h2 class="h5">Личные права</h2>
    <div class="card mb-3"><div class="card-body p-0">
        <table class="table table-sm mb-0 align-middle">
            <tbody>
            <?php foreach ($grants as $g): ?>
                <tr>
                    <td class="ps-3"><code><?= Html::encode($g['item_name']) ?></code></td>
                    <td class="small"><?= Html::encode((string) $g['note']) ?></td>
                    <td class="small text-muted"><?= Html::encode(date('Y-m-d', (int) $g['granted_at'])) ?></td>
                    <td class="pe-3 text-end">
                        <?= Html::beginForm(['revoke', 'id' => $user->id], 'post', ['class' => 'd-inline']) ?>
                        <?= Html::hiddenInput('permission', $g['item_name']) ?>
                        <?= Html::submitButton('Снять', ['class' => 'btn btn-outline-danger btn-sm']) ?>
                        <?= Html::endForm() ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if ($grants === []): ?>
                <tr><td class="ps-3 text-muted">Нет.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div></div>

    <div class="card"><div class="card-body">
        <?= Html::beginForm(['grant', 'id' => $user->id], 'post', ['class' => 'row g-2 align-items-end']) ?>
        <div class="col-md-5">
            <label class="form-label">Право</label>
            <?= Html::dropDownList('permission', null, $options, ['class' => 'form-select', 'prompt' => '— выберите —', 'required' => true]) ?>
        </div>
        <div class="col-md-5">
            <label class="form-label">Зачем (необязательно)</label>
            <?= Html::textInput('note', '', ['class' => 'form-control', 'maxlength' => 255]) ?>
        </div>
        <div class="col-md-2">
            <?= Html::submitButton('Выдать', ['class' => 'btn btn-primary w-100']) ?>
        </div>
        <?= Html::endForm() ?>
    </div></div>
</div>
