<?php
// namespace frontend\views\patient

use common\components\patient\EventText;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var string $feed events (действия сотрудников) | activity (действия пациента на портале) */
/** @var array $rows записи порции: PatientEvent[] или PortalActivity[] */
/** @var array $names подписи исследований и документов для журнала портала (PortalActivity::names) */
/** @var array<string,string> $labels подписи исследований по UID для текстов событий сотрудников */
/** @var array<int,string> $who имена сотрудников по id */
?>
<?php foreach ($rows as $r): ?>
    <?php if ($feed === 'events'): ?>
        <tr>
            <td class="text-nowrap"><?= Html::encode(date('d.m.Y H:i', (int) $r->created_at)) ?></td>
            <td><?php if ((int) ($r->auto ?? 0) === 1): // сделано системой следом за действием сотрудника ?><span class="badge text-bg-secondary fw-normal" title="<?= Html::encode(Yii::t('medadmin', 'Сделано автоматически следом за действием сотрудника')) ?>"><?= Yii::t('medadmin', 'авто') ?></span><?= $r->user_id ? ' <span class="text-muted small">' . Html::encode($who[(int) $r->user_id] ?? '#' . (int) $r->user_id) . '</span>' : '' ?><?php else: ?><?= Html::encode($r->user_id ? ($who[(int) $r->user_id] ?? '#' . (int) $r->user_id) : Yii::t('medadmin', 'система')) ?><?php endif; ?></td>
            <td><span class="badge text-bg-light border fw-normal"><?= Html::encode(EventText::section((string) $r->entity)) ?></span></td>
            <td><?= Html::encode((string) EventText::replace($r->detail, $labels)) ?><?php if ($r->entity === \common\models\PatientEvent::STUDY && isset($labels[(string) $r->entity_key]) && !str_contains((string) $r->detail, (string) $r->entity_key)): // какое исследование ?><div class="small text-muted"><?= Html::encode($labels[(string) $r->entity_key]) ?></div><?php endif; ?></td>
        </tr>
    <?php else: $d = $r->info(); $ip = (string) ($d['ip'] ?? ''); ?>
        <tr class="<?= $r->isWarning() ? 'table-warning' : '' ?>">
            <td class="text-nowrap"><?= Html::encode(date('d.m.Y H:i', (int) $r->created_at)) ?></td>
            <td><?= Html::encode($r->label($names)) ?></td>
            <td class="text-muted"><?= Html::encode($ip) ?></td>
        </tr>
    <?php endif; ?>
<?php endforeach; ?>
