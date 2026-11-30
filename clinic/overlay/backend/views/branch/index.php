<?php
// namespace backend\views\branch

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var common\models\Branch[] $branches */
/** @var array<int,common\models\MisImportState> $states */

$this->title = 'Подразделения';
$this->params['breadcrumbs'][] = $this->title;
?>
<div class="branch-index">
    <div class="d-flex justify-content-between align-items-center mb-2">
        <h1 class="mb-0"><?= Html::encode($this->title) ?></h1>
        <?= Html::a('Добавить подразделение', ['create'], ['class' => 'btn btn-primary']) ?>
    </div>
    <p class="text-muted">
        Главная клиника и филиалы. У каждого — приставка ИД пациентов и подключение к своей МИС (тип, строка подключения,
        пользователь для чтения, пароль). Данные подключения хранятся в базе, пароль — зашифрованным. Импорт карточек
        выполняет воркер <code>mis-import</code> по всем активным подразделениям с включённым импортом.
    </p>

    <?php foreach (['success', 'danger'] as $type): ?>
        <?php if (Yii::$app->session->hasFlash($type)): ?>
            <div class="alert alert-<?= $type ?>"><?= Html::encode(Yii::$app->session->getFlash($type)) ?></div>
        <?php endif; ?>
    <?php endforeach; ?>

    <div class="card">
        <div class="card-body p-0">
            <table class="table table-striped table-sm mb-0">
                <thead>
                <tr>
                    <th class="ps-3">ID</th><th>Название</th><th>Приставка ИД</th><th>МИС</th><th>Импорт</th><th>Последний запуск</th><th class="pe-3"></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($branches as $b): $st = $states[(int) $b->id] ?? null; ?>
                    <tr<?= $b->active ? '' : ' class="text-muted"' ?>>
                        <td class="ps-3"><?= (int) $b->id ?></td>
                        <td>
                            <?= Html::encode($b->name) ?>
                            <?= $b->is_main ? '<span class="badge text-bg-primary">главная</span>' : '' ?>
                            <?= $b->active ? '' : '<span class="badge text-bg-secondary">выключено</span>' ?>
                        </td>
                        <td><?= $b->patient_id_prefix !== '' ? '<code>' . Html::encode($b->patient_id_prefix) . '</code>' : '—' ?></td>
                        <td><?= Html::encode($b->misTypeLabel) ?><?= $b->mis_type !== 'none' && !$b->hasMisSource() ? ' <span class="text-warning">(нет подключения)</span>' : '' ?></td>
                        <td><?= $b->mis_type === 'none' ? '—' : ($b->import_enabled ? 'вкл' : 'выкл') ?></td>
                        <td class="small">
                            <?php if ($st !== null && $st->last_run_at): ?>
                                <?= Html::encode(date('Y-m-d H:i', (int) $st->last_run_at)) ?>: <?= Html::encode((string) $st->last_status) ?>,
                                всего <?= (int) $st->total_processed ?>
                                <?= $st->last_error ? '<div class="text-danger" title="' . Html::encode(\common\components\i18n\Tr::out($st->last_error)) . '">' . Html::encode(mb_strimwidth(\common\components\i18n\Tr::out($st->last_error), 0, 80, '…')) . '</div>' : '' ?>
                            <?php else: ?>—<?php endif; ?>
                        </td>
                        <td class="pe-3 text-nowrap">
                            <?= Html::a('Изменить', ['update', 'id' => $b->id], ['class' => 'btn btn-outline-secondary btn-sm']) ?>
                            <?php if ($b->hasMisSource()): ?>
                                <?= Html::beginForm(['test', 'id' => $b->id], 'post', ['class' => 'd-inline']) ?><?= Html::submitButton('Проверить', ['class' => 'btn btn-outline-primary btn-sm']) ?><?= Html::endForm() ?>
                            <?php endif; ?>
                            <?= Html::beginForm(['delete', 'id' => $b->id], 'post', ['class' => 'd-inline']) ?><?= Html::submitButton('Удалить', ['class' => 'btn btn-link btn-sm text-danger', 'data-confirm' => 'Удалить подразделение?']) ?><?= Html::endForm() ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($branches === []): ?>
                    <tr><td colspan="7" class="ps-3 text-muted">Подразделений пока нет. Добавьте главную клинику, затем филиалы.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
