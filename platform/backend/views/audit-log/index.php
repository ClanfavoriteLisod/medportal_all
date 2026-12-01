<?php
// namespace backend\views\audit-log

use common\models\AuditLog;
use yii\bootstrap5\ActiveForm;
use yii\bootstrap5\LinkPager;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var yii\data\ActiveDataProvider $dataProvider */
/** @var backend\models\search\AuditLogSearch $searchModel */

$this->title = Yii::t('app', 'Журнал аудита');
$this->params['breadcrumbs'][] = $this->title;

/** Одна строка изменения "поле: старое → новое" — значения-массивы (например список ролей) показываем через запятую. */
$formatValue = static function ($value): string {
    if ($value === null) {
        return '—';
    }
    if (is_array($value)) {
        if ($value === []) {
            return '—';
        }
        // вложенные массивы (например подстроки по звукам): «ключ: значения; ключ: значения»
        $isList = array_is_list($value);
        $parts = [];
        foreach ($value as $k => $v) {
            $text = is_array($v) ? ($v === [] ? '—' : implode(', ', array_map(static fn($x) => is_scalar($x) || $x === null ? (string) $x : json_encode($x, JSON_UNESCAPED_UNICODE), $v))) : (string) $v;
            $parts[] = $isList ? $text : $k . ': ' . $text;
        }

        return implode($isList && !array_filter($value, 'is_array') ? ', ' : '; ', $parts);
    }
    if (is_bool($value)) {
        return $value ? '1' : '0';
    }

    return (string) $value;
};
?>
<div class="audit-log-index">

    <h1><?= Html::encode($this->title) ?></h1>

    <?php $form = ActiveForm::begin(['method' => 'get', 'action' => ['index']]); ?>
    <div class="row g-2 mb-3 align-items-end">
        <div class="col-auto">
            <?= $form->field($searchModel, 'entity', ['template' => '{label}{input}'])
                ->dropDownList(AuditLog::entityLabels(), ['prompt' => Yii::t('app', 'Все сущности')]) ?>
        </div>
        <div class="col-auto">
            <?= $form->field($searchModel, 'action', ['template' => '{label}{input}'])
                ->dropDownList(AuditLog::actionLabels(), ['prompt' => Yii::t('app', 'Все действия')]) ?>
        </div>
        <div class="col-auto">
            <?= $form->field($searchModel, 'username', ['template' => '{label}{input}'])
                ->textInput(['placeholder' => Yii::t('app', 'Логин')]) ?>
        </div>
        <div class="col-auto">
            <?= Html::submitButton(Yii::t('app', 'Фильтровать'), ['class' => 'btn btn-outline-secondary']) ?>
        </div>
    </div>
    <?php ActiveForm::end(); ?>

    <div class="card">
        <div class="card-body p-0">
            <table class="table table-striped table-sm mb-0">
                <thead>
                <tr>
                    <th class="ps-3"><?= Yii::t('app', 'Время') ?></th>
                    <th><?= Yii::t('app', 'Кто') ?></th>
                    <th><?= Yii::t('app', 'Сущность') ?></th>
                    <th><?= Yii::t('app', 'Действие') ?></th>
                    <th class="pe-3"><?= Yii::t('app', 'Изменения') ?></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($dataProvider->getModels() as $log): /** @var AuditLog $log */ ?>
                    <tr>
                        <td class="ps-3 text-nowrap"><?= Html::encode($log->created_at) ?></td>
                        <td><?= $log->user !== null
                            ? Html::encode($log->user->username)
                            : Html::tag('span', Yii::t('app', 'система'), ['class' => 'text-muted']) ?></td>
                        <td>
                            <?= Html::encode($log->getEntityLabel()) ?>
                            <span class="text-muted">#<?= Html::encode($log->entity_id) ?></span>
                        </td>
                        <td>
                            <?php
                            $badgeClass = match ($log->action) {
                                AuditLog::ACTION_CREATE => 'bg-success',
                                AuditLog::ACTION_DELETE => 'bg-danger',
                                AuditLog::ACTION_RUN => 'bg-info text-dark',
                                default => 'bg-secondary',
                            };
                            ?>
                            <?= Html::tag('span', Html::encode($log->getActionLabel()), ['class' => 'badge ' . $badgeClass]) ?>
                        </td>
                        <td class="pe-3">
                            <?php $changes = $log->getChangesArray(); ?>
                            <?php if (empty($changes)): ?>
                                <span class="text-muted">—</span>
                            <?php else: ?>
                                <ul class="mb-0 ps-3 small">
                                    <?php foreach ($changes as $field => $pair): ?>
                                        <li>
                                            <strong><?= Html::encode($field) ?>:</strong>
                                            <?= Html::encode($formatValue($pair[0] ?? null)) ?>
                                            →
                                            <?= Html::encode($formatValue($pair[1] ?? null)) ?>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($dataProvider->getCount() === 0): ?>
                    <tr>
                        <td colspan="5" class="text-muted ps-3"><?= Yii::t('app', 'Пока пусто.') ?></td>
                    </tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="mt-3">
        <?= LinkPager::widget(['pagination' => $dataProvider->getPagination()]) ?>
    </div>

</div>
