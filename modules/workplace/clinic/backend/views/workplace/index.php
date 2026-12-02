<?php
// namespace backend\views\workplace

use common\models\Workplace;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var Workplace[] $items */
/** @var bool $moduleOn включён ли модуль «Рабочие места» */

$this->title = 'Рабочие места';
$this->params['breadcrumbs'][] = $this->title;
?>
<div class="workplace-index">
    <div class="d-flex justify-content-between align-items-center mb-2">
        <h1 class="mb-0"><?= Html::encode($this->title) ?></h1>
        <?= Html::a('Создать', ['create'], ['class' => 'btn btn-primary']) ?>
    </div>
    <p class="text-muted">
        Рабочее место — кабинет отделения со своим адресом (<code>/код</code>), разделами меню и вкладками карточки пациента.
        Кто входит — группы доступа с правом <code>workplace.код</code> (отмечаются в карточке рабочего места); что можно делать внутри —
        права групп по модулям («Группы доступа»). Кабинет мед.администраторов (<code>/medadmin</code>) пока встроенный.
    </p>
    <?php if (!$moduleOn): ?>
        <div class="alert alert-warning">Модуль «Рабочие места» выключен (Модули): адреса рабочих мест не работают.</div>
    <?php endif; ?>
    <?php foreach (['success', 'danger'] as $type): ?>
        <?php if (Yii::$app->session->hasFlash($type)): ?>
            <div class="alert alert-<?= $type ?>"><?= Html::encode(Yii::$app->session->getFlash($type)) ?></div>
        <?php endif; ?>
    <?php endforeach; ?>

    <div class="card">
        <div class="card-body p-0">
            <table class="table table-striped table-sm mb-0 align-middle">
                <thead><tr><th class="ps-3">Название</th><th>Адрес</th><th>Область данных</th><th>Публикация видео</th><th>Состояние</th><th class="pe-3"></th></tr></thead>
                <tbody>
                <?php foreach ($items as $w): ?>
                    <tr>
                        <td class="ps-3"><?= Html::encode($w->title) ?></td>
                        <td><code>/<?= Html::encode($w->code) ?></code></td>
                        <td><?= Html::encode(Workplace::SCOPES[$w->scope] ?? $w->scope) ?></td>
                        <td><?= Html::encode(Workplace::POLICIES[$w->publish_policy] ?? $w->publish_policy) ?></td>
                        <td><?= $w->enabled ? '<span class="badge text-bg-success">включено</span>' : '<span class="badge text-bg-secondary">выключено</span>' ?></td>
                        <td class="pe-3 text-end"><?= Html::a('Открыть', ['update', 'id' => $w->id], ['class' => 'btn btn-sm btn-outline-secondary']) ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($items === []): ?>
                    <tr><td colspan="6" class="ps-3 text-muted">Рабочих мест пока нет.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
