<?php
// namespace backend\views\backup

use common\components\security\PasswordConfirm;
use common\models\BackupCopy;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var BackupCopy $copy */
/** @var array<string,mixed> $manifest */
/** @var string $project */
/** @var array<string,mixed>|null $current текущая версия кода (BuildInfo) */
/** @var bool $alive */

$this->title = 'Восстановление из копии';
$this->params['breadcrumbs'][] = ['label' => 'Резервные копии', 'url' => ['index']];
$this->params['breadcrumbs'][] = $this->title;
$v = $manifest['version'] ?? null;
$sameCode = $v === null || $current === null || ($v['commit'] ?? '') === ($current['commit'] ?? '');
?>
<div class="backup-restore" style="max-width:860px">
    <h1><?= Html::encode($this->title) ?></h1>
    <?php if (Yii::$app->session->hasFlash('danger')): ?><div class="alert alert-danger"><?= Html::encode(Yii::$app->session->getFlash('danger')) ?></div><?php endif; ?>
    <?php if (isset($manifest['error'])): ?><div class="alert alert-danger">Копию не прочитать: <?= Html::encode((string) $manifest['error']) ?></div><?php endif; ?>
    <?php if (!$alive): ?><div class="alert alert-warning">Исполнитель заявок не отвечает — восстановление не начнётся, пока он не заработает (<?= Html::a('Задания', ['ops/index']) ?>).</div><?php endif; ?>

    <table class="table table-sm">
        <tr><th style="width:14rem">Копия</th><td><?= Html::encode($copy->name) ?> · <?= Html::encode(Yii::$app->formatter->asShortSize((int) $copy->size, 1)) ?> · <?= Html::encode(BackupCopy::kindLabels()[$copy->kind] ?? $copy->kind) ?></td></tr>
        <tr><th>Сделана</th><td><?= Html::encode(date('d.m.Y H:i:s', (int) $copy->created_at)) ?></td></tr>
        <tr><th>База</th><td><?= Html::encode((string) ($manifest['database'] ?? '—')) ?>, последняя миграция <?= Html::encode((string) ($manifest['migration'] ?? '—')) ?></td></tr>
        <tr><th>Версия кода копии</th><td><?= $v ? Html::encode(($v['branch'] ?? '') . ' · ' . substr((string) ($v['commit'] ?? ''), 0, 8) . ' · ' . ($v['built_at'] ?? '')) : '—' ?></td></tr>
        <tr><th>Версия кода сейчас</th><td><?= $current ? Html::encode(($current['branch'] ?? '') . ' · ' . substr((string) ($current['commit'] ?? ''), 0, 8) . ' · ' . ($current['built_at'] ?? '')) : '—' ?>
            <?php if (!$sameCode): ?><div class="text-warning small">Версии разные. Восстанавливается только база (и настройки); код остаётся текущим. Если база копии старее кода — после восстановления выполните миграции (<code>php yii migrate</code>); если новее — поставьте версию копии.</div><?php endif; ?></td></tr>
        <tr><th>Проверка копии</th><td><?= $copy->verify_result === 'ok' ? '<span class="badge text-bg-success">ок</span>' : Html::encode($copy->verify_result ?? 'не проверялась') ?></td></tr>
    </table>

    <div class="alert alert-danger">
        <b>Всё, что изменилось после <?= Html::encode(date('d.m.Y H:i', (int) $copy->created_at)) ?>, пропадёт</b> (пациенты, публикации, журналы, настройки в базе).
        Перед восстановлением автоматически делается копия текущего состояния — к нему можно будет вернуться.
    </div>
    <p class="small text-muted">Что будет: копия текущего состояния → заливка копии во временную базу (сайт ещё работает) → режим обслуживания, остановка воркеров →
        замена базы одной командой → настройки (если отмечено) → проверка → запуск воркеров, снятие режима. Если что-то упадёт до замены — рабочая база не тронута.
        Список заявок и копий остаётся текущим.</p>

    <?= Html::beginForm(['restore', 'id' => $copy->id], 'post', ['class' => 'card card-body']) ?>
        <label class="form-check mb-2"><?= Html::checkbox('config', true, ['class' => 'form-check-input']) ?> Восстановить и настройки из копии (params-local с ключом шифрования, main-components, db, storage-local, логотип)</label>
        <div class="row g-2 align-items-end">
            <div class="col-sm-5"><label class="form-label small mb-0">Введите имя проекта: <code><?= Html::encode($project) ?></code></label><?= Html::textInput('project', '', ['class' => 'form-control form-control-sm', 'required' => true, 'autocomplete' => 'off']) ?></div>
            <?php if (PasswordConfirm::required()): ?>
                <div class="col-sm-4"><label class="form-label small mb-0">Ваш пароль</label><?= Html::passwordInput('password', '', ['class' => 'form-control form-control-sm', 'required' => true, 'autocomplete' => 'current-password']) ?></div>
            <?php endif; ?>
            <div class="col-sm-3"><?= Html::submitButton('Восстановить', ['class' => 'btn btn-danger btn-sm w-100']) ?></div>
        </div>
    <?= Html::endForm() ?>
</div>
