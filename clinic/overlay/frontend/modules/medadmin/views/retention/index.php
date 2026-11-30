<?php
// namespace frontend\modules\medadmin\views\retention

use common\components\retention\RetentionPolicy;
use common\components\retention\RetentionService;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var string $filter */
/** @var array<string,string> $filters */
/** @var array<int,array<string,mixed>> $rows */
/** @var common\models\RetentionRequest[] $requests */
/** @var array<int,string> $names */
/** @var array<string,int> $counts */
/** @var string $archivePolicy */
/** @var string $documentPolicy */

$this->title = Yii::t('medadmin', 'Сроки хранения');
$this->params['breadcrumbs'][] = $this->title;
$policyLabels = Yii::$app->settings->definitions();
$archiveLabel = $policyLabels['storage.expiry_policy']['options'][$archivePolicy] ?? $archivePolicy;
$documentLabel = $policyLabels['document.expiry_policy']['options'][$documentPolicy] ?? $documentPolicy;
?>
<div class="medadmin-retention-index ma-page">
    <div class="card ma-head mb-3"><div class="card-body">
    <h1><?= Html::encode($this->title) ?></h1>
    <p class="text-muted"><?= Yii::t('medadmin', 'Когда срок хранения истекает, воркер {worker} действует по настройке: архивы — «{archives}», документы — «{documents}».', ['worker' => '<code>retention</code>', 'archives' => Html::encode($archiveLabel), 'documents' => Html::encode($documentLabel)]) ?>
        <?= Yii::t('medadmin', 'Здесь можно продлить срок, задать дату, закрепить бессрочно или вернуть скрытое пациенту (то же есть в карточке пациента). Все действия записываются в журнал аудита.') ?></p>
    <div class="ma-pills">
        <?php foreach ($filters as $code => $label): ?>
            <?= Html::a(Html::encode(Yii::t('medadmin', $label)) . ' <span class="badge text-bg-light">' . (int) ($counts[$code] ?? 0) . '</span>', ['index', 'filter' => $code], ['class' => 'btn btn-sm ' . ($filter === $code ? 'btn-primary' : 'btn-outline-secondary')]) ?>
        <?php endforeach; ?>
    </div>
    </div></div>

    <?php /* success уже показывает общий макет; здесь только danger, которого в макете нет */ ?>
    <?php if (Yii::$app->session->hasFlash('danger')): ?>
        <div class="alert alert-danger ma-flash" role="alert"><?= Html::encode(Yii::$app->session->getFlash('danger')) ?></div>
    <?php endif; ?>

    <?php if ($filter === 'requests'): ?>
        <p class="text-muted small"><?= Yii::t('medadmin', 'Заявки пациентов «Подготовить образ» (политика архивов «удалить с кнопкой»). Отклонить заявку нельзя: клиника сама заново скачивает исследование из PACS, упаковывает и выгружает.') ?></p>
        <div class="card"><div class="card-body p-0">
            <table class="table table-sm table-striped mb-0 align-middle">
                <thead><tr><th class="ps-3"><?= Yii::t('medadmin', 'Когда') ?></th><th><?= Yii::t('medadmin', 'Пациент') ?></th><th><?= Yii::t('medadmin', 'Исследование') ?></th><th><?= Yii::t('medadmin', 'Состояние') ?></th></tr></thead>
                <tbody>
                <?php foreach ($requests as $r): ?>
                    <tr>
                        <td class="ps-3 text-nowrap"><?= Html::encode(date('d.m.Y H:i', (int) $r->requested_at)) ?></td>
                        <td><?= Html::a(Html::encode($names[(int) $r->patient_id] ?? ('№' . $r->patient_id)), ['patient/view', 'id' => $r->patient_id]) ?></td>
                        <td class="small text-muted"><?= Html::encode($r->study_uid) ?></td>
                        <td><span class="badge text-bg-<?= ['new' => 'info', 'done' => 'success', 'error' => 'danger'][$r->status] ?? 'secondary' ?>"><?= Html::encode(['new' => Yii::t('medadmin', 'принято'), 'done' => Yii::t('medadmin', 'принято в работу'), 'error' => Yii::t('medadmin', 'не выполнено')][$r->status] ?? $r->status) ?></span>
                            <?php if ($r->note): ?><div class="small text-muted"><?= Html::encode(\common\components\i18n\Tr::out($r->note)) ?></div><?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($requests === []): ?><tr><td colspan="4" class="ps-3 text-muted py-3"><?= Yii::t('medadmin', 'Заявок нет.') ?></td></tr><?php endif; ?>
                </tbody>
            </table>
        </div></div>
    <?php else: ?>
        <div class="card"><div class="card-body p-0">
            <table class="table table-sm table-striped mb-0 align-middle">
                <thead><tr><th class="ps-3"><?= Yii::t('medadmin', 'Пациент') ?></th><th><?= Yii::t('medadmin', 'Что') ?></th><th><?= Yii::t('medadmin', 'Срок') ?></th><th></th></tr></thead>
                <tbody>
                <?php foreach ($rows as $r): ?>
                    <tr>
                        <td class="ps-3"><?= Html::a(Html::encode($names[$r['patient_id']] ?? ('№' . $r['patient_id'])), ['patient/view', 'id' => $r['patient_id']]) ?></td>
                        <td class="small"><?= Html::encode($r['title']) ?></td>
                        <td><?= $r['kind'] === 'archive_removed'
                            ? '<span class="badge text-bg-secondary">' . Yii::t('medadmin', 'архив удалён по сроку хранения') . '</span> <span class="small text-muted">' . Html::encode(date('d.m.Y', (int) $r['item']->removed_at)) . '</span>'
                            : $this->render('@frontend/modules/medadmin/views/patient/_retention', ['kind' => $r['kind'], 'item' => $r['item'], 'return' => 'index:' . $filter]) ?></td>
                        <td></td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($rows === []): ?><tr><td colspan="4" class="ps-3 text-muted py-3"><?= Yii::t('medadmin', 'Ничего нет.') ?></td></tr><?php endif; ?>
                </tbody>
            </table>
        </div></div>
    <?php endif; ?>
</div>
