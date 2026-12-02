<?php
// namespace frontend\modules\medadmin\views\download

use common\models\PacsDownloadJob;
use common\models\StudyArchive;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var common\models\PacsDownloadJob[] $jobs */
/** @var array<int,string> $names */
/** @var array<int,common\models\StudyArchive> $archives */
/** @var bool $showPatient */
/** @var array<string,string> $labels study_iuid => понятная подпись исследования (тип · дата); если нет — берётся имя архива */
/** @var int|null $back ИД пациента: после действия вернуться в его карточку (вкладка «Скачивания из PACS») */

$labels = PacsDownloadJob::statusLabels();
$class = ['queued' => 'info', 'running' => 'primary', 'downloaded' => 'warning', 'compressing' => 'primary', 'compressed' => 'warning', 'preparing' => 'primary', 'done' => 'success', 'error' => 'danger', 'cancelled' => 'secondary'];

$labels = $labels ?? [];
$isAdmin = Yii::$app->user->can('manageSystem'); // журналы заданий — системная информация, только для роли admin
?>
<div class="ma-rows">
<?php foreach ($jobs as $j): ?>
    <div class="card ma-row" id="job-<?= (int) $j->id ?>"><div class="card-body"><div class="row g-3">
        <div class="col-xl-3 col-md-6"><div class="pv-sub">
            <div class="pv-cap"><?= Yii::t('medadmin', 'Задание') ?> № <?= (int) $j->id ?></div>
            <?php if ($showPatient): ?><div class="pv-study-title"><?= $j->patient_id ? Html::a(Html::encode($names[$j->patient_id] ?? '#' . $j->patient_id), ['patient/view', 'id' => $j->patient_id]) : '—' ?></div><?php endif; ?>
            <?php $arN = $archives[(int) $j->id] ?? null; ?>
            <div class="pv-study-title mb-1" title="<?= Yii::t('medadmin', 'Исследование') ?>"><?= Html::encode($labels[$j->study_iuid] ?? (($arN !== null && $arN->name) ? $arN->name : Yii::t('medadmin', 'Исследование'))) ?></div>
            <?php if ($isAdmin): ?><details class="small"><summary class="text-muted">UID</summary><code class="user-select-all"><?= Html::encode($j->study_iuid) ?></code></details><?php endif; ?>
            <div class="small text-muted mt-1"><?= Yii::t('medadmin', 'Создано') ?> <?= Html::encode(date('d.m.Y H:i', (int) $j->created_at)) ?> · <?= Yii::t('medadmin', 'попыток:') ?> <?= (int) $j->attempts ?></div>
        </div></div>
        <div class="col-xl-2 col-md-6"><div class="pv-sub">
            <div class="pv-cap"><?= Yii::t('medadmin', 'Ход') ?></div>
            <div><span class="badge text-bg-<?= $class[$j->status] ?? 'secondary' ?>"><?= Html::encode($labels[$j->status] ?? $j->status) ?></span></div>
            <div class="mt-2"><?= $j->files_got !== null ? Yii::t('medadmin', '{done} из {total}', ['done' => (int) $j->files_got, 'total' => (int) $j->files_expected]) : '—' ?><?php if ($j->warningText() !== ''): ?><div class="small text-warning"><?= Html::encode($j->warningText()) ?></div><?php endif; ?>
                        <?php if ($j->status === 'compressing' && $j->compress_total): ?>
                            <div class="small text-muted text-nowrap"><?= Yii::t('medadmin', 'сжато') ?> <?= (int) $j->compress_done ?> <?= Yii::t('medadmin', 'из') ?> <?= (int) $j->compress_total ?> (<?= (int) min(100, floor(100 * (int) $j->compress_done / max(1, (int) $j->compress_total))) ?>%)</div>
                        <?php elseif ($j->status === 'preparing' && $j->prepare_total): ?>
                            <div class="small text-muted text-nowrap"><?= Yii::t('medadmin', 'кадров {done} из {total} ({pct}%)', ['done' => (int) $j->prepare_done, 'total' => (int) $j->prepare_total, 'pct' => (int) min(100, floor(100 * (int) $j->prepare_done / max(1, (int) $j->prepare_total)))]) ?></div>
                        <?php elseif ($j->compress_before): ?>
                            <div class="small text-muted text-nowrap" title="<?= Yii::t('medadmin', 'сжатие снимков без потерь') ?>"><?= Yii::t('medadmin', 'сжатие: {from} → {to}', ['from' => Html::encode(Yii::$app->formatter->asShortSize((int) $j->compress_before, 1)), 'to' => Html::encode(Yii::$app->formatter->asShortSize((int) $j->compress_after, 1))]) ?></div>
                        <?php endif; ?></div>
        </div></div>
        <div class="col-xl-4 col-md-6"><div class="pv-sub">
            <div class="pv-cap"><?= Yii::t('medadmin', 'Архив') ?></div>
            <div class="small">
                        <?php $ar = $archives[(int) $j->id] ?? null; ?>
                        <?php if ($ar !== null): ?>
                            <span class="badge text-bg-<?= ['queued' => 'info', 'running' => 'primary', 'ready' => 'success', 'error' => 'danger'][$ar->status] ?? 'secondary' ?>"><?= Html::encode(StudyArchive::statusLabels()[$ar->status] ?? $ar->status) ?></span>
                            <?php if ($ar->name): ?><div><code><?= Html::encode($ar->name) ?>.zip</code><?= $ar->size !== null ? ' · ' . Html::encode(Yii::$app->formatter->asShortSize((int) $ar->size, 1)) : '' ?></div><?php endif; ?>
                            <?php if ($ar->status === 'ready'): ?>
                                <details><summary class="text-muted"><?= Yii::t('medadmin', 'пароль') ?></summary><code><?= Html::encode($ar->plainPassword()) ?></code></details>
                            <?php elseif ($ar->error): ?>
                                <div class="text-danger"><?= Html::encode(\common\components\i18n\Tr::out($ar->error)) ?></div>
                            <?php endif; ?>
                            <?php if ($ar->status === 'error'): ?>
                                <?php if (\frontend\modules\medadmin\Module::can('download/archive-retry')): ?><?= Html::beginForm(['/medadmin/download/archive-retry', 'id' => $ar->id, 'back' => $back], 'post', ['class' => 'd-inline']) ?><?= Html::submitButton(Yii::t('medadmin', 'Повторить упаковку'), ['class' => 'btn btn-sm btn-outline-primary']) ?><?= Html::endForm() ?><?php endif; ?>
                            <?php endif; ?>
                            <?php if ($ar->status === 'ready' && $ar->upload_status === 'uploaded' && $j->patient_id && !\common\components\pacs\ArchiveUploadService::isExpired($ar->expires_at !== null ? (int) $ar->expires_at : null, time())): ?>
                                <div><?= Html::a(Yii::t('medadmin', 'Загрузить архив'), ['study/archive-download', 'id' => $j->patient_id, 'iuid' => $j->study_iuid], ['target' => '_blank', 'rel' => 'noopener']) ?></div>
                            <?php endif; ?>
                            <?php if ($ar->status === 'ready'): ?>
                                <div>
                                    <span class="badge text-bg-<?= ['pending' => 'info', 'uploading' => 'primary', 'uploaded' => 'success', 'error' => 'danger'][$ar->upload_status] ?? 'secondary' ?>"><?= Html::encode(StudyArchive::uploadLabels()[$ar->upload_status] ?? $ar->upload_status) ?></span>
                                    <?= $ar->upload_status === 'uploaded' ? ($ar->expires_at ? Yii::t('medadmin', 'хранится до {date}', ['date' => Html::encode(date('d.m.Y', (int) $ar->expires_at))]) : Yii::t('medadmin', 'срок хранения не ограничен')) : '' ?>
                                    <?= $ar->upload_error ? '<span class="text-danger">' . Html::encode(\common\components\i18n\Tr::out((string) \common\components\pacs\StudyPipeline::visibleError($ar->upload_error))) . '</span>' : '' ?>
                                    <?php if ($ar->upload_status === 'error'): ?>
                                        <?php if (\frontend\modules\medadmin\Module::can('download/upload-retry')): ?><?= Html::beginForm(['/medadmin/download/upload-retry', 'id' => $ar->id, 'back' => $back], 'post', ['class' => 'd-inline']) ?><?= Html::submitButton(Yii::t('medadmin', 'Повторить выгрузку'), ['class' => 'btn btn-sm btn-outline-primary']) ?><?= Html::endForm() ?><?php endif; ?>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                            <?php if ($isAdmin && $ar->log): ?><details><summary class="text-muted"><?= Yii::t('medadmin', 'журнал архива') ?></summary><pre class="small mb-0" style="white-space:pre-wrap"><?= Html::encode($ar->log) ?></pre></details><?php endif; ?>
                        <?php else: ?>—<?php endif; ?>
                    </div>
        </div></div>
        <div class="col-xl-3 col-md-6"><div class="pv-sub">
            <div class="pv-cap"><?= Yii::t('medadmin', 'Причина и журнал') ?></div>
            <div class="small">
                        <?= $j->error ? '<span class="text-danger">' . Html::encode(\common\components\i18n\Tr::out($j->error)) . '</span>' : '' ?>
                        <?php if ($isAdmin && $j->log): ?>
                            <details><summary class="text-muted"><?= Yii::t('medadmin', 'журнал') ?></summary><pre class="small mb-0" style="white-space:pre-wrap"><?= Html::encode($j->log) ?></pre></details>
                        <?php endif; ?>
                        <?php if ($isAdmin && $j->compress_log): ?>
                            <details><summary class="text-muted"><?= Yii::t('medadmin', 'журнал сжатия') ?></summary><pre class="small mb-0" style="white-space:pre-wrap"><?= Html::encode($j->compress_log) ?></pre></details>
                        <?php endif; ?>
                        <?php if ($isAdmin && $j->prepare_log): ?>
                            <details><summary class="text-muted"><?= Yii::t('medadmin', 'журнал подготовки') ?></summary><pre class="small mb-0" style="white-space:pre-wrap"><?= Html::encode($j->prepare_log) ?></pre></details>
                        <?php endif; ?>
                    </div>
            <div class="mt-2">
                        <?php if (in_array($j->status, ['error', 'cancelled'], true)): ?>
                            <?php if (\frontend\modules\medadmin\Module::can('download/retry')): ?><?= Html::beginForm(['/medadmin/download/retry', 'id' => $j->id, 'back' => $back], 'post', ['class' => 'd-inline']) ?><?= Html::submitButton(Yii::t('medadmin', 'Повторить'), ['class' => 'btn btn-sm btn-outline-primary']) ?><?= Html::endForm() ?><?php endif; ?>
                        <?php elseif (in_array($j->status, ['queued', 'downloaded', 'compressing', 'compressed', 'preparing'], true)): ?>
                            <?php if (\frontend\modules\medadmin\Module::can('download/cancel')): ?><?= Html::beginForm(['/medadmin/download/cancel', 'id' => $j->id, 'back' => $back], 'post', ['class' => 'd-inline']) ?><?= Html::submitButton(Yii::t('medadmin', 'Отменить'), ['class' => 'btn btn-sm btn-outline-secondary']) ?><?= Html::endForm() ?><?php endif; ?>
                        <?php endif; ?>
                    </div>
        </div></div>
    </div></div></div>
<?php endforeach; ?>
<?php if ($jobs === []): ?>
    <div class="card"><div class="card-body text-muted"><?= Yii::t('medadmin', 'Заданий нет. Они появляются, когда мед.администратор подтверждает исследование.') ?></div></div>
<?php endif; ?>
</div>
