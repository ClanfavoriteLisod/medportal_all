<?php
// namespace backend\views\access-group

use common\models\AccessGroup;
use common\modules\ModuleRegistry;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var AccessGroup $model */
/** @var array<string,array<string,string>> $permissions модуль ('' — общие) => [право => подпись] */
/** @var string[] $checked права группы */
/** @var common\models\User[] $members */
/** @var string $q поиск группы в каталоге */
/** @var array $found найденные группы каталога */
/** @var string|null $searchError */

$this->title = $model->title;
$this->params['breadcrumbs'][] = ['label' => 'Группы доступа', 'url' => ['index']];
$this->params['breadcrumbs'][] = $this->title;
?>
<div class="access-group-update">
    <div class="d-flex justify-content-between align-items-center mb-2">
        <h1 class="mb-0"><?= Html::encode($this->title) ?> <code class="fs-6"><?= Html::encode($model->name) ?></code></h1>
        <?php if (!$model->isProtected()): ?>
            <?= Html::beginForm(['delete', 'id' => $model->id], 'post') ?>
            <?= Html::submitButton('Удалить группу', ['class' => 'btn btn-outline-danger', 'data-confirm' => 'Удалить группу и её роль?']) ?>
            <?= Html::endForm() ?>
        <?php endif; ?>
    </div>

    <?php foreach (['success', 'danger'] as $type): ?>
        <?php if (Yii::$app->session->hasFlash($type)): ?>
            <div class="alert alert-<?= $type ?>"><?= Html::encode(Yii::$app->session->getFlash($type)) ?></div>
        <?php endif; ?>
    <?php endforeach; ?>
    <?php if ($model->hasErrors()): ?>
        <div class="alert alert-danger"><?= Html::encode(implode(' ', $model->getErrorSummary(true))) ?></div>
    <?php endif; ?>

    <?php if (!$model->isProtected()): ?>
        <details class="mb-3">
            <summary class="text-muted">Переименовать роль</summary>
            <div class="card card-body mt-2">
                <?= Html::beginForm(['rename', 'id' => $model->id], 'post', ['class' => 'd-flex gap-2 align-items-start']) ?>
                <?php $cn = preg_match('/^CN=([^,]+)/i', (string) ($model->dns()[0] ?? ''), $m) === 1 ? $m[1] : ''; ?>
                <?= Html::textInput('name', $cn !== '' ? $cn : $model->name, ['class' => 'form-control', 'style' => 'max-width: 24rem', 'required' => true]) ?>
                <?= Html::submitButton('Переименовать', ['class' => 'btn btn-outline-primary', 'data-confirm' => 'Переименовать роль ' . $model->name . '?']) ?>
                <?= Html::endForm() ?>
                <div class="form-text">Имя роли — как у группы AD (подставлено CN первой группы каталога). Права, участники и группы каталога сохраняются; код ищет сотрудников по правам, а не по имени роли.</div>
            </div>
        </details>
    <?php endif; ?>

    <?php /* поиск в каталоге — отдельные формы, поэтому снаружи основной формы (вложенная форма закрыла бы основную, и «Сохранить» не работал) */ ?>
    <details class="mb-3"<?= $q !== '' ? ' open' : '' ?>>
        <summary class="text-muted">Найти группу в каталоге и добавить</summary>
        <div class="card card-body mt-2">
            <?= Html::beginForm(['update', 'id' => $model->id], 'get', ['class' => 'd-flex gap-2 mb-2']) ?>
            <?= Html::textInput('q', $q, ['class' => 'form-control', 'placeholder' => 'часть имени группы']) ?>
            <?= Html::submitButton('Найти', ['class' => 'btn btn-outline-primary']) ?>
            <?= Html::endForm() ?>
            <?php if ($searchError !== null): ?>
                <div class="alert alert-danger mb-0"><?= Html::encode($searchError) ?></div>
            <?php elseif ($q !== '' && $found === []): ?>
                <div class="text-muted">Ничего не найдено.</div>
            <?php endif; ?>
            <?php foreach ($found as $f): ?>
                <div class="d-flex justify-content-between align-items-center border-top py-1">
                    <div><?= Html::encode($f['cn']) ?> <div class="small text-muted text-break"><?= Html::encode($f['dn']) ?></div></div>
                    <?= Html::beginForm(['add-dn', 'id' => $model->id], 'post') . Html::hiddenInput('dn', $f['dn'])
                        . Html::submitButton('Добавить', ['class' => 'btn btn-outline-secondary btn-sm']) . Html::endForm() ?>
                </div>
            <?php endforeach; ?>
        </div>
    </details>

    <?= Html::beginForm(['update', 'id' => $model->id], 'post') ?>
    <div class="card mb-3">
        <div class="card-body">
            <div class="row g-3">
                <div class="col-md-4">
                    <label class="form-label">Название</label>
                    <?= Html::textInput('title', $model->title, ['class' => 'form-control', 'required' => true]) ?>
                </div>
                <div class="col-md-8">
                    <label class="form-label">Группы каталога (DN или CN, по одной в строке)</label>
                    <?= Html::textarea('dns', $model->dnText ?? implode("\n", $model->dns()), ['class' => 'form-control', 'rows' => 3]) ?>
                    <div class="form-text">Пусто — роль выдаётся вручную. Участники групп каталога получают роль при входе и при импорте. Найти группу — блок ниже.</div>
                </div>
                <div class="col-12">
                    <label class="form-label">Описание</label>
                    <?= Html::textarea('description', (string) $model->description, ['class' => 'form-control', 'rows' => 2]) ?>
                </div>
            </div>
        </div>
    </div>

    <h2 class="h5">Права</h2>
    <p class="text-muted small">
        Права выключенного модуля можно отметить заранее: действовать они начнут, когда модуль включат.
        <?= $model->name === 'admin' ? 'У группы admin право manageSystem не снимается.' : '' ?>
    </p>
    <?php foreach ($permissions as $moduleId => $list): $on = $moduleId === '' || ModuleRegistry::isEnabled($moduleId); ?>
        <div class="card mb-2">
            <div class="card-header py-1 fw-semibold">
                <?= Html::encode($moduleId === '' ? 'Общие' : (ModuleRegistry::get($moduleId)?->title() ?? $moduleId)) ?>
                <?= $on ? '' : '<span class="badge text-bg-secondary">модуль выключен</span>' ?>
            </div>
            <div class="card-body py-2">
                <?php foreach ($list as $name => $label): ?>
                    <div class="form-check">
                        <?= Html::checkbox('permissions[]', in_array($name, $checked, true), [
                            'value' => $name,
                            'id' => 'perm-' . $name,
                            'class' => 'form-check-input',
                            'disabled' => $model->name === 'admin' && $name === 'manageSystem',
                        ]) ?>
                        <label class="form-check-label" for="<?= Html::encode('perm-' . $name) ?>"><?= Html::encode($label) ?> <code class="small"><?= Html::encode($name) ?></code></label>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endforeach; ?>
    <?= Html::submitButton('Сохранить', ['class' => 'btn btn-primary my-2']) ?>
    <?= Html::endForm() ?>

    <h2 class="h5 mt-3">Участники (<?= count($members) ?>)</h2>
    <?php if ($members === []): ?>
        <p class="text-muted">Пока никого.<?= $model->dns() !== [] ? ' Участники групп каталога появятся после входа или импорта.' : '' ?></p>
    <?php else: ?>
        <div class="card"><div class="card-body p-0">
            <table class="table table-sm table-striped mb-0">
                <tbody>
                <?php foreach ($members as $u): ?>
                    <tr>
                        <td class="ps-3"><?= Html::encode($u->username) ?></td>
                        <td><?= Html::encode((string) ($u->displayName ?? '')) ?></td>
                        <td class="pe-3 text-end"><?= Html::a('Права пользователя', ['/user-access/view', 'id' => $u->id], ['class' => 'btn btn-link btn-sm p-0']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div></div>
    <?php endif; ?>
</div>
