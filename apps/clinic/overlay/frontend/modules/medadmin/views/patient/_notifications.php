<?php
// namespace frontend\modules\medadmin\views\patient

use common\components\notify\NotificationHistory;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var list<array> $notifications история SMS и email-уведомлений пациенту (NotificationHistory::forPatient), новые первыми */
?>
<div class="pv-pane d-none" id="pv-notifications">
    <div class="card ma-intro mb-3"><div class="card-body">
        <h2 class="h6"><?= Yii::t('medadmin', 'Уведомления пациенту') ?></h2>
        <div class="form-text"><?= Yii::t('medadmin', 'История SMS и email: что и когда отправлено, на какой адрес и чем закончилось. Одно сообщение на событие; неудачные отправки повторяются сами, затем остаются здесь с причиной.') ?></div>
    </div></div>
    <div data-pv-block="notifications">
    <?php if ($notifications === []): ?>
        <div class="card"><div class="card-body text-muted"><?= Yii::t('medadmin', 'Уведомления пациенту ещё не отправлялись.') ?></div></div>
    <?php else: ?>
        <div class="card"><div class="table-responsive"><table class="table table-sm align-middle mb-0">
            <thead><tr>
                <th><?= Yii::t('medadmin', 'Создано') ?></th>
                <th><?= Yii::t('medadmin', 'Канал') ?></th>
                <th><?= Yii::t('medadmin', 'Событие') ?></th>
                <th><?= Yii::t('medadmin', 'Кому') ?></th>
                <th><?= Yii::t('medadmin', 'Статус') ?></th>
                <th><?= Yii::t('medadmin', 'Текст') ?></th>
            </tr></thead>
            <tbody>
            <?php foreach ($notifications as $n): ?>
                <tr>
                    <td class="text-nowrap small"><?= date('d.m.Y H:i', $n['created_at']) ?></td>
                    <td><span class="badge text-bg-<?= $n['channel'] === 'sms' ? 'secondary' : 'info' ?>"><?= $n['channel'] === 'sms' ? 'SMS' : 'Email' ?></span></td>
                    <td class="small"><?= Html::encode($n['kind_label']) ?><?php if ($n['ref_label'] !== null): ?><div class="text-muted"><?= Html::encode($n['ref_label']) ?></div><?php endif; ?></td>
                    <td class="small text-break"><?= Html::encode($n['address']) ?></td>
                    <td class="small">
                        <span class="badge text-bg-<?= NotificationHistory::STATUS_TONE[$n['status']] ?? 'secondary' ?>"><?= Html::encode($n['status_label']) ?></span>
                        <?php if ($n['sent_at'] !== null): ?><div class="text-muted"><?= date('d.m.Y H:i', $n['sent_at']) ?></div><?php endif; ?>
                        <?php if ($n['attempts'] > 1 || $n['status'] === 'failed'): ?><div class="text-muted"><?= Yii::t('medadmin', 'попыток: {n}', ['n' => $n['attempts']]) ?></div><?php endif; ?>
                        <?php if ($n['error'] !== null): ?><div class="text-danger"><?= Html::encode(\common\components\i18n\Tr::out($n['error'])) ?></div><?php endif; ?>
                    </td>
                    <td class="small"><details><summary class="text-muted"><?= Html::encode($n['subject'] ?? mb_strimwidth($n['text'], 0, 40, '…')) ?></summary><div class="mt-1" style="white-space:pre-line"><?= Html::encode($n['text']) ?></div></details></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div></div>
    <?php endif; ?>
    </div>
</div>
