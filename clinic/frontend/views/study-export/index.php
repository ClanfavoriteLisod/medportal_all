<?php
// namespace frontend\views\study_export

use common\models\StudyExport;
use yii\bootstrap5\LinkPager;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var yii\data\ActiveDataProvider $provider */
/** @var bool $all выгрузки всех сотрудников (право study_export.view_all) */

$this->title = Yii::t('medadmin', 'Мои выгрузки');
$this->params['breadcrumbs'][] = $this->title;
$fmt = Yii::$app->formatter;
$badge = [StudyExport::SENT => 'success', StudyExport::ERROR => 'danger', StudyExport::EXPIRED => 'secondary', StudyExport::DELETED => 'secondary'];
?>
<div class="medadmin-study-export-index ma-page">
    <div class="card ma-head mb-3"><div class="card-body">
        <h1><?= Html::encode($this->title) ?></h1>
        <p class="text-muted mb-0"><?= $all ? Yii::t('medadmin', 'Выгрузки исследований для описания всех сотрудников, новые сверху.') : Yii::t('medadmin', 'Ваши выгрузки исследований для описания (и отправленные вам), новые сверху.') ?>
            <?= Yii::t('medadmin', 'Новая выгрузка — в карточке пациента, вкладка «Выгрузка для описания»: отметьте исследования галочками.') ?></p>
    </div></div>

    <?php foreach (['danger' => 'danger'] as $k => $cls): // success показывает общий макет ?>
        <?php if (Yii::$app->session->hasFlash($k)): ?><div class="alert alert-<?= $cls ?> ma-flash" role="alert"><?= Html::encode(Yii::$app->session->getFlash($k)) ?></div><?php endif; ?>
    <?php endforeach; ?>

    <div class="card"><div class="card-body" id="se-list">
    <?php if ($provider->getTotalCount() === 0): ?>
        <p class="text-muted mb-0"><?= Yii::t('medadmin', 'Выгрузок нет.') ?></p>
    <?php else: ?>
        <div class="table-responsive"><table class="table table-sm align-middle">
            <thead><tr>
                <th><?= Yii::t('medadmin', 'Создано') ?></th><th><?= Yii::t('medadmin', 'Пациент') ?></th><th><?= Yii::t('medadmin', 'Исследования') ?></th>
                <th><?= Yii::t('medadmin', 'Кому') ?></th><th><?= Yii::t('medadmin', 'Статус') ?></th><th><?= Yii::t('medadmin', 'Ссылка') ?></th><th></th>
            </tr></thead>
            <tbody>
            <?php foreach ($provider->getModels() as $e): /** @var StudyExport $e */ ?>
                <tr>
                    <td class="small text-nowrap"><?= $fmt->asDatetime($e->created_at, 'php:d.m.Y H:i') ?><?php if ($all && $e->creator !== null): ?><div class="text-muted"><?= Html::encode($e->creator->getDisplayName()) ?></div><?php endif; ?></td>
                    <td><?= $e->patient !== null ? Html::a(Html::encode((string) $e->patient->fullname ?: ('#' . $e->patient_id)), ['/patient/view', 'id' => $e->patient_id, '#' => 'pv-export']) : '#' . (int) $e->patient_id ?>
                        <div class="small text-muted">MOID <?= Html::encode((string) $e->patient?->moid) ?></div></td>
                    <td class="small"><?php foreach ($e->items as $it): ?><div><?= Html::encode($it->line()) ?></div><?php endforeach; ?>
                        <?php if ($e->comment): ?><div class="text-muted fst-italic"><?= Html::encode($e->comment) ?></div><?php endif; ?></td>
                    <td class="small"><?= Html::encode((string) $e->recipient_email) ?>
                        <?php if ($e->mail_status === 'failed'): ?><div class="text-danger" title="<?= Html::encode((string) $e->mail_error) ?>"><?= Yii::t('medadmin', 'письмо не отправлено') ?></div><?php endif; ?></td>
                    <td style="min-width:16rem"><?php if (in_array($e->status, [StudyExport::QUEUED, StudyExport::PACKING, StudyExport::UPLOADING, StudyExport::ERROR], true) || $e->mail_status === 'failed'): ?>
                        <?= $this->render('@frontend/views/patient/_study-steps', [
                            'pipe' => \common\components\export\StudyExportSteps::of($e), 'pipeErr' => \common\components\export\StudyExportSteps::error($e),
                            'title' => Yii::t('medadmin', 'Ход выгрузки: скачивание из PACS, сжатие, архив, на сервер, письмо'),
                        ]) ?>
                    <?php else: ?>
                        <span class="badge text-bg-<?= $badge[$e->status] ?? 'info' ?>"><?= Html::encode($e->statusLabel()) ?></span>
                    <?php endif; ?></td>
                    <td class="small"><?php if ($e->status === StudyExport::SENT && $e->link): ?>
                        <?= Html::a(Yii::t('medadmin', 'скачать'), $e->link, ['target' => '_blank', 'rel' => 'noopener']) ?> · <?= sprintf('%.1f', (int) $e->size / 1048576) ?> <?= Yii::t('medadmin', 'МБ') ?>
                        <div class="text-muted"><?= Yii::t('medadmin', 'до {date}', ['date' => $fmt->asDatetime((int) $e->expires_at, 'php:d.m.Y H:i')]) ?></div>
                    <?php endif; ?></td>
                    <td class="text-end text-nowrap">
                        <?php if ($e->status === StudyExport::ERROR): ?><?= Html::a(Yii::t('medadmin', 'Повторить'), ['retry', 'id' => $e->id], ['class' => 'btn btn-sm btn-outline-primary', 'data-method' => 'post']) ?><?php endif; ?>
                        <?php if ($e->status === StudyExport::SENT): ?>
                            <?= Html::a(Yii::t('medadmin', 'Письмо ещё раз'), ['resend', 'id' => $e->id], ['class' => 'btn btn-sm btn-outline-secondary', 'data-method' => 'post']) ?>
                            <?= Html::a(Yii::t('medadmin', 'Удалить с сервера'), ['delete', 'id' => $e->id], ['class' => 'btn btn-sm btn-outline-danger', 'data-method' => 'post', 'data-confirm' => Yii::t('medadmin', 'Удалить архив с сервера? Ссылка перестанет работать.')]) ?>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?= LinkPager::widget(['pagination' => $provider->pagination]) ?>
    <?php endif; ?>
    </div></div>
</div>
<?php \common\components\web\ViewScript::js($this, '@frontend/assets/js/list-refresh.js', ['id' => 'se-list', 'fastMs' => 1000 * max(1, min(60, (int) Yii::$app->settings->get('medadmin.refresh_seconds'))), 'slowMs' => 60000]); ?>
