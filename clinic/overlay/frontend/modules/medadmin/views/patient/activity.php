<?php
// namespace frontend\modules\medadmin\views\patient

use common\models\PortalActivity;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var common\models\PortalActivity[] $rows */
/** @var array<int,common\models\Patient> $patients */
/** @var array $names подписи исследований и документов */
/** @var string $group */
/** @var common\models\Patient|null $one */

$this->title = Yii::t('medadmin', 'Журнал активности на портале') . ($one !== null ? ': ' . ($one->fullname ?: $one->moid) : '');
$this->params['breadcrumbs'][] = ['label' => Yii::t('medadmin', 'Пациенты'), 'url' => ['index']];
$this->params['breadcrumbs'][] = $this->title;
$pid = $one !== null ? ['patient' => $one->id] : [];
?>
<div class="medadmin-patient-activity ma-page">
    <div class="card ma-head mb-3"><div class="card-body">
    <h1><?= Html::encode($this->title) ?></h1>
    <p class="text-muted small"><?= Yii::t('medadmin', 'Что пациенты делают на портале: входы и выходы, неудачные попытки и блокировки, загрузка и открытие исследований и документов, отправка файлов, смена пароля и ссылки, просмотр разделов. Портал сообщает об этом клинике вместе с другими событиями (последние 300).') ?></p>
    <p class="ma-pills mb-0">
        <?= Html::a(Yii::t('medadmin', 'Все действия'), ['activity'] + $pid, ['class' => 'btn btn-sm ' . ($group === '' ? 'btn-primary' : 'btn-outline-secondary')]) ?>
        <?php foreach (PortalActivity::GROUP_LABELS as $g => $label): ?>
            <?= Html::a(Html::encode(Yii::t('medadmin', $label)), ['activity', 'group' => $g] + $pid, ['class' => 'btn btn-sm ' . ($group === $g ? 'btn-primary' : 'btn-outline-secondary')]) ?>
        <?php endforeach; ?>
        <?php if ($one !== null): ?><?= Html::a(Yii::t('medadmin', 'Все пациенты'), ['activity'], ['class' => 'btn btn-sm btn-link']) ?> <?= Html::a(Yii::t('medadmin', 'К карточке'), ['view', 'id' => $one->id], ['class' => 'btn btn-sm btn-link']) ?><?php endif; ?>
    </p>
    </div></div>

    <div class="card"><div class="card-body p-0">
        <table class="table table-sm mb-0 align-middle">
            <thead><tr><th class="ps-3"><?= Yii::t('medadmin', 'Время') ?></th><th><?= Yii::t('medadmin', 'Действие') ?></th><th><?= Yii::t('medadmin', 'Пациент') ?></th><th class="pe-3"><?= Yii::t('medadmin', 'Адрес') ?></th></tr></thead>
            <tbody>
            <?php foreach ($rows as $r): $p = $patients[(int) $r->patient_id] ?? null; $d = $r->info(); ?>
                <tr class="<?= $r->isWarning() ? 'table-warning' : '' ?>">
                    <td class="ps-3 text-nowrap"><?= Html::encode(date('d.m.Y H:i:s', (int) $r->created_at)) ?></td>
                    <td><?= Html::encode($r->label($names)) ?></td>
                    <td><?= $p !== null ? Html::a(Html::encode($p->fullname ?: $p->moid), ['view', 'id' => $p->id]) : '<span class="text-muted">' . Yii::t('medadmin', 'не определён') . '</span>' ?></td>
                    <td class="pe-3 text-muted"><?= Html::encode((string) ($d['ip'] ?? '')) ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if ($rows === []): ?>
                <tr><td colspan="4" class="ps-3 text-muted"><?= Yii::t('medadmin', 'Записей нет.') ?></td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div></div>
</div>
