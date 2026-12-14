<?php
// namespace frontend\views\patient

use common\components\video\VideoActions;
use common\models\PatientDocument;
use common\models\VideoRecord;
use common\models\VideoSource;
use frontend\components\Cabinet;
use yii\helpers\Html;
use yii\helpers\Url;

/** @var yii\web\View $this */
/** @var common\models\Patient $patient */
/** @var VideoRecord[] $records записи пациента (без удалённых) */
/** @var array $docs документы пациента (PatientCard::docs: all, byStudy) */
/** @var frontend\components\PatientViewHelper $ui общие куски разметки (диалоги) */

$canAdd = Cabinet::can('video/add');
$canDelete = Cabinet::can('video/delete');
$canPublish = Cabinet::can('video/publish');
$canRetry = Cabinet::can('video/retry');
$canEdit = Cabinet::can('video/update');
$userId = (int) Yii::$app->user->id;
$sources = $canAdd ? VideoSource::forUser($userId) : [];
$fmt = Yii::$app->formatter;
$docLinks = []; // id видео => id прикреплённых документов
if ($records !== []) {
    foreach ((new \yii\db\Query())->select(['video_id', 'document_id'])->from('{{%video_document}}')->where(['video_id' => array_map(static fn ($r) => $r->id, $records)])->all() as $row) {
        $docLinks[(int) $row['video_id']][] = (int) $row['document_id'];
    }
}
$docById = [];
foreach ($docs['all'] ?? [] as $d) {
    $docById[(int) $d->id] = $d;
}
$canAttach = Cabinet::can('video/doc-attach');
$canDocFile = Cabinet::can('document/file');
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
            <div class="d-grid gap-3">
            <?php foreach ($records as $r): $attached = array_values(array_filter(array_map(static fn ($id) => $docById[$id] ?? null, $docLinks[$r->id] ?? []))); ?>
                <div class="card pv-study" id="video-<?= (int) $r->id ?>" data-pv-block="video-<?= (int) $r->id ?>"><div class="card-body"><div class="row g-3">
                    <div class="col-xl-3 col-md-6"><div class="pv-sub">
                        <div class="pv-cap"><?= Yii::t('medadmin', 'Видео') ?></div>
                        <?php if ($r->poster_key !== null): ?>
                            <?= Html::a(Html::img(['video/watch', 'id' => $r->id, 'poster' => 1], ['alt' => '', 'loading' => 'lazy', 'class' => 'rounded mb-2 w-100', 'style' => 'aspect-ratio:16/9;object-fit:cover']), ['video/watch', 'id' => $r->id], ['target' => '_blank', 'rel' => 'noopener', 'title' => Yii::t('medadmin', 'Смотреть')]) ?>
                        <?php endif; ?>
                        <div class="pv-study-title"><?= Html::encode($r->title) ?><?= $r->mute ? ' <span class="badge text-bg-light border" title="' . Html::encode(Yii::t('medadmin', 'без звука')) . '">🔇</span>' : '' ?></div>
                        <dl class="pv-kv">
                            <dt><?= Yii::t('medadmin', 'Дата записи') ?></dt><dd><?= $r->recorded_at ? $fmt->asDatetime($r->recorded_at, 'php:d.m.Y H:i') : '—' ?></dd>
                            <?php if ($r->duration): ?><dt><?= Yii::t('medadmin', 'Длительность') ?></dt><dd><?= gmdate($r->duration >= 3600 ? 'G:i:s' : 'i:s', (int) $r->duration) ?><?= $r->height ? ' · ' . (int) $r->height . 'p' : '' ?></dd><?php endif; ?>
                            <dt><?= Yii::t('medadmin', 'Врач') ?></dt><dd><?= Html::encode($r->doctor?->getDisplayName() ?? '—') ?></dd>
                            <dt><?= Yii::t('medadmin', 'Файл') ?></dt><dd class="small text-break"><?= Html::encode(($r->source?->title ?? '—') . ': ' . $r->source_path) ?> · <?= $fmt->asShortSize((int) $r->size, 1) ?></dd>
                            <?php if ((string) $r->comment !== ''): ?><dt><?= Yii::t('medadmin', 'Комментарий') ?></dt><dd><?= Html::encode((string) $r->comment) ?></dd><?php endif; ?>
                        </dl>
                        <?php if ($canEdit): $docOpts = VideoActions::doctors($r->source, $userId); if ($r->doctor_id && !isset($docOpts[(int) $r->doctor_id])) { $docOpts = [(int) $r->doctor_id => $r->doctor?->getDisplayName() ?? '#' . $r->doctor_id] + $docOpts; } ?>
                            <details class="small">
                                <summary><?= Yii::t('medadmin', 'изменить') ?></summary>
                                <?= Html::beginForm(['video/update', 'id' => $r->id], 'post', ['class' => 'mt-2']) ?>
                                    <label class="form-label mb-1"><?= Yii::t('medadmin', 'Название') ?></label>
                                    <?= Html::textInput('title', $r->title, ['class' => 'form-control form-control-sm mb-2', 'maxlength' => 255, 'required' => true, 'list' => 'vt-' . (int) $r->id]) ?>
                                    <datalist id="vt-<?= (int) $r->id ?>"><?php foreach ($r->source !== null ? (\common\components\lists\Lists::strings('video.titles', $r->source->listScope()) ?? []) : [] as $t): ?><option value="<?= Html::encode($t) ?>"><?php endforeach; ?></datalist>
                                    <label class="form-label mb-1"><?= Yii::t('medadmin', 'Дата записи') ?></label>
                                    <?= Html::input('datetime-local', 'recorded_at', $r->recorded_at ? date('Y-m-d\\TH:i', (int) $r->recorded_at) : '', ['class' => 'form-control form-control-sm mb-2']) ?>
                                    <label class="form-label mb-1"><?= Yii::t('medadmin', 'Врач') ?></label>
                                    <?= Html::dropDownList('doctor', (int) $r->doctor_id, $docOpts, ['class' => 'form-select form-select-sm mb-2']) ?>
                                    <label class="form-label mb-1"><?= Yii::t('medadmin', 'Комментарий') ?></label>
                                    <?= Html::textInput('comment', (string) $r->comment, ['class' => 'form-control form-control-sm mb-2', 'maxlength' => 1000]) ?>
                                    <?= Html::submitButton(Yii::t('medadmin', 'Сохранить'), ['class' => 'btn btn-primary btn-sm']) ?>
                                <?= Html::endForm() ?>
                            </details>
                        <?php endif; ?>
                    </div></div>

                    <div class="col-xl-3 col-md-6"><div class="pv-sub">
                        <div class="pv-cap"><?= Yii::t('medadmin', 'Статус') ?></div>
                        <?php if (in_array($r->status, VideoRecord::ACTIVE, true) || in_array($r->status, [VideoRecord::FAILED, VideoRecord::REVIEW], true)): // в работе, ошибка или ждёт публикации — ход по шагам, как у исследований ?>
                            <?= $this->render('_study-steps', [
                                'pipe' => \common\components\video\VideoSteps::of($r),
                                'pipeErr' => $r->status === VideoRecord::FAILED && (string) $r->error !== '' ? \common\components\i18n\Tr::out((string) $r->error) : null,
                                'title' => Yii::t('medadmin', 'Ход обработки: копирование из папки, подготовка, выгрузка в хранилище, публикация'),
                            ]) ?>
                        <?php else: ?>
                            <span class="badge text-bg-<?= $r->statusTone() ?>"><?= Html::encode($r->statusLabel()) ?></span>
                        <?php endif; ?>
                        <dl class="pv-kv mt-2">
                            <dt><?= Yii::t('medadmin', 'Привязано') ?></dt><dd><?= $fmt->asDatetime($r->created_at, 'php:d.m.Y H:i') ?><?= $r->creator !== null ? ', ' . Html::encode($r->creator->getDisplayName()) : '' ?></dd>
                            <?php if ($r->published_at): ?><dt><?= Yii::t('medadmin', 'Опубликовано') ?></dt><dd><?= $fmt->asDatetime($r->published_at, 'php:d.m.Y H:i') ?></dd><?php endif; ?>
                        </dl>
                        <?php if ($r->status === VideoRecord::REVIEW && !($canPublish && \common\components\video\VideoPublishRule::allows($r, $userId))): ?>
                            <div class="small text-muted"><?= Html::encode(\common\components\video\VideoPublishRule::hint($r)) ?></div>
                        <?php endif; ?>
                        <div class="pv-foot">
                            <?php if ($canPublish && \common\components\video\VideoPublishRule::allows($r, $userId)): ?>
                                <?= Html::beginForm(['video/publish', 'id' => $r->id], 'post', ['class' => 'd-inline'] + \common\components\cabinet\CabinetAuto::formAttrs($this, $patient)) ?><?= Html::submitButton(Yii::t('medadmin', 'Опубликовать'), ['class' => 'btn btn-success btn-sm']) ?><?= Html::endForm() ?>
                            <?php elseif ($canPublish && $r->status === VideoRecord::PUBLISHED): ?>
                                <?= Html::beginForm(['video/hide', 'id' => $r->id], 'post', ['class' => 'd-inline']) ?><?= Html::submitButton(Yii::t('medadmin', 'Скрыть'), ['class' => 'btn btn-outline-secondary btn-sm', 'data-confirm' => Yii::t('medadmin', 'Скрыть видео «{title}» от пациента?', ['title' => $r->title])]) ?><?= Html::endForm() ?>
                            <?php endif; ?>
                            <?php if ($canRetry && in_array($r->status, VideoRecord::ACTIVE, true)): ?>
                                <?= Html::beginForm(['video/cancel', 'id' => $r->id], 'post', ['class' => 'd-inline']) ?><?= Html::submitButton(Yii::t('medadmin', 'Отменить'), ['class' => 'btn btn-outline-secondary btn-sm', 'data-confirm' => Yii::t('medadmin', 'Отменить обработку видео «{title}»? Запись останется: её можно будет повторить или удалить.', ['title' => $r->title])]) ?><?= Html::endForm() ?>
                            <?php endif; ?>
                            <?php if ($canRetry && $r->status === VideoRecord::FAILED): ?>
                                <?= Html::beginForm(['video/retry', 'id' => $r->id], 'post', ['class' => 'd-inline']) ?><?= Html::submitButton(Yii::t('medadmin', 'Повторить'), ['class' => 'btn btn-outline-primary btn-sm']) ?><?= Html::endForm() ?>
                            <?php endif; ?>
                            <?php if ($canDelete): ?>
                                <?= Html::beginForm(['video/delete', 'id' => $r->id], 'post', ['class' => 'd-inline']) ?>
                                <?= Html::submitButton(Yii::t('medadmin', 'Удалить'), ['class' => 'btn btn-outline-danger btn-sm', 'data-confirm' => Yii::t('medadmin', 'Удалить видео «{title}»? Исходник в общей папке останется.', ['title' => $r->title])]) ?>
                                <?= Html::endForm() ?>
                            <?php endif; ?>
                        </div>
                    </div></div>

                    <div class="col-xl-3 col-md-6"><div class="pv-sub">
                        <div class="pv-cap"><?= Yii::t('medadmin', 'Для пациента') ?></div>
                        <?php if ($r->storage_key === null): ?>
                            <div class="text-muted small"><?= Yii::t('medadmin', 'Пациент увидит видео после подготовки и публикации.') ?></div>
                        <?php else: ?>
                            <dl class="pv-kv">
                                <dt><?= Yii::t('medadmin', 'На портале') ?></dt><dd><?= $r->status === VideoRecord::PUBLISHED ? Yii::t('medadmin', 'видно') : Yii::t('medadmin', 'не видно') ?></dd>
                                <dt><?= Yii::t('medadmin', 'Смотрел') ?></dt><dd><?= (int) $r->open_count ?><?= $r->last_open_at ? ' · ' . $fmt->asDatetime($r->last_open_at, 'php:d.m.Y H:i') : '' ?></dd>
                            </dl>
                            <?php if (in_array($r->status, [VideoRecord::PUBLISHED, VideoRecord::HIDDEN], true) && \common\components\retention\RetentionAdmin::videos()): // срок хранения — как у документов ?>
                                <?= $this->render('_retention', ['kind' => 'video', 'item' => $r, 'return' => 'patient:' . $patient->id]) ?>
                            <?php endif; ?>
                        <?php endif; ?>
                        <div class="pv-foot">
                            <?php if ($r->storage_key !== null): ?>
                                <?= Html::a(\common\components\video\VideoView::staffPlayer() ? Yii::t('medadmin', 'Смотреть') : Yii::t('medadmin', 'Скачать'), ['video/watch', 'id' => $r->id], ['class' => 'btn btn-outline-primary btn-sm', 'target' => '_blank', 'rel' => 'noopener']) ?>
                            <?php endif; ?>
                        </div>
                    </div></div>

                    <div class="col-xl-3 col-md-6"><div class="pv-sub">
                        <div class="pv-cap"><?= Yii::t('medadmin', 'Документы') ?></div>
                        <?php foreach ($attached as $d): ?>
                            <div class="pv-doc">
                                <?= $canDocFile ? Html::a(Html::encode($d->typeLabel . ' ' . $d->doc_date), ['document/file', 'id' => $d->id], ['class' => 'pv-doc-name', 'target' => '_blank', 'rel' => 'noopener', 'title' => $d->filename]) : '<span class="pv-doc-name">' . Html::encode($d->typeLabel . ' ' . $d->doc_date) . '</span>' ?>
                                <?php if ($canAttach): ?><?= Html::beginForm(['video/doc-detach', 'id' => $r->id], 'post', ['class' => 'd-inline']) ?><?= Html::hiddenInput('doc', $d->id) ?><?= Html::submitButton(Yii::t('medadmin', 'открепить'), ['class' => 'btn btn-sm btn-outline-secondary', 'data-confirm' => Yii::t('medadmin', 'Открепить документ от видео? Из списка документов он не удаляется.')]) ?><?= Html::endForm() ?><?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                        <?php if ($attached === []): ?><div class="text-muted small"><?= Yii::t('medadmin', 'Документов к этому видео нет.') ?></div><?php endif; ?>
                        <?php if ($canAttach): ?>
                            <div class="pv-foot">
                                <?php
                                $have = array_flip($docLinks[$r->id] ?? []);
                                $items = '';
                                foreach ($docs['all'] ?? [] as $x) {
                                    if (!isset($have[(int) $x->id])) {
                                        $items .= '<label class="pv-pick"><input type="checkbox" class="form-check-input" name="docs[]" value="' . (int) $x->id . '"> <span>'
                                            . Html::encode($x->typeLabel . ' ' . $x->doc_date . ' — ' . mb_strimwidth((string) $x->filename, 0, 48, '…')) . '</span></label>';
                                    }
                                }
                                $body = $items === ''
                                    ? '<div class="text-muted small">' . Html::encode(($docs['all'] ?? []) === [] ? Yii::t('medadmin', 'У пациента ещё нет документов — загрузите их во вкладке «Документы».') : Yii::t('medadmin', 'Все документы пациента уже прикреплены к этому видео.')) . '</div>'
                                    : Html::beginForm(['video/doc-attach', 'id' => $r->id], 'post') . '<div class="pv-picklist mb-3">' . $items . '</div><div class="text-end">' . Html::submitButton(Yii::t('medadmin', 'Прикрепить'), ['class' => 'btn btn-primary btn-sm']) . '</div>' . Html::endForm();
                                ?>
                                <?= $ui->formDialog('dlg-vatt-' . (int) $r->id, Yii::t('medadmin', 'Прикрепить'), Yii::t('medadmin', 'Прикрепить документы к видео'), $body, 'btn-outline-primary', Yii::t('medadmin', 'Видео: {label}', ['label' => '<strong>' . Html::encode($r->title) . '</strong>'])) ?>
                            </div>
                        <?php endif; ?>
                    </div></div>
                </div></div></div>
            <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div></div>
    </div>
<?php if ($canAdd && $sources !== []):
    $last = (int) VideoRecord::find()->select('source_id')->where(['created_by' => $userId])->andWhere(['source_id' => array_map(static fn ($s) => $s->id, $sources)])->orderBy(['id' => SORT_DESC])->scalar();
    $source0 = null;
    foreach ($sources as $s) {
        if ((int) $s->id === ($last ?: (int) $sources[0]->id)) {
            $source0 = $s;
        }
    }
    $source0 ??= $sources[0];
    // частые названия и врачи — свои у каждого источника (списки модуля «Списки»); окно меняет их при выборе папки
    $bySource = [];
    foreach ($sources as $s) {
        $bySource[(int) $s->id] = ['presets' => \common\components\lists\Lists::strings('video.titles', $s->listScope()) ?? [], 'doctors' => VideoActions::doctors($s, $userId)];
    }
    $presets = $bySource[(int) $source0->id]['presets'];
    $docs = [];
    foreach (PatientDocument::find()->where(['patient_id' => $patient->id, 'deleted_at' => null])->orderBy(['doc_date' => SORT_DESC, 'id' => SORT_DESC])->limit(100)->all() as $d) {
        $docs[] = ['id' => (int) $d->id, 'label' => $d->getTypeLabel() . ' · ' . $fmt->asDate($d->doc_date, 'php:d.m.Y') . ' · ' . $d->filename];
    }
    $doctors = $bySource[(int) $source0->id]['doctors'];
    \common\components\web\ViewScript::js($this, '@frontend/assets/js/video-add.js', [
        'browse' => Url::to(['video/browse', 'patientId' => $patient->id]),
        'preview' => Url::to(['video/preview']),
        'add' => Url::to(['video/add', 'patientId' => $patient->id]),
        'sources' => array_map(static fn ($s) => ['id' => (int) $s->id, 'title' => $s->title, 'presets' => $bySource[(int) $s->id]['presets'],
            'doctors' => array_map(static fn ($id, $name) => ['id' => (int) $id, 'name' => $name], array_keys($bySource[(int) $s->id]['doctors']), $bySource[(int) $s->id]['doctors'])], $sources),
        'source' => (int) $source0->id,
        'me' => $userId,
        'chooseDoctor' => Yii::t('medadmin', '— выберите врача —'),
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
