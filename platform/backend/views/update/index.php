<?php
// namespace backend\views\update

use common\components\security\PasswordConfirm;
use common\components\update\UpdateSource;
use common\models\SystemJob;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var array<string,mixed>|null $current */
/** @var array<int,array{tag:string,prerelease:bool,published:string,build:?array}> $releases */
/** @var string|null $error */
/** @var SystemJob[] $history */
/** @var string[] $applied выполненные миграции */
/** @var bool $hasToken */
/** @var bool $alive */

$this->title = 'Обновление';
$this->params['breadcrumbs'][] = $this->title;
$set = UpdateSource::set();
$curCommit = (string) ($current['commit'] ?? '');
$appliedSet = array_flip($applied);
// откат: на сервере хранятся наборы 3 последних установок из backend (ops-runner.sh) — это версии, на которые ставили (to), а не с которых;
// текущая из них не предлагается
$rollback = [];
$seen = [];
foreach ($history as $h) {
    $r = $h->resultArray();
    if ($h->status !== SystemJob::DONE || ($h->paramsArray()['mode'] ?? '') !== 'install' || empty($r['to']['commit'])) {
        continue;
    }
    $c = (string) $r['to']['commit'];
    if (isset($seen[$c])) {
        continue;
    }
    $seen[$c] = true;
    if (count($seen) > 3) {
        break; // набор старше трёх последних установок уже удалён с сервера
    }
    if ($c === $curCommit) {
        continue;
    }
    $rollback[$c] = ($r['to']['ref'] ?? '') . ' · ' . substr($c, 0, 8) . ' — установлена ' . date('d.m.Y H:i', (int) $h->created_at) . ' (#' . $h->id . ')';
}
$historyShown = 10;
$pw = static fn () => !PasswordConfirm::required() ? '' : Html::passwordInput('password', '', ['class' => 'form-control form-control-sm', 'placeholder' => 'ваш пароль', 'required' => true, 'autocomplete' => 'current-password', 'style' => 'max-width:12rem']);
?>
<div class="update-index">
    <h1><?= Html::encode($this->title) ?></h1>
    <?php foreach (['success', 'danger'] as $type): ?>
        <?php if (Yii::$app->session->hasFlash($type)): ?><div class="alert alert-<?= $type ?>"><?= Html::encode(Yii::$app->session->getFlash($type)) ?></div><?php endif; ?>
    <?php endforeach; ?>
    <?php if (!$alive): ?><div class="alert alert-warning">Исполнитель заявок не отвечает — установка не начнётся (<?= Html::a('Задания', ['ops/index']) ?>).</div><?php endif; ?>

    <div class="card mb-3"><div class="card-body">
        <div>Сейчас: <b><?= Html::encode($current ? (($current['branch'] ?? '') . ' · ' . ($current['short'] ?? '') . ' · ' . ($current['built_at'] ?? '')) : 'неизвестно (нет build.php)') ?></b></div>
        <div class="small text-muted">Источник версий (задан в коде): <?= Html::encode(UpdateSource::api()) ?>, <?= Html::encode(UpdateSource::repo() ?: '—') ?>, набор <?= Html::encode($set ?: '—') ?>.
            Разрешено ставить: <code><?= Html::encode((string) Yii::$app->settings->get('update.allowed')) ?></code> (<?= Html::a('настройка модуля', ['module/view', 'id' => 'update']) ?>).
            Перед установкой автоматически делается резервная копия; на время установки — режим обслуживания.</div>
        <?= Html::beginForm(['token'], 'post', ['class' => 'd-flex gap-2 align-items-center mt-2']) ?>
            <span class="small">Ключ поставщика (только чтение): <?= $hasToken ? '<span class="badge text-bg-success">задан</span>' : '<span class="badge text-bg-secondary">нет</span>' ?></span>
            <?= Html::passwordInput('token', '', ['class' => 'form-control form-control-sm', 'style' => 'max-width:22rem', 'placeholder' => 'GitHub: fine-grained token, Contents: Read-only', 'autocomplete' => 'off']) ?>
            <?= Html::submitButton('Сохранить ключ', ['class' => 'btn btn-outline-secondary btn-sm']) ?>
        <?= Html::endForm() ?>
    </div></div>

    <div class="d-flex justify-content-between align-items-center mb-2">
        <h2 class="h5 mb-0">Доступные версии</h2>
        <?= Html::beginForm(['refresh'], 'post') ?><?= Html::submitButton('Обновить список', ['class' => 'btn btn-outline-secondary btn-sm']) ?><?= Html::endForm() ?>
    </div>
    <?php if ($error !== null): ?><div class="alert alert-danger"><?= Html::encode($error) ?></div><?php endif; ?>
    <?php if (!UpdateSource::configured()): ?><div class="alert alert-secondary">Источник версий не задан в коде приложения (params update.repo, update.set).</div><?php endif; ?>
    <?php foreach ($releases as $r): $b = $r['build']; $s = $b['sets'][$set] ?? null; $ref = UpdateSource::refOf(['tag_name' => $r['tag']], $b); $ok = $s !== null && UpdateSource::allowed($ref);
        $newMig = $s ? array_values(array_filter((array) ($s['migrations'] ?? []), static fn ($m) => !isset($appliedSet[$m]))) : []; $isCur = $b && ($b['commit'] ?? '') === $curCommit; ?>
        <div class="card mb-2 <?= $isCur ? 'border-success' : '' ?>"><div class="card-body py-2">
            <div class="d-flex flex-wrap justify-content-between gap-2">
                <div>
                    <b><?= Html::encode($ref) ?></b> <?= $r['prerelease'] ? '<span class="badge text-bg-light border">сборка ветки</span>' : '<span class="badge text-bg-primary">релиз</span>' ?>
                    <?= $isCur ? '<span class="badge text-bg-success">установлена</span>' : '' ?>
                    <span class="small text-muted"><?= $b ? Html::encode(substr((string) $b['commit'], 0, 8) . ' · сборка ' . (int) ($b['build'] ?? 0) . ' · ' . ($b['built_at'] ?? '')) : 'нет build.json' ?></span>
                    <?php if ($s): ?><div class="small">Набор <?= Html::encode(Yii::$app->formatter->asShortSize((int) $s['size'], 1)) ?>; новых миграций: <b><?= count($newMig) ?></b><?= $newMig !== [] ? ' <span class="text-muted">(' . Html::encode(implode(', ', array_slice($newMig, 0, 6))) . (count($newMig) > 6 ? '…' : '') . ')</span>' : '' ?></div><?php endif; ?>
                    <?php if (!empty($b['commits'])): ?>
                        <details class="small"><summary class="text-muted">что нового (<?= count($b['commits']) ?>)</summary><ul class="mb-0"><?php foreach (array_slice($b['commits'], 0, 40) as $c): ?><li><?= Html::encode($c['subject']) ?> <span class="text-muted"><?= Html::encode(substr((string) $c['commit'], 0, 7)) ?></span></li><?php endforeach; ?></ul></details>
                    <?php endif; ?>
                </div>
                <div class="text-end">
                    <?php if ($s): ?>
                        <?= Html::beginForm(['run'], 'post', ['class' => 'd-inline']) ?><?= Html::hiddenInput('mode', 'check') ?><?= Html::hiddenInput('tag', $r['tag']) ?><?= Html::submitButton('Проверить', ['class' => 'btn btn-outline-secondary btn-sm']) ?><?= Html::endForm() ?>
                        <?php if ($ok && !$isCur): ?>
                            <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="collapse" data-bs-target="#inst-<?= md5($r['tag']) ?>">Установить</button>
                            <div class="collapse mt-1" id="inst-<?= md5($r['tag']) ?>">
                                <?= Html::beginForm(['run'], 'post', ['class' => 'd-flex gap-1 justify-content-end align-items-center']) ?><?= Html::hiddenInput('mode', 'install') ?><?= Html::hiddenInput('tag', $r['tag']) ?>
                                    <?= Html::textInput('at', '', ['class' => 'form-control form-control-sm', 'placeholder' => 'сейчас или ЧЧ:ММ', 'style' => 'max-width:8rem', 'pattern' => '([01]?\d|2[0-3]):[0-5]\d']) ?><?= $pw() ?>
                                    <?= Html::submitButton('Установить', ['class' => 'btn btn-primary btn-sm', 'data-confirm' => 'Установить ' . $ref . '? Перед установкой — резервная копия; на время установки сайт покажет «Технические работы».']) ?>
                                <?= Html::endForm() ?>
                            </div>
                        <?php elseif (!$ok): ?><div class="small text-muted">не разрешено на этой установке</div><?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div></div>
    <?php endforeach; ?>

    <?php if ($rollback !== []): ?>
        <h2 class="h5 mt-3">Откатить</h2>
        <p class="small text-muted">Ставит сохранённый на сервере набор прежней версии (хранятся наборы 3 последних установок отсюда). База не меняется: если новая версия выполнила миграции, после отката восстановите копию «перед обновлением» (Резервные копии).</p>
        <?= Html::beginForm(['run'], 'post', ['class' => 'd-flex flex-wrap gap-2 align-items-center mb-2']) ?><?= Html::hiddenInput('mode', 'rollback') ?>
            <?= Html::dropDownList('commit', null, $rollback, ['class' => 'form-select form-select-sm', 'style' => 'max-width:32rem']) ?>
            <?= $pw() ?><?= Html::submitButton('Откатить', ['class' => 'btn btn-outline-warning btn-sm', 'data-confirm' => 'Поставить выбранную прежнюю версию?']) ?>
        <?= Html::endForm() ?>
    <?php endif; ?>

    <h2 class="h5 mt-3">История</h2>
    <table class="table table-sm align-middle w-auto">
        <thead><tr><th>№</th><th>Что</th><th>С версии</th><th>На версию</th><th>Итог</th><th>Кто, когда</th></tr></thead>
        <tbody>
        <?php foreach ($history as $i => $h): $p = $h->paramsArray(); $r = $h->resultArray(); ?>
            <tr class="<?= $h->status === SystemJob::FAILED ? 'table-danger' : '' ?><?= $i >= $historyShown ? ' upd-more' : '' ?>"<?= $i >= $historyShown ? ' hidden' : '' ?>>
                <td><?= Html::a('#' . $h->id, ['ops/view', 'id' => $h->id]) ?></td>
                <td class="small"><?= Html::encode(['check' => 'проверка', 'install' => 'установка', 'rollback' => 'откат'][$p['mode'] ?? ''] ?? '') ?> <?= Html::encode($p['tag'] ?: substr((string) $p['commit'], 0, 8)) ?></td>
                <td class="small"><?= Html::encode(isset($r['from']['commit']) ? ($r['from']['branch'] . ' · ' . substr((string) $r['from']['commit'], 0, 8)) : '') ?></td>
                <td class="small"><?= Html::encode(isset($r['to']['commit']) ? ($r['to']['ref'] . ' · ' . substr((string) $r['to']['commit'], 0, 8)) : '') ?></td>
                <td><span class="badge text-bg-<?= $h->statusTone() ?>"><?= Html::encode(SystemJob::statusLabels()[$h->status] ?? $h->status) ?></span><?= $h->run_after && $h->status === SystemJob::QUEUED ? ' <span class="small">в ' . Html::encode(date('H:i', (int) $h->run_after)) . '</span>' : '' ?>
                    <?= !empty($r['error']) ? '<div class="small text-danger">' . Html::encode(mb_strimwidth((string) $r['error'], 0, 160, '…')) . '</div>' : '' ?></td>
                <td class="small"><?= Html::encode(($h->creator?->username ?? '—') . ', ' . date('d.m.Y H:i', (int) $h->created_at)) ?></td>
            </tr>
        <?php endforeach; ?>
        <?php if ($history === []): ?><tr><td colspan="6" class="text-muted">Обновлений из backend ещё не было.</td></tr><?php endif; ?>
        </tbody>
    </table>
    <?php if (count($history) > $historyShown): ?>
        <button type="button" class="btn btn-link btn-sm p-0" onclick="document.querySelectorAll('.upd-more').forEach(function (r) { r.hidden = false; }); this.remove();">показать ещё <?= count($history) - $historyShown ?></button>
    <?php endif; ?>
</div>
