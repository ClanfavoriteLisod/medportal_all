<?php
// namespace backend\views\dashboard

use common\models\AuditLog;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var array $stats usersTotal, usersActive, usersLdap, roles */
/** @var common\models\AuditLog[] $recentLogs */

$this->title = Yii::t('app', 'Панель управления');
$this->params['breadcrumbs'][] = $this->title;

$cards = [
    ['value' => $stats['usersTotal'], 'label' => Yii::t('app', 'Пользователей')],
    ['value' => $stats['usersActive'], 'label' => Yii::t('app', 'Активных')],
    ['value' => $stats['usersLdap'], 'label' => Yii::t('app', 'Из LDAP')],
    ['value' => $stats['roles'], 'label' => Yii::t('app', 'Ролей')],
];
?>
<div class="dashboard-index">

    <h1><?= Html::encode($this->title) ?></h1>

    <div class="row g-3 mb-4">
        <?php foreach ($cards as $card): ?>
            <div class="col-md-3 col-sm-6 col-6">
                <div class="card text-center h-100">
                    <div class="card-body">
                        <h2 class="mb-0"><?= (int) $card['value'] ?></h2>
                        <p class="text-muted mb-0"><?= Html::encode($card['label']) ?></p>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <h5><?= Yii::t('app', 'Последние события') ?></h5>
    <div class="card">
        <div class="card-body p-0">
            <table class="table table-striped table-sm mb-0">
                <thead>
                <tr>
                    <th class="ps-3"><?= Yii::t('app', 'Время') ?></th>
                    <th><?= Yii::t('app', 'Кто') ?></th>
                    <th><?= Yii::t('app', 'Сущность') ?></th>
                    <th class="pe-3"><?= Yii::t('app', 'Действие') ?></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($recentLogs as $log): /** @var AuditLog $log */ ?>
                    <tr>
                        <td class="ps-3 text-nowrap"><?= Html::encode($log->created_at) ?></td>
                        <td><?= $log->user !== null
                            ? Html::encode($log->user->username)
                            : Html::tag('span', Yii::t('app', 'система'), ['class' => 'text-muted']) ?></td>
                        <td>
                            <?= Html::encode($log->getEntityLabel()) ?>
                            <span class="text-muted">#<?= Html::encode($log->entity_id) ?></span>
                        </td>
                        <td class="pe-3"><?= Html::encode($log->getActionLabel()) ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (empty($recentLogs)): ?>
                    <tr><td colspan="4" class="text-muted ps-3"><?= Yii::t('app', 'Пока пусто.') ?></td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <p class="mt-3 mb-0"><?= Html::a(Yii::t('app', 'Весь журнал аудита'), ['/audit-log/index']) ?></p>

</div>
