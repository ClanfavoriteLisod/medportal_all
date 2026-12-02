<?php
// namespace backend\views\storage

use common\components\storage\StorageProfileConfig;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var array<string,array> $purposes код => описание (StoragePurposes::all) */
/** @var array<string,common\models\StorageAssignment[]> $rows код => строки назначения */
/** @var common\models\StorageProfile[] $profiles хранилища, которые можно назначать */
/** @var string[] $warnings */

$this->title = 'Хранилища';
$this->params['breadcrumbs'][] = ['label' => 'Хранилища', 'url' => ['index']];
$this->params['breadcrumbs'][] = 'Назначения';
$profileList = ['' => '— не выбрано (выключено) —'];
foreach ($profiles as $p) {
    $profileList[$p->id] = $p->name . ' (' . $p->code . ')';
}
/** Список доступов для «другой стороны»: по хранилищам; пустое значение — права роли сервера той стороны. */
$accessList = static function (?common\models\StorageProfile $only) use ($profiles): array {
    $out = ['' => '— без ключа (права роли сервера той стороны) —'];
    foreach ($profiles as $p) {
        if ($only !== null && (int) $only->id !== (int) $p->id) {
            continue;
        }
        foreach ($p->accesses as $a) {
            $out[$p->name][$a->id] = $a->label();
        }
    }

    return $out;
};
$isLocal = static fn (?common\models\StorageProfile $p): bool => $p !== null && StorageProfileConfig::driver((string) $p->driver) === 'local';
$mode = static fn (array $d): string => $d['mode'] === 'write' ? 'нужна запись' : 'достаточно чтения';
?>
<div class="storage-assignments">
    <h1><?= Html::encode($this->title) ?></h1>
    <?= $this->render('_tabs', ['active' => 'assignments']) ?>

    <p class="text-muted">
        Для чего какое хранилище. Новые файлы назначения идут в выбранное хранилище; прежние записи остаются в своих и продолжают работать. Хранилище для
        своих файлов перед сменой проверяется основным доступом (запись, чтение, ссылка, удаление тестового объекта). Пусто — назначение выключено:
        новые файлы не принимаются.
    </p>
    <?php foreach ($warnings as $w): ?>
        <div class="alert alert-warning py-2 small"><?= Html::encode($w) ?></div>
    <?php endforeach; ?>

    <?php foreach ($purposes as $code => $d): ?>
        <?php $current = $rows[$code][0] ?? null; ?>
        <div class="card mb-3"><div class="card-body">
            <h2 class="h6 mb-1"><?= Html::encode($d['label']) ?> <span class="badge text-bg-light border fw-normal"><?= Html::encode($mode($d)) ?><?= $d['for'] === 'other' ? ', для другой стороны' : '' ?></span></h2>
            <?php if ($d['hint'] !== ''): ?><p class="small text-muted mb-2"><?= Html::encode($d['hint']) ?></p><?php endif; ?>

            <?php if ($d['list']): ?>
                <table class="table table-sm align-middle mb-2">
                    <thead><tr><th>Хранилище</th><th>Доступ</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($rows[$code] as $r): ?>
                        <tr>
                            <td><?= Html::encode($r->profile?->name) ?> <code class="small"><?= Html::encode($r->profile?->code) ?></code></td>
                            <td>
                                <?php if ($isLocal($r->profile)): ?>
                                    <span class="small text-muted">ключ подписи хранилища (ссылки только на чтение)</span>
                                <?php else: ?>
                                    <?= Html::beginForm(['assign-row', 'purpose' => $code], 'post', ['class' => 'd-flex gap-2']) ?>
                                    <?= Html::hiddenInput('profile_id', $r->profile_id) ?>
                                    <?= Html::dropDownList('access_id', $r->access_id, $accessList($r->profile), ['class' => 'form-select form-select-sm']) ?>
                                    <?= Html::submitButton('Сохранить', ['class' => 'btn btn-sm btn-outline-primary']) ?>
                                    <?= Html::endForm() ?>
                                <?php endif; ?>
                            </td>
                            <td class="text-nowrap">
                                <?= Html::beginForm(['assign-test', 'id' => $r->id], 'post', ['class' => 'd-inline']) ?><?= Html::submitButton('Проверить', ['class' => 'btn btn-sm btn-outline-secondary']) ?><?= Html::endForm() ?>
                                <?= Html::beginForm(['unassign-row', 'purpose' => $code, 'profile' => $r->profile_id], 'post', ['class' => 'd-inline']) ?><?= Html::submitButton('Убрать', ['class' => 'btn btn-sm btn-outline-danger', 'data-confirm' => 'Убрать хранилище из назначения?']) ?><?= Html::endForm() ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ($rows[$code] === []): ?>
                        <tr><td colspan="3" class="text-muted small">Хранилищ нет.</td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
                <?= Html::beginForm(['assign-row', 'purpose' => $code], 'post', ['class' => 'row g-2 align-items-center']) ?>
                <div class="col-md-4"><?= Html::dropDownList('profile_id', null, array_slice($profileList, 1, null, true), ['class' => 'form-select form-select-sm', 'prompt' => '— добавить хранилище —']) ?></div>
                <div class="col-md-5"><?= Html::dropDownList('access_id', null, $accessList(null), ['class' => 'form-select form-select-sm']) ?></div>
                <div class="col-md-3"><?= Html::submitButton('Добавить', ['class' => 'btn btn-sm btn-primary']) ?></div>
                <?= Html::endForm() ?>
                <?php if ($d['follows'] !== []): ?>
                    <p class="small text-muted mt-2 mb-0">Хранилища назначений «<?= Html::encode(implode('», «', array_map(static fn ($f) => $purposes[$f]['label'] ?? $f, $d['follows']))) ?>» добавляются сюда сами. Убрать хранилище с записями нельзя.</p>
                <?php endif; ?>

            <?php elseif ($d['same_as'] !== null): ?>
                <?php $src = $rows[$d['same_as']][0] ?? null; ?>
                <?php if ($src === null): ?>
                    <p class="small text-muted mb-0">Хранилище — как в «<?= Html::encode($purposes[$d['same_as']]['label'] ?? $d['same_as']) ?>»; оно не выбрано.</p>
                <?php else: ?>
                    <?= Html::beginForm(['assign', 'purpose' => $code], 'post', ['class' => 'row g-2 align-items-center']) ?>
                    <div class="col-md-4 small">Хранилище: <strong><?= Html::encode($src->profile?->name) ?></strong> (как в «<?= Html::encode($purposes[$d['same_as']]['label'] ?? $d['same_as']) ?>»)</div>
                    <div class="col-md-5"><?= Html::dropDownList('access_id', $current?->access_id, $accessList($src->profile), ['class' => 'form-select form-select-sm']) ?></div>
                    <div class="col-md-3 text-nowrap">
                        <?= Html::submitButton('Сохранить', ['class' => 'btn btn-sm btn-primary']) ?>
                    </div>
                    <?= Html::endForm() ?>
                    <?php if ($current !== null): ?>
                        <div class="mt-2"><?= Html::beginForm(['assign-test', 'id' => $current->id], 'post', ['class' => 'd-inline']) ?><?= Html::submitButton('Проверить', ['class' => 'btn btn-sm btn-outline-secondary']) ?><?= Html::endForm() ?>
                        <?= Html::beginForm(['assign', 'purpose' => $code], 'post', ['class' => 'd-inline']) ?><?= Html::hiddenInput('profile_id', '') ?><?= Html::submitButton('Выключить', ['class' => 'btn btn-sm btn-outline-warning', 'data-confirm' => 'Выключить назначение?']) ?><?= Html::endForm() ?></div>
                    <?php else: ?>
                        <p class="small text-warning mt-2 mb-0">Не задано: выберите доступ и сохраните.</p>
                    <?php endif; ?>
                <?php endif; ?>

            <?php else: ?>
                <?= Html::beginForm(['assign', 'purpose' => $code], 'post', ['class' => 'row g-2 align-items-center']) ?>
                <div class="col-md-4"><?= Html::dropDownList('profile_id', $current?->profile_id, $profileList, ['class' => 'form-select form-select-sm']) ?></div>
                <?php if ($d['for'] === 'other'): ?>
                    <div class="col-md-5"><?= Html::dropDownList('access_id', $current?->access_id, $accessList(null), ['class' => 'form-select form-select-sm']) ?></div>
                <?php else: ?>
                    <div class="col-md-5 small text-muted">доступ — основной доступ хранилища</div>
                <?php endif; ?>
                <div class="col-md-3"><?= Html::submitButton('Сохранить', ['class' => 'btn btn-sm btn-primary', 'data-confirm' => 'Новые файлы назначения пойдут в выбранное хранилище, прежние останутся в своих. Продолжить?']) ?></div>
                <?= Html::endForm() ?>
                <?php if ($current !== null): ?>
                    <div class="mt-2"><?= Html::beginForm(['assign-test', 'id' => $current->id], 'post', ['class' => 'd-inline']) ?><?= Html::submitButton('Проверить', ['class' => 'btn btn-sm btn-outline-secondary']) ?><?= Html::endForm() ?></div>
                <?php endif; ?>
            <?php endif; ?>
        </div></div>
    <?php endforeach; ?>
</div>
