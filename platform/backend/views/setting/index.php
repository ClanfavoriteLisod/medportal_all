<?php
// namespace backend\views\setting

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var array $groups настройки модуля «Система» по группам */
/** @var array $modules модуль => title, total, changed, enabled — у кого есть настройки */

$this->title = 'Настройки системы';
$this->params['breadcrumbs'][] = $this->title;
?>
<div class="setting-index">

    <h1><?= Html::encode($this->title) ?></h1>

    <?php foreach (['success', 'danger'] as $type): ?>
        <?php if (Yii::$app->session->hasFlash($type)): ?>
            <div class="alert alert-<?= $type ?>"><?= Html::encode(Yii::$app->session->getFlash($type)) ?></div>
        <?php endif; ?>
    <?php endforeach; ?>

    <p class="text-muted">
        Здесь — общие настройки системы. Остальные настройки — на странице своего модуля (Система → Модули).
        Настройки портала пациента задаются в клинике и сами передаются порталу. Изменённые значения отмечены; каждое изменение пишется в журнал аудита.
    </p>

    <div class="card mb-3">
        <div class="card-header fw-semibold">Настройки модулей</div>
        <div class="card-body p-0">
            <table class="table table-sm mb-0 align-middle">
                <tbody>
                <?php foreach ($modules as $id => $m): ?>
                    <tr<?= $m['enabled'] ? '' : ' class="text-muted"' ?>>
                        <td class="ps-3"><?= Html::a(Html::encode($m['title']), ['/module/view', 'id' => $id]) ?>
                            <?= $m['enabled'] ? '' : '<span class="badge text-bg-secondary">выключен</span>' ?></td>
                        <td class="pe-3 text-end">
                            <span class="badge text-bg-light"><?= (int) $m['total'] ?></span>
                            <?= $m['changed'] ? '<span class="badge text-bg-warning" title="Изменено относительно умолчаний">' . (int) $m['changed'] . '</span>' : '' ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <?= $this->render('_groups', ['groups' => $groups, 'module' => 'system']) ?>
</div>
