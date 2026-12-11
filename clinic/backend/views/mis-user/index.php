<?php
// namespace backend\views\mis-user

use yii\bootstrap5\LinkPager;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var yii\data\ActiveDataProvider $provider */
/** @var array<int,string> $users */
/** @var array<int,string> $branches */
/** @var array<int,common\models\MisImportState> $states */
/** @var int|null $branch */
/** @var string $q */
/** @var string $show */

$this->title = 'Пользователи МИС';
$this->params['breadcrumbs'][] = $this->title;
?>
<div class="mis-user-index">

    <h1><?= Html::encode($this->title) ?></h1>
    <p class="text-muted">
        Справочник сотрудников МИС каждого подразделения; обновляется раз в сутки (<code>php yii mis/users</code>). Сопоставьте сотрудника МИС с учётной
        записью системы — и у пациентов, где он указан администратором, администратор подставится сам. Совпадения по логину сопоставляются автоматически. В колонке «Телефон для пациентов» вносится номер администратора: пациент видит его в своём кабинете как «номер вашего администратора» (если администратор указан в его карточке МИС).
    </p>

    <?php foreach (['success', 'danger'] as $type): ?>
        <?php if (Yii::$app->session->hasFlash($type)): ?>
            <div class="alert alert-<?= $type ?>"><?= Html::encode(Yii::$app->session->getFlash($type)) ?></div>
        <?php endif; ?>
    <?php endforeach; ?>

    <?php foreach ($branches as $id => $name): $s = $states[$id] ?? null; ?>
        <div class="small <?= $s && $s->users_error ? 'text-danger' : 'text-muted' ?>">
            <?= Html::encode($name) ?>: <?= $s && $s->users_synced_at ? 'обновлено ' . date('d.m.Y H:i', (int) $s->users_synced_at) . ', записей ' . (int) $s->users_count : 'ещё не загружалось' ?>
            <?= $s && $s->users_error ? ' — ошибка: ' . Html::encode(mb_strimwidth(\common\components\i18n\Tr::out($s->users_error), 0, 300, '…')) : '' ?>
        </div>
    <?php endforeach; ?>

    <?= Html::beginForm(['index'], 'get', ['class' => 'row g-2 my-3']) ?>
    <div class="col-md-3"><?= Html::dropDownList('branch', $branch, $branches, ['class' => 'form-select', 'prompt' => 'Все подразделения']) ?></div>
    <div class="col-md-3"><?= Html::dropDownList('show', $show, ['all' => 'Все', 'unlinked' => 'Не сопоставленные', 'linked' => 'Сопоставленные', 'inactive' => 'Выбывшие из МИС'], ['class' => 'form-select']) ?></div>
    <div class="col-md-4"><?= Html::textInput('q', $q, ['class' => 'form-control', 'placeholder' => 'ФИО, логин или ключ в МИС']) ?></div>
    <div class="col-md-2"><?= Html::submitButton('Найти', ['class' => 'btn btn-outline-secondary']) ?></div>
    <?= Html::endForm() ?>

    <div class="card">
        <div class="card-body p-0">
            <table class="table table-striped table-sm mb-0 align-middle">
                <thead>
                <tr>
                    <th class="ps-3">Сотрудник МИС</th>
                    <th>Подразделение</th>
                    <th>Ключ в МИС</th>
                    <th>Логин</th>
                    <th>Учётная запись системы</th>
                    <th class="pe-3">Телефон для пациентов</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($provider->getModels() as $m): ?>
                    <tr class="<?= $m->active ? '' : 'text-muted' ?>">
                        <td class="ps-3"><?= Html::encode($m->full_name) ?><?= $m->short_name && $m->short_name !== $m->full_name ? '<div class="small text-muted">' . Html::encode($m->short_name) . '</div>' : '' ?><?= $m->active ? '' : ' <span class="badge bg-secondary">выбыл из МИС</span>' ?></td>
                        <td><?= Html::encode($m->branch->name) ?></td>
                        <td><code><?= Html::encode($m->mis_id) ?></code></td>
                        <td><?= Html::encode($m->login ?? '—') ?></td>
                        <td>
                            <?php if ($m->staff !== null && $m->staff->user !== null): ?>
                                <?= Html::encode($m->staff->user->displayName) ?> <span class="text-muted">(<?= Html::encode($m->staff->user->username) ?>)</span>
                            <?php elseif ($m->active): ?>
                                <?= Html::beginForm(['link'], 'post', ['class' => 'd-flex gap-1']) ?>
                                <?= Html::hiddenInput('id', $m->id) ?>
                                <?= Html::dropDownList('user_id', null, $users, ['class' => 'form-select form-select-sm', 'prompt' => '— выберите —']) ?>
                                <?= Html::submitButton('Сопоставить', ['class' => 'btn btn-sm btn-outline-primary text-nowrap']) ?>
                                <?= Html::endForm() ?>
                            <?php else: ?>
                                —
                            <?php endif; ?>
                        </td>
                        <td class="pe-3">
                            <?= Html::beginForm(['phone'], 'post', ['class' => 'd-flex gap-1']) ?>
                            <?= Html::hiddenInput('id', $m->id) ?>
                            <?= Html::textInput('contact_phone', $m->contact_phone, ['class' => 'form-control form-control-sm', 'placeholder' => '+380501234567', 'style' => 'min-width:11rem']) ?>
                            <?= Html::submitButton('Сохранить', ['class' => 'btn btn-sm btn-outline-primary text-nowrap']) ?>
                            <?= Html::endForm() ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($provider->getCount() === 0): ?>
                    <tr><td colspan="6" class="ps-3 text-muted">Ничего нет. Загрузите справочник: <code>php yii mis/users</code>.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <div class="mt-3"><?= LinkPager::widget(['pagination' => $provider->pagination]) ?></div>
</div>
