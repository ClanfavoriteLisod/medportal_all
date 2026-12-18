<?php
// namespace frontend\views\study_export

use common\models\StudyExport;
use yii\helpers\Html;

/**
 * Вкладка «Выгрузка для описания» карточки (ExportBlock; spec/STUDY-EXPORT.md): компактная таблица исследований PACS по всем MOID пациента
 * с галочками, «Документы для врача» (по праву), кому письмо, комментарий, «Выгрузить для описания», прежние выгрузки пациента. Галочки — assets/js/study-export.js.
 */

/** @var yii\web\View $this */
/** @var common\models\Patient $patient */
/** @var array{configured:bool,ids:string[],studies:array,error:?string,warnings?:string[]} $pacs */
/** @var StudyExport[] $exports прежние выгрузки пациента */
/** @var array<int,string> $recipients кому можно отправить письмо */
/** @var Medportal\Documents\Models\Document[]|null $docs документы пациента для блока «Документы для врача»; null — блока нет (нет права) */

$fmt = Yii::$app->formatter;
$date = static function (?string $v): string {
    return preg_match('/^(\d{4})-?(\d{2})-?(\d{2})/', (string) $v, $m) === 1 ? "$m[3].$m[2].$m[1]" : '';
};
$exported = []; // study_iuid => последняя выгрузка с этим исследованием
foreach (array_reverse($exports) as $e0) {
    foreach ($e0->items as $it0) {
        $exported[$it0->study_iuid] = $e0;
    }
}
?>
    <?php if (!$pacs['configured']): ?>
        <div class="card"><div class="card-body text-muted"><?= Yii::t('medadmin', 'Подключение к PACS не настроено (backend → Интеграции → PACS).') ?></div></div>
    <?php elseif ($pacs['error'] !== null): ?>
        <div class="card"><div class="card-body text-danger"><?= Html::encode(\Medportal\Core\I18n\Tr::out($pacs['error'])) ?></div></div>
    <?php elseif ($pacs['studies'] === []): ?>
        <div class="card"><div class="card-body text-muted"><?= Yii::t('medadmin', 'Исследований не найдено.') ?></div></div>
    <?php else: ?>
        <?php foreach ($pacs['warnings'] ?? [] as $w): ?><div class="alert alert-warning py-2"><?= Html::encode($w) ?></div><?php endforeach; ?>
        <?= Html::beginForm(['/study-export/create', 'patient' => $patient->id], 'post', ['id' => 'se-form', 'enctype' => 'multipart/form-data']) ?>
        <div class="card mb-3"><div class="card-body">
            <div class="table-responsive"><table class="table table-sm table-hover align-middle mb-0">
                <thead><tr>
                    <th style="width:2rem"><input type="checkbox" class="form-check-input" id="se-all" title="<?= Html::encode(Yii::t('medadmin', 'Все')) ?>"></th>
                    <th><?= Yii::t('medadmin', 'Дата') ?></th><th><?= Yii::t('medadmin', 'Модальность') ?></th><th><?= Yii::t('medadmin', 'Описание') ?></th>
                    <th class="text-end"><?= Yii::t('medadmin', 'Серий / снимков') ?></th><th>Patient ID</th><th><?= Yii::t('medadmin', 'Выгружалось') ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($pacs['studies'] as $st): $iuid = (string) $st['study_iuid']; ?>
                    <tr>
                        <td><input type="checkbox" class="form-check-input se-row" name="iuids[]" value="<?= Html::encode($iuid) ?>" id="se-<?= md5($iuid) ?>"></td>
                        <td class="text-nowrap"><label for="se-<?= md5($iuid) ?>" class="mb-0"><?= Html::encode($date((string) ($st['study_datetime'] ?? ''))) ?></label></td>
                        <td><?= Html::encode(str_replace('\\', ', ', (string) ($st['mods_in_study'] ?? ''))) ?></td>
                        <td><?= Html::encode((string) ($st['study_desc'] ?? '')) ?></td>
                        <td class="text-end text-nowrap small"><?= (int) ($st['num_series'] ?? 0) ?> / <?= (int) ($st['num_instances'] ?? 0) ?></td>
                        <td class="small"><code><?= Html::encode((string) ($st['pat_id'] ?? '')) ?></code>
                            <?php if (!empty($st['external'])): ?><span class="badge text-bg-secondary"><?= Yii::t('medadmin', 'чужое') ?></span><?php endif; ?>
                            <?php if (!empty($st['internal'])): ?><span class="badge text-bg-info"><?= Html::encode(Yii::t('medadmin', 'внутреннее ({tail})', ['tail' => (string) ($st['moid_tail'] ?? '')])) ?></span><?php endif; ?></td>
                        <td class="small text-muted"><?= isset($exported[$iuid]) ? $fmt->asDatetime((int) $exported[$iuid]->created_at, 'php:d.m.Y') : '' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        </div></div>
        <?php if ($docs !== null): $own = (bool) Yii::$app->settings->get('study_export.docs_own'); ?>
        <div class="card mb-3" id="se-docs" data-auto="<?= Yii::$app->settings->get('study_export.docs_auto') ? '1' : '0' ?>"><div class="card-body">
            <h2 class="h6"><?= Yii::t('medadmin', 'Документы для врача') ?></h2>
            <?php if ($docs === []): ?>
                <div class="small text-muted mb-2"><?= Yii::t('medadmin', 'У пациента нет документов.') ?></div>
            <?php else: ?>
                <?php foreach ($docs as $d): $sid = 'se-doc-' . (int) $d->id;
                    $studies = array_values(array_map(static fn ($l) => (string) $l->target_id, array_filter($d->links, static fn ($l) => $l->target === 'study'))); ?>
                    <div class="form-check small">
                        <input type="checkbox" class="form-check-input se-doc" name="doc_ids[]" value="<?= (int) $d->id ?>" id="<?= $sid ?>" data-studies="<?= Html::encode(json_encode($studies)) ?>">
                        <label class="form-check-label" for="<?= $sid ?>"><?= Html::encode(\Medportal\Documents\View::title($d)) ?>
                            <span class="text-muted">· <?= Html::encode(\Medportal\Documents\View::typeLabel($d)) ?><?= $studies !== [] ? ' · ' . Yii::t('medadmin', 'прикреплён к исследованию') : '' ?></span></label>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
            <?php if ((bool) Yii::$app->settings->get('study_export.docs_mis') && \Medportal\Core\Modules\ModuleRegistry::isEnabled('mis_document') && Yii::$app->user->can('mis_document.view')): ?>
                <div class="mt-2" id="se-mis-docs">
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-se-mis="<?= Html::encode(\yii\helpers\Url::to(['mis-document/pick', 'patientId' => $patient->id])) ?>"><?= Yii::t('medadmin', 'Документ из МИС, которого нет в карточке…') ?></button>
                    <div class="mt-1" id="se-mis-body"></div>
                </div>
            <?php endif; ?>
            <?php if ($own): ?>
                <div class="mt-2"><label class="form-label small mb-1"><?= Yii::t('medadmin', 'Свои файлы только для этой выгрузки (в карточку не попадут)') ?></label>
                    <input type="file" name="doc_files[]" multiple accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" class="form-control form-control-sm"></div>
            <?php endif; ?>
            <div class="form-text"><?= Yii::$app->settings->get('study_export.docs_auto')
                ? Yii::t('medadmin', 'Документы, прикреплённые к отмеченным исследованиям, отмечаются сами — отметку можно снять. Отмеченное ляжет в папку «Документы» архива.')
                : Yii::t('medadmin', 'Отмеченное ляжет в папку «Документы» архива.') ?></div>
        </div></div>
        <?php endif; ?>
        <div class="card mb-3"><div class="card-body"><div class="row g-2 align-items-end">
            <div class="col-lg-4"><label class="form-label small mb-1"><?= Yii::t('medadmin', 'Кому письмо') ?></label>
                <?= Html::dropDownList('recipient', (int) Yii::$app->user->id, $recipients, ['class' => 'form-select']) ?></div>
            <div class="col-lg-5"><label class="form-label small mb-1"><?= Yii::t('medadmin', 'Комментарий в письме') ?></label>
                <input type="text" name="comment" maxlength="500" class="form-control"></div>
            <div class="col-lg-3"><button type="submit" class="btn btn-primary w-100" id="se-submit" disabled><?= Yii::t('medadmin', 'Выгрузить для описания') ?></button></div>
            <div class="col-12 form-text"><?= Yii::t('medadmin', 'Отметьте исследования галочками: они соберутся в один архив, получатель получит письмо со ссылкой.') ?></div>
        </div></div></div>
        <?= Html::endForm() ?>
    <?php endif; ?>

    <?php if ($exports !== []): ?>
    <div class="card"><div class="card-body">
        <h2 class="h6"><?= Yii::t('medadmin', 'Выгрузки этого пациента') ?></h2>
        <div class="table-responsive"><table class="table table-sm align-middle mb-0 se-table">
        <colgroup><col style="width:9rem"><col style="width:34%"><col style="width:18%"><col style="width:8rem"><col style="width:7rem"><col style="width:17rem"></colgroup>
        <?php foreach ($exports as $e): $pipe = \common\components\export\StudyExportSteps::of($e); ?>
            <?php $busy = in_array($e->status, [StudyExport::QUEUED, StudyExport::PACKING, StudyExport::UPLOADING, StudyExport::ERROR], true) || $e->mail_status === 'failed'; ?>
            <tbody data-pv-block="export-<?= (int) $e->id ?>"<?= $busy ? ' class="se-busy"' : '' ?>>
            <tr>
                <td class="small text-nowrap"><?= $fmt->asDatetime((int) $e->created_at, 'php:d.m.Y H:i') ?></td>
                <td><?= $this->render('@frontend/views/study-export/_studies', ['e' => $e]) ?></td>
                <td class="small"><?= Html::encode((string) $e->recipient_email) ?></td>
                <td><span class="badge text-bg-<?= ['sent' => 'success', 'error' => 'danger', 'expired' => 'secondary', 'deleted' => 'secondary', 'cancelled' => 'secondary'][$e->status] ?? 'info' ?>"><?= Html::encode($e->statusLabel()) ?></span></td>
                <td class="small"><?= $e->status === StudyExport::SENT && $e->link ? Html::a(Yii::t('medadmin', 'скачать'), $e->link, ['target' => '_blank', 'rel' => 'noopener']) : '' ?></td>
                <td class="text-end"><?= $this->render('@frontend/views/study-export/_actions', ['e' => $e, 'back' => 'patient']) ?></td>
            </tr>
            <?php if (in_array($e->status, [StudyExport::QUEUED, StudyExport::PACKING, StudyExport::UPLOADING, StudyExport::ERROR], true) || $e->mail_status === 'failed'): ?>
            <tr class="se-progress"><td></td><td colspan="5"><?= $this->render('@frontend/views/patient/_study-steps', [
                'pipe' => $pipe, 'pipeErr' => \common\components\export\StudyExportSteps::error($e),
                'title' => Yii::t('medadmin', 'Ход выгрузки: скачивание из PACS, сжатие, архив, на сервер, письмо'),
            ]) ?></td></tr>
            <?php endif; ?>
            </tbody>
        <?php endforeach; ?>
        </table></div>
    </div></div>
    <?php endif; ?>
