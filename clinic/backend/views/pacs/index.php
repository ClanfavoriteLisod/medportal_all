<?php
// namespace backend\views\pacs

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var \Medportal\Pacs\Models\PacsServer[] $servers */
/** @var array<int,array{all:int,active:int}> $receivers серверы: число приёмников всего и включённых */

$this->title = 'PACS';
$this->params['breadcrumbs'][] = $this->title;
?>
<div class="pacs-index">
    <h1><?= Html::encode($this->title) ?></h1>
    <p class="text-muted">
        Серверы PACS (dcm4chee 2.x). Список исследований пациента строится по <strong>всем включённым</strong> серверам; если исследование есть на нескольких,
        показывается один раз с перечнем серверов, а скачивание идёт с первого по порядку, при неудаче — один раз с другого. У каждого сервера свои приёмники DICOM
        и свой предел одновременных скачиваний. Каталоги скачивания и архивов — общие, в «Настройках системы» (<code>pacs.spool_dir</code>, <code>pacs.archive_dir</code>).
    </p>

    <?php foreach (['success', 'danger'] as $type): ?>
        <?php if (Yii::$app->session->hasFlash($type)): ?>
            <div class="alert alert-<?= $type ?>"><?= Html::encode(Yii::$app->session->getFlash($type)) ?></div>
        <?php endif; ?>
    <?php endforeach; ?>

    <p><?= Html::a('Добавить сервер', ['create'], ['class' => 'btn btn-primary']) ?></p>

    <div class="card">
        <div class="card-body p-0">
            <table class="table table-striped table-sm mb-0 align-middle">
                <thead>
                <tr>
                    <th class="ps-3">Порядок</th>
                    <th>Название</th>
                    <th>Подключение</th>
                    <th>Приёмники</th>
                    <th>Скачиваний сразу</th>
                    <th>Состояние</th>
                    <th class="pe-3"></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($servers as $s): $r = $receivers[(int) $s->id] ?? ['all' => 0, 'active' => 0]; ?>
                    <tr>
                        <td class="ps-3"><?= (int) $s->priority ?></td>
                        <td><?= Html::a(Html::encode($s->name), ['update', 'id' => $s->id]) ?></td>
                        <td class="small text-muted"><?= Html::encode(preg_replace('/^[a-z]+:/i', '', (string) $s->dsn)) ?></td>
                        <td><?= (int) $r['active'] ?> из <?= (int) $r['all'] ?></td>
                        <td><?= (int) $s->download_threads ?></td>
                        <td><?= $s->active ? '<span class="badge text-bg-success">включён</span>' : '<span class="badge text-bg-secondary">выключен</span>' ?></td>
                        <td class="pe-3 text-nowrap">
                            <?= Html::a('Изменить', ['update', 'id' => $s->id], ['class' => 'btn btn-outline-secondary btn-sm']) ?>
                            <?= Html::beginForm(['test', 'id' => $s->id], 'post', ['class' => 'd-inline']) ?><?= Html::submitButton('Проверить', ['class' => 'btn btn-outline-primary btn-sm']) ?><?= Html::endForm() ?>
                            <?= Html::beginForm(['schema', 'id' => $s->id], 'post', ['class' => 'd-inline']) ?><?= Html::submitButton('Структура БД', ['class' => 'btn btn-outline-secondary btn-sm', 'title' => 'Скачать описание таблиц базы PACS (без данных пациентов)']) ?><?= Html::endForm() ?>
                            <?= Html::beginForm(['toggle', 'id' => $s->id], 'post', ['class' => 'd-inline']) ?><?= Html::submitButton($s->active ? 'Выключить' : 'Включить', ['class' => 'btn btn-outline-secondary btn-sm']) ?><?= Html::endForm() ?>
                            <?= Html::beginForm(['delete', 'id' => $s->id], 'post', ['class' => 'd-inline']) ?><?= Html::submitButton('Удалить', ['class' => 'btn btn-outline-danger btn-sm', 'data-confirm' => 'Удалить сервер «' . $s->name . '» и его приёмники? Старые задания и архивы останутся.']) ?><?= Html::endForm() ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($servers === []): ?>
                    <tr><td colspan="7" class="ps-3 text-muted py-3">Серверов нет. Добавьте сервер PACS.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
