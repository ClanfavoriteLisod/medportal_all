<?php
// namespace backend\views\staff-notice

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var list<array{id:int,name:string,username:string,audiences:list<string>,default:string,own:int,total:int,email:?string}> $rows */
/** @var array<string,string> $channels код => подпись */
/** @var int $unread */
/** @var int $me */
/** @var bool $emailGlobal */

$this->title = 'Настройки уведомлений';
$this->params['breadcrumbs'][] = ['label' => 'Уведомления', 'url' => ['index']];
$this->params['breadcrumbs'][] = $this->title;
$aud = ['it' => 'IT', 'medadmin' => 'мед.администратор'];
?>
<div class="staff-notice-settings">
    <h1><?= Html::encode($this->title) ?></h1>
    <?= $this->render('_tabs', ['active' => 'settings', 'unread' => $unread]) ?>
    <p class="text-muted">
        Куда присылать уведомления каждому сотруднику: на портале, на почту (адрес берётся из каталога LDAP), везде или никуда. Общее правило — «по умолчанию»,
        для отдельных видов уведомлений его можно переопределить. Здесь администратор меняет настройки любого сотрудника, а не только свои.
        <?php if (!$emailGlobal): ?><br><span class="text-warning">Письма об уведомлениях в системе выключены («Настройки системы» → «Уведомления сотрудникам»): выбор «на почту» пока ничего не отправит.</span><?php endif; ?>
    </p>

    <?= Html::beginForm(['bulk'], 'post') ?>
    <div class="card mb-3"><div class="card-body p-0">
        <table class="table table-sm align-middle mb-0">
            <thead><tr>
                <th style="width:2rem"><input type="checkbox" class="form-check-input" onclick="document.querySelectorAll('.sn-pick').forEach(function (c) { c.checked = this.checked; }, this)"></th>
                <th>Сотрудник</th><th>Получает</th><th>Почта</th><th>По умолчанию</th><th>Свои по видам</th><th></th>
            </tr></thead>
            <tbody>
            <?php foreach ($rows as $r): ?>
                <tr>
                    <td><?= Html::checkbox('ids[]', false, ['value' => $r['id'], 'class' => 'form-check-input sn-pick']) ?></td>
                    <td><?= Html::encode($r['name'] !== '' ? $r['name'] : $r['username']) ?> <span class="text-muted small"><?= Html::encode($r['username']) ?></span><?= $r['id'] === $me ? ' <span class="badge text-bg-light">это вы</span>' : '' ?></td>
                    <td class="small"><?= Html::encode(implode(', ', array_map(static fn (string $a): string => $aud[$a] ?? $a, $r['audiences']))) ?></td>
                    <td class="small"><?= $r['email'] !== null ? Html::encode($r['email']) : '<span class="text-warning">не найдена в LDAP</span>' ?></td>
                    <td><?= Html::encode($channels[$r['default']] ?? $r['default']) ?></td>
                    <td class="small"><?= $r['own'] > 0 ? (int) $r['own'] . ' из ' . (int) $r['total'] : '<span class="text-muted">нет</span>' ?></td>
                    <td class="text-end"><?= Html::a('Изменить', ['user', 'id' => $r['id']], ['class' => 'btn btn-sm btn-outline-primary']) ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if ($rows === []): ?><tr><td colspan="7" class="text-muted p-3">Нет сотрудников с правами мед.администратора или администратора системы.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div></div>
    <div class="d-flex align-items-center gap-2">
        <span class="small text-muted">Отмеченным установить по умолчанию:</span>
        <?= Html::dropDownList('channel', '', ['' => '— выберите —'] + $channels, ['class' => 'form-select form-select-sm w-auto']) ?>
        <?= Html::submitButton('Применить', ['class' => 'btn btn-sm btn-outline-primary']) ?>
        <span class="small text-muted">Личные настройки по видам при этом не меняются.</span>
    </div>
    <?= Html::endForm() ?>
</div>
