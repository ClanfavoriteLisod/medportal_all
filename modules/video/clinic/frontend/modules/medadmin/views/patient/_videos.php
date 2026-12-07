<?php
// namespace frontend\modules\medadmin\views\patient

use common\components\video\VideoActions;
use common\components\video\VideoPipeline;
use common\models\PatientDocument;
use common\models\VideoRecord;
use common\models\VideoSource;
use frontend\modules\medadmin\Module;
use yii\helpers\Html;
use yii\helpers\Url;

/** @var yii\web\View $this */
/** @var common\models\Patient $patient */
/** @var VideoRecord[] $records записи пациента (без удалённых) */

$module = Module::current();
$w = $module?->workplaceModel();
$canAdd = Module::can('video/add');
$canDelete = Module::can('video/delete');
$canPublish = Module::can('video/publish');
$canRetry = Module::can('video/retry');
$userId = (int) Yii::$app->user->id;
$sources = $canAdd ? VideoSource::forWorkplace($w) : [];
$fmt = Yii::$app->formatter;
$docLinks = [];
if ($records !== []) {
    foreach ((new \yii\db\Query())->select(['video_id', 'n' => 'COUNT(*)'])->from('{{%video_document}}')->where(['video_id' => array_map(static fn ($r) => $r->id, $records)])->groupBy('video_id')->all() as $row) {
        $docLinks[(int) $row['video_id']] = (int) $row['n'];
    }
}
?>
    <div class="pv-pane d-none" id="pv-videos">
    <div class="card mb-3" id="videos"><div class="card-body">
        <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
            <div>
                <h2 class="h6 mb-1"><?= Yii::t('medadmin', 'Видео процедур') ?></h2>
                <div class="form-text"><?= Yii::t('medadmin', 'Запись из общей папки кабинета привязывается к пациенту вручную; файл копируется на сервер клиники, готовится и после публикации виден пациенту на портале. Исходник в общей папке не меняется.') ?></div>
            </div>
            <?php if ($canAdd && $sources !== []): ?>
                <button type="button" class="btn btn-primary btn-sm text-nowrap" data-bs-toggle="modal" data-bs-target="#video-add-modal"><?= Yii::t('medadmin', 'Додати відео') ?></button>
            <?php elseif ($canAdd): ?>
                <span class="text-muted small"><?= Yii::t('medadmin', 'Источников видео нет: их добавляет IT (backend → Модули → Видео процедур).') ?></span>
            <?php endif; ?>
        </div>
        <?php if ($records === []): ?>
            <p class="text-muted mb-0"><?= Yii::t('medadmin', 'Видео пока нет.') ?></p>
        <?php else: ?>
            <div class="table-responsive"><table class="table table-sm align-middle mb-0">
                <thead><tr>
                    <th><?= Yii::t('medadmin', 'Дата записи') ?></th><th><?= Yii::t('medadmin', 'Название') ?></th><th><?= Yii::t('medadmin', 'Статус') ?></th>
                    <th><?= Yii::t('medadmin', 'Врач') ?></th><th><?= Yii::t('medadmin', 'Файл') ?></th><th></th>
                </tr></thead>
                <tbody>
                <?php foreach ($records as $r): ?>
                    <tr id="video-<?= (int) $r->id ?>">
                        <td class="text-nowrap"><?= $r->recorded_at ? $fmt->asDatetime($r->recorded_at, 'php:d.m.Y H:i') : '—' ?></td>
                        <td>
                            <?php if ($r->poster_key !== null): ?><?= Html::a(Html::img(['video/watch', 'id' => $r->id, 'poster' => 1], ['alt' => '', 'loading' => 'lazy', 'class' => 'rounded me-2 float-start', 'style' => 'width:96px;height:54px;object-fit:cover']), ['video/watch', 'id' => $r->id], ['target' => '_blank', 'rel' => 'noopener', 'title' => Yii::t('medadmin', 'Смотреть')]) ?><?php endif; ?>
                            <?= Html::encode($r->title) ?><?= $r->duration ? ' <span class="small text-muted">' . gmdate($r->duration >= 3600 ? 'G:i:s' : 'i:s', (int) $r->duration) . '</span>' : '' ?><?= $r->mute ? ' <span class="badge text-bg-light border" title="' . Html::encode(Yii::t('medadmin', 'без звука')) . '">🔇</span>' : '' ?>
                            <?php if (!empty($docLinks[$r->id])): ?><div class="small text-muted"><?= Yii::t('medadmin', 'документов: {n}', ['n' => $docLinks[$r->id]]) ?></div><?php endif; ?>
                            <?php if ((string) $r->comment !== ''): ?><div class="small text-muted"><?= Html::encode((string) $r->comment) ?></div><?php endif; ?>
                        </td>
                        <td>
                            <span class="badge text-bg-<?= $r->statusTone() ?>"><?= Html::encode($r->statusLabel()) ?><?= $r->progress !== null && in_array($r->status, VideoRecord::ACTIVE, true) ? ' ' . (int) $r->progress . '%' : '' ?></span>
                            <?php if (in_array($r->status, VideoRecord::ACTIVE, true) && (string) $r->error !== ''): ?><div class="small text-warning"><?= Yii::t('medadmin', 'повтор: {msg}', ['msg' => Html::encode(\common\components\i18n\Tr::out((string) $r->error))]) ?></div><?php endif; ?>
                            <?php if ($r->status === VideoRecord::FAILED && (string) $r->error !== ''): ?><div class="small text-danger"><?= Html::encode(\common\components\i18n\Tr::out((string) $r->error)) ?></div><?php endif; ?>
                            <?php if ($r->storage_key !== null && in_array($r->status, [VideoRecord::PUBLISHED, VideoRecord::HIDDEN], true) && \common\components\retention\RetentionAdmin::videos()): // срок хранения — как у документов ?>
                                <?= $this->render('_retention', ['kind' => 'video', 'item' => $r, 'return' => 'patient:' . $patient->id]) ?>
                            <?php endif; ?>
                        </td>
                        <td class="small"><?= Html::encode($r->doctor?->getDisplayName() ?? '—') ?></td>
                        <td class="small text-muted text-break"><?= Html::encode(($r->source?->title ?? '—') . ': ' . $r->source_path) ?> · <?= $fmt->asShortSize((int) $r->size, 1) ?></td>
                        <td class="text-end text-nowrap">
                            <?php if ($r->storage_key !== null): ?>
                                <?= Html::a(VideoActions::staffPlayer() ? Yii::t('medadmin', 'Смотреть') : Yii::t('medadmin', 'Скачать'), ['video/watch', 'id' => $r->id], ['class' => 'btn btn-outline-secondary btn-sm', 'target' => '_blank', 'rel' => 'noopener']) ?>
                            <?php endif; ?>
                            <?php if ($canPublish && VideoActions::canPublish($r, $w, $userId)): ?>
                                <?= Html::beginForm(['video/publish', 'id' => $r->id], 'post', ['class' => 'd-inline'] + \common\components\cabinet\CabinetAuto::formAttrs($this, $patient)) ?><?= Html::submitButton(Yii::t('medadmin', 'Опубликовать'), ['class' => 'btn btn-success btn-sm']) ?><?= Html::endForm() ?>
                            <?php elseif ($canPublish && $r->status === VideoRecord::PUBLISHED): ?>
                                <?= Html::beginForm(['video/hide', 'id' => $r->id], 'post', ['class' => 'd-inline']) ?><?= Html::submitButton(Yii::t('medadmin', 'Скрыть'), ['class' => 'btn btn-outline-secondary btn-sm', 'data-confirm' => Yii::t('medadmin', 'Скрыть видео «{title}» от пациента?', ['title' => $r->title])]) ?><?= Html::endForm() ?>
                            <?php elseif ($r->status === VideoRecord::REVIEW): ?>
                                <span class="small text-muted"><?= VideoPipeline::publishPolicy($r->workplace) === 'medadmin' ? Yii::t('medadmin', 'публикуют мед.администраторы') : Yii::t('medadmin', 'публикует другой сотрудник') ?></span>
                            <?php endif; ?>
                            <?php if ($canRetry && $r->status === VideoRecord::FAILED): ?>
                                <?= Html::beginForm(['video/retry', 'id' => $r->id], 'post', ['class' => 'd-inline']) ?><?= Html::submitButton(Yii::t('medadmin', 'Повторить'), ['class' => 'btn btn-outline-primary btn-sm']) ?><?= Html::endForm() ?>
                            <?php endif; ?>
                            <?php if ($canDelete): ?>
                                <?= Html::beginForm(['video/delete', 'id' => $r->id], 'post', ['class' => 'd-inline']) ?>
                                <?= Html::submitButton(Yii::t('medadmin', 'Удалить'), ['class' => 'btn btn-outline-danger btn-sm', 'data-confirm' => Yii::t('medadmin', 'Удалить видео «{title}»? Исходник в общей папке останется.', ['title' => $r->title])]) ?>
                                <?= Html::endForm() ?>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
    </div></div>
    </div>
<?php if ($canAdd && $sources !== []):
    $last = (int) VideoRecord::find()->select('source_id')->where(['created_by' => $userId])->andWhere(['source_id' => array_map(static fn ($s) => $s->id, $sources)])->orderBy(['id' => SORT_DESC])->scalar();
    $presets = $w !== null ? array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $w->option('video.title_presets'))))) : [];
    $docs = [];
    foreach (PatientDocument::find()->where(['patient_id' => $patient->id, 'deleted_at' => null])->orderBy(['doc_date' => SORT_DESC, 'id' => SORT_DESC])->limit(100)->all() as $d) {
        $docs[] = ['id' => (int) $d->id, 'label' => $d->getTypeLabel() . ' · ' . $fmt->asDate($d->doc_date, 'php:d.m.Y') . ' · ' . $d->filename];
    }
    $doctors = VideoActions::doctors($w, $userId);
    \common\components\web\ViewScript::js($this, '@frontend/modules/medadmin/assets/js/video-add.js', [
        'browse' => Url::to(['video/browse', 'patientId' => $patient->id]),
        'preview' => Url::to(['video/preview']),
        'add' => Url::to(['video/add', 'patientId' => $patient->id]),
        'sources' => array_map(static fn ($s) => ['id' => (int) $s->id, 'title' => $s->title], $sources),
        'source' => $last ?: (int) $sources[0]->id,
    ]);
?>
<div class="modal fade" id="video-add-modal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <form class="modal-content" id="video-add-form" autocomplete="off">
            <div class="modal-header py-2">
                <h5 class="modal-title"><?= Yii::t('medadmin', 'Додати відео') ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= Html::encode(Yii::t('medadmin', 'Закрыть')) ?>"></button>
            </div>
            <div class="modal-body">
                <div class="row g-3">
                    <div class="col-lg-6">
                        <div class="row g-2 align-items-end mb-2">
                            <div class="col-12"><label class="form-label small mb-0"><?= Yii::t('medadmin', 'Источник') ?></label>
                                <select class="form-select form-select-sm" name="source" id="va-source"><?php foreach ($sources as $s): ?><option value="<?= (int) $s->id ?>"><?= Html::encode($s->title) ?></option><?php endforeach; ?></select></div>
                            <div class="col-4"><label class="form-label small mb-0"><?= Yii::t('medadmin', 'с') ?></label><input type="date" class="form-control form-control-sm" id="va-from" value="<?= date('Y-m-d', strtotime('-7 days')) ?>"></div>
                            <div class="col-4"><label class="form-label small mb-0"><?= Yii::t('medadmin', 'по') ?></label><input type="date" class="form-control form-control-sm" id="va-to"></div>
                            <div class="col-4"><label class="form-label small mb-0"><?= Yii::t('medadmin', 'Поиск') ?></label><input type="search" class="form-control form-control-sm" id="va-q" placeholder="<?= Html::encode(Yii::t('medadmin', 'папка, файл')) ?>"></div>
                        </div>
                        <div id="va-list" class="list-group small" style="max-height:52vh;overflow:auto"></div>
                        <div id="va-list-note" class="form-text"></div>
                    </div>
                    <div class="col-lg-6">
                        <video id="va-preview" controls preload="metadata" class="w-100 bg-dark rounded mb-2" style="max-height:32vh;display:none"></video>
                        <div id="va-picked" class="small text-muted mb-2"><?= Yii::t('medadmin', 'Выберите файл слева.') ?></div>
                        <div id="va-warn" class="alert alert-warning py-1 px-2 small d-none"></div>
                        <input type="hidden" name="path" id="va-path">
                        <input type="hidden" name="confirm" id="va-confirm" value="0">
                        <div class="mb-2"><label class="form-label small mb-0"><?= Yii::t('medadmin', 'Название') ?></label>
                            <input type="text" class="form-control form-control-sm" name="title" id="va-title" maxlength="255" required list="va-presets">
                            <datalist id="va-presets"><?php foreach ($presets as $p): ?><option value="<?= Html::encode($p) ?>"></option><?php endforeach; ?></datalist></div>
                        <div class="row g-2 mb-2">
                            <div class="col-6"><label class="form-label small mb-0"><?= Yii::t('medadmin', 'Дата и время записи') ?></label><input type="datetime-local" class="form-control form-control-sm" name="recorded_at" id="va-at"></div>
                            <div class="col-6"><label class="form-label small mb-0"><?= Yii::t('medadmin', 'Врач') ?></label><?= Html::dropDownList('doctor', isset($doctors[$userId]) ? $userId : null, $doctors, ['class' => 'form-select form-select-sm', 'required' => true, 'prompt' => isset($doctors[$userId]) ? null : Yii::t('medadmin', '— выберите врача —')]) ?></div>
                        </div>
                        <?php if ($docs !== []): ?>
                            <div class="mb-2"><label class="form-label small mb-0"><?= Yii::t('medadmin', 'Документы к видео (протокол, заключение) — необязательно') ?></label>
                                <div class="border rounded p-2" style="max-height:9rem;overflow:auto">
                                    <?php foreach ($docs as $d): ?><div class="form-check small"><input class="form-check-input" type="checkbox" name="documents[]" value="<?= $d['id'] ?>" id="va-doc-<?= $d['id'] ?>"><label class="form-check-label" for="va-doc-<?= $d['id'] ?>"><?= Html::encode($d['label']) ?></label></div><?php endforeach; ?>
                                </div></div>
                        <?php endif; ?>
                        <div class="mb-2"><label class="form-label small mb-0"><?= Yii::t('medadmin', 'Комментарий') ?></label><textarea class="form-control form-control-sm" name="comment" rows="2" maxlength="1000"></textarea></div>
                        <div class="form-check"><input class="form-check-input" type="checkbox" name="mute" value="1" id="va-mute"><label class="form-check-label" for="va-mute"><?= Yii::t('medadmin', 'Прибрать звук') ?></label></div>
                        <div id="va-error" class="alert alert-danger py-1 px-2 small mt-2 d-none"></div>
                    </div>
                </div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal"><?= Yii::t('medadmin', 'Отмена') ?></button>
                <button type="submit" class="btn btn-primary btn-sm" id="va-submit" disabled><?= Yii::t('medadmin', 'Привязать к пациенту') ?></button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>
