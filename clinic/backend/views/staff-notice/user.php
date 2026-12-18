<?php
// namespace backend\views\staff-notice

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var \Medportal\Core\Models\User $user */
/** @var array{default:string,channels:array<string,string>,kinds:list<array>,email:?string,email_global:bool} $prefs */
/** @var int $unread */
/** @var bool $self правит свои настройки */

$name = $user->displayName !== '' ? $user->displayName : $user->username;
$this->title = 'Уведомления: ' . $name;
$this->params['breadcrumbs'][] = ['label' => 'Уведомления', 'url' => ['index']];
$this->params['breadcrumbs'][] = ['label' => 'Настройки', 'url' => ['settings']];
$this->params['breadcrumbs'][] = $name;
?>
<div class="staff-notice-user">
    <h1><?= Html::encode($this->title) ?> <span class="text-muted fs-6"><?= Html::encode($user->username) ?><?= $self ? ' · это вы' : '' ?></span></h1>
    <?= $this->render('_tabs', ['active' => 'settings', 'unread' => $unread]) ?>

    <div class="card"><div class="card-body">
        <?php if (!$prefs['email_global']): ?>
            <p class="text-muted small">Письма об уведомлениях в системе выключены.</p>
        <?php elseif ($prefs['email'] === null): ?>
            <p class="text-warning small">Адрес почты этого сотрудника в каталоге (LDAP) не найден, поэтому письма ему не приходят.</p>
        <?php else: ?>
            <p class="text-muted small">Адрес для писем: <?= Html::encode($prefs['email']) ?></p>
        <?php endif; ?>
        <?= Html::beginForm(['user', 'id' => $user->id], 'post') ?>
        <table class="table table-sm align-middle mb-3">
            <tbody>
            <tr>
                <th>По умолчанию</th>
                <td><?= Html::dropDownList('default', $prefs['default'], $prefs['channels'], ['class' => 'form-select form-select-sm']) ?></td>
            </tr>
            <?php foreach ($prefs['kinds'] as $k): ?>
                <tr>
                    <td><?= Html::encode($k['title']) ?></td>
                    <td><?= Html::dropDownList('kinds[' . $k['kind'] . ']', $k['channel'], ['' => '— как по умолчанию —'] + $prefs['channels'], ['class' => 'form-select form-select-sm']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?= Html::submitButton('Сохранить', ['class' => 'btn btn-sm btn-outline-primary']) ?>
        <?= Html::a('К списку', ['settings'], ['class' => 'btn btn-sm btn-outline-secondary']) ?>
        <?= Html::endForm() ?>
    </div></div>
</div>
