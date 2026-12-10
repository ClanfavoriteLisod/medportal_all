<?php
// namespace frontend\modules\medadmin\views\patient

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var array{archive:array,doc:array} $avail наличие файлов в текущем хранилище: id => [ok|missing|unknown, ошибка] */
/** @var common\models\PatientDocument $d документ */
/** @var array $docs документы пациента (PatientController::documentList) */
/** @var array $events история действий: ['cabinet'|'study'|'upload'|'doc' => ...] (PatientEvent::forPatient) */
/** @var common\models\Patient $patient */
/** @var array<string,string> $studyLabels study_iuid => подпись исследования («тип · дата») */
/** @var frontend\modules\medadmin\components\PatientViewHelper $ui общие куски разметки (диалоги, формы) */
?>
                    <?php [$code, $label] = $docs['status'][$d->uid]; $src = \common\components\document\DocumentSources::for($d); $srcOff = $src instanceof \common\components\document\UnavailableSource; ?>
                    
                    <div class="card ma-row" id="doc-<?= (int) $d->id ?>" data-pv-block="doc-<?= (int) $d->id ?>"><div class="card-body"><div class="row g-3">
                        <div class="col-xl-4 col-md-6"><div class="pv-sub"><div class="pv-cap"><?= Yii::t('medadmin', 'Документ') ?> · <?= Html::encode(date('d.m.Y', (int) strtotime((string) $d->doc_date))) ?></div>
                            <div class="pv-study-title"><?= Html::encode($d->typeLabel) ?><?= $d->source === 'patient' ? ' <span class="badge text-bg-info" title="' . Yii::t('medadmin', 'Документ прислал сам пациент, мед.администратор принял') . '">' . Yii::t('medadmin', 'от пациента') . '</span>' : '' ?><?php if (($srcLabel = $src?->label($d)) !== null): ?> <span class="badge text-bg-light border" title="<?= Html::encode($srcLabel[1]) ?>"><?= Html::encode($srcLabel[0]) ?></span><?php endif; ?></div>
                            <div>
                            <?= Html::a(Html::encode($d->filename), ['document/file', 'id' => $d->id], ['target' => '_blank', 'rel' => 'noopener']) ?>
                            <div class="text-muted small"><?= $src !== null && ((int) $d->size === 0 || !$d->cloudCurrent()) ? Yii::t('medadmin', 'файл собирается из источника при открытии') : Html::encode(\common\components\pacs\StudyPipeline::bytes((int) $d->size)) ?> · <?= Yii::t('medadmin', 'версия {n}', ['n' => (int) $d->version]) ?></div>
                            <?php foreach ($src !== null ? $src->notes($d) : [] as $note): ?>
                                <div class="small text-warning-emphasis"><?= Html::encode($note) ?></div>
                            <?php endforeach; ?>
                            <?php if ($src !== null && $src->hasHistory() && \frontend\modules\medadmin\Module::can('document/source-history')): ?>
                                <details class="small" data-src-history="<?= Html::encode(\yii\helpers\Url::to(['document/source-history', 'id' => $d->id])) ?>"><summary class="text-muted"><?= Html::encode(Yii::t('medadmin', 'История в {source}', ['source' => $src->historyTitle()])) ?></summary><div class="text-muted"><?= Yii::t('medadmin', 'загрузка…') ?></div></details>
                                <?php if (!isset($this->params['srcHistoryJs'])): $this->params['srcHistoryJs'] = true; ?>
                                    <script>document.addEventListener('toggle', function (e) {
                                        var d = e.target; if (!d.open || !d.matches || !d.matches('details[data-src-history]') || d.dataset.loaded) { return; }
                                        d.dataset.loaded = '1';
                                        fetch(d.getAttribute('data-src-history'), {credentials: 'same-origin'}).then(function (r) { return r.text(); })
                                            .then(function (t) { d.querySelector('div').outerHTML = t; }, function () { d.querySelector('div').textContent = '—'; d.dataset.loaded = ''; });
                                    }, true);</script>
                                <?php endif; ?>
                            <?php endif; ?>
                            <?php if ((int) $d->version > 1 && $src === null): ?>
                                <details class="small"><summary class="text-muted"><?= Yii::t('medadmin', 'предыдущие версии') ?></summary>
                                    <?php foreach ($d->versions as $ver): if ((int) $ver->version === (int) $d->version) { continue; } ?>
                                        <div>v<?= (int) $ver->version ?> · <?= Html::a(Html::encode($ver->filename), ['document/file', 'id' => $d->id, 'v' => $ver->version], ['target' => '_blank', 'rel' => 'noopener']) ?> · <?= Html::encode(date('d.m.Y H:i', (int) $ver->uploaded_at)) ?></div>
                                    <?php endforeach; ?>
                                </details>
                            <?php endif; ?>
                        </div>
                            <div class="small mt-1"><?= Html::encode($d->comment ?? '') ?></div>
                        </div></div>
                        <div class="col-xl-3 col-md-6"><div class="pv-sub"><div class="pv-cap"><?= Yii::t('medadmin', 'Статус') ?></div>
                            <div>
                            <span class="badge text-bg-<?= ['published' => 'success', 'sending' => 'info', 'not_published' => 'warning', 'hidden' => 'secondary', 'expired' => 'secondary', 'error' => 'danger'][$code] ?>"><?= Html::encode($label) ?></span>
                            <div class="small text-muted mt-2"><?= Yii::t('medadmin', 'Добавлено:') ?> <?= Html::encode(date('d.m.Y H:i', (int) $d->uploaded_at)) ?><br><?= Yii::t('medadmin', 'Открыто:') ?> <?= (int) $d->open_count ?><br><?= Yii::t('medadmin', 'Срок:') ?> <?= $d->expires_at !== null ? Html::encode(date('d.m.Y', (int) $d->expires_at)) : '—' ?></div>
                            <?php $dav = $avail['doc'][(int) $d->id] ?? null; ?>
                            <?php if ($dav !== null): ?>
                                <div class="mt-1"><?= $dav[0] === 'ok' ? '<span class="badge text-bg-success">' . Yii::t('medadmin', 'файл в облаке доступен') . '</span>' : ($dav[0] === 'missing' ? '<span class="badge text-bg-danger" title="' . Html::encode($d->storage_key) . '">' . Yii::t('medadmin', 'файл не найден в хранилище') . '</span>' : '<span class="badge text-bg-secondary" title="' . Html::encode($dav[1]) . '">' . Yii::t('medadmin', 'не удалось проверить') . '</span>') ?></div>
                            <?php endif; ?>
                            <?php if ($d->storage_code !== null && $d->storage_code !== '' && Yii::$app->user->can('manageSystem')): ?>
<div class="mt-1"><span class="badge text-bg-<?= $d->storage_code === \common\components\storage\StorageRegistry::codeFor('document') ? 'light border' : 'warning' ?>" title="<?= Html::encode(Yii::t('medadmin', 'Хранилище, куда выгружен файл')) ?>"><?= Html::encode(Yii::t('medadmin', 'хранилище')) ?>: <?= Html::encode(\common\components\storage\StorageRegistry::label($d->storage_code)) ?><?= $d->storage_code === \common\components\storage\StorageRegistry::codeFor('document') ? '' : ' (' . Yii::t('medadmin', 'не активно') . ')' ?></span></div>
<?php endif; ?>
                            <?php if ($d->storage_key !== null && $d->storage_key !== ''): ?>
                                <?= $this->render('_retention', ['kind' => 'document', 'item' => $d, 'return' => 'patient:' . $patient->id]) ?>
                            <?php endif; ?>
                        </div>
                        </div></div>
                        <div class="col-xl-2 col-md-6"><div class="pv-sub"><div class="pv-cap"><?= Yii::t('medadmin', 'Исследование') ?></div>
                            <div class="small">
                            <?php foreach ($docs['links'][(int) $d->id] ?? [] as $iuid): ?>
                                <div class="pv-linkrow"><?= Html::a('↗ ' . Html::encode($studyLabels[$iuid] ?? Yii::t('medadmin', 'исследование')), '#study-' . $iuid, ['class' => 'pv-link', 'title' => Yii::t('medadmin', 'Перейти к исследованию')]) ?>
                                    <?php if (\frontend\modules\medadmin\Module::can('document/detach')): ?><?= Html::beginForm(['document/detach', 'id' => $d->id], 'post', ['class' => 'd-inline']) ?><?= Html::hiddenInput('iuid', $iuid) ?><?= Html::submitButton(Yii::t('medadmin', 'открепить'), ['class' => 'btn btn-sm btn-outline-secondary', 'data-confirm' => Yii::t('medadmin', 'Открепить документ от исследования? Из списка документов он не удаляется.')]) ?><?= Html::endForm() ?><?php endif; ?></div>
                            <?php endforeach; ?>
                            <?= ($docs['links'][(int) $d->id] ?? []) === [] ? '<span class="text-muted">—</span>' : '' ?>
                        </div>
                        </div></div>
                        <div class="col-xl-3 col-md-6"><div class="pv-sub"><div class="pv-cap"><?= Yii::t('medadmin', 'Действия') ?></div>
                            <div class="pv-foot"><?= $ui->historyBtn('hist-doc-' . (int) $d->id, Yii::t('medadmin', 'История документа'), $events['document'][(string) $d->id] ?? []) ?>
                            <?php if (\frontend\modules\medadmin\Module::can('document/file')): ?><?= Html::a(Yii::t('medadmin', 'Скачать'), ['document/file', 'id' => $d->id, 'download' => 1], ['class' => 'btn btn-sm btn-outline-primary']) ?><?php endif; ?>
                            <?php
                            $linked = $docs['links'][(int) $d->id] ?? [];
                            $freeStudies = array_diff_key($studyLabels, array_flip($linked));
                            ?>
                            <?php if (\frontend\modules\medadmin\Module::can('document/attach')): ?><?= $ui->formDialog('dlg-att-' . (int) $d->id, Yii::t('medadmin', 'К исследованию'), Yii::t('medadmin', 'Прикрепить документ к исследованию'), $ui->attachForm((int) $patient->id, $freeStudies, 'doc', (string) $d->id, 'iuid', $studyLabels === [] ? Yii::t('medadmin', 'У пациента нет исследований в PACS.') : Yii::t('medadmin', 'Документ уже прикреплён ко всем исследованиям.')), 'btn-outline-primary', Yii::t('medadmin', 'Документ: {name}', ['name' => '<strong>' . Html::encode($d->typeLabel . ' ' . $d->doc_date) . '</strong> — ' . Html::encode($d->filename)])) ?><?php endif; ?>
                            <?php // кнопки модулей-плагинов (точка document.row-tool), напр. «К видео»
                            foreach (\common\modules\ModuleRegistry::extensions(\common\components\document\DocumentRowTool::POINT) as $ext) {
                                if ($ext['enabled'] && is_subclass_of($ext['class'], \common\components\document\DocumentRowTool::class)) {
                                    echo (new $ext['class']())->render($this, $d, $patient, $ui);
                                }
                            } ?>
                            <?php if (!$srcOff && ($code === 'not_published' || $code === 'hidden' || $code === 'error')): ?>
                                <?php if (\frontend\modules\medadmin\Module::can('document/publish')): ?><?= Html::beginForm(['document/publish', 'id' => $d->id], 'post', ['class' => 'd-inline'] + \common\components\cabinet\CabinetAuto::formAttrs($this, $patient)) ?><?= Html::submitButton(Yii::t('medadmin', 'Опубликовать'), ['class' => 'btn btn-sm btn-outline-success']) ?><?= Html::endForm() ?><?php endif; ?>
                            <?php endif; ?>
                            <?php if ($d->published && $d->cloudCurrent() && $d->source !== 'patient'): ?>
                                <?php if (\frontend\modules\medadmin\Module::can('study/notify-resend')): ?><?= Html::beginForm(['study/notify-resend', 'id' => $patient->id], 'post', ['class' => 'd-inline']) ?><?= Html::hiddenInput('doc', $d->id) ?><?= Html::submitButton(Yii::t('medadmin', 'Уведомить снова'), ['class' => 'btn btn-sm btn-outline-secondary', 'title' => Yii::t('medadmin', 'Повторно отправить пациенту SMS и email об этом документе'), 'data-confirm' => Yii::t('medadmin', 'Отправить пациенту уведомление об этом документе ещё раз?')]) ?><?= Html::endForm() ?><?php endif; ?>
                            <?php endif; ?>
                            <?php if ($d->published): ?>
                                <?php if (\frontend\modules\medadmin\Module::can('document/hide')): ?><?= Html::beginForm(['document/hide', 'id' => $d->id], 'post', ['class' => 'd-inline']) ?><?= Html::submitButton(Yii::t('medadmin', 'Скрыть'), ['class' => 'btn btn-sm btn-outline-secondary']) ?><?= Html::endForm() ?><?php endif; ?>
                            <?php endif; ?>
                            <?php $reupNeeded = $d->retention_state === 'deleted' || !$d->cloudCurrent() || ($dav !== null && $dav[0] !== 'ok') || ($d->storage_code !== null && $d->storage_code !== '' && $d->storage_code !== \common\components\storage\StorageRegistry::codeFor('document')); ?>
                            <?php if (!$srcOff && $reupNeeded && ($d->cloudCurrent() || $d->retention_state === 'deleted')): ?>
                                <?php if (\frontend\modules\medadmin\Module::can('document/reupload')): ?><?= Html::beginForm(['document/reupload', 'id' => $d->id], 'post', ['class' => 'd-inline']) ?><?= Html::submitButton(Yii::t('medadmin', 'Выгрузить заново'), ['class' => 'btn btn-sm btn-outline-primary', 'title' => Yii::t('medadmin', 'Загрузить файл с сервера клиники в текущее хранилище; ссылка для пациента будет новой'), 'data-confirm' => Yii::t('medadmin', 'Выгрузить файл в текущее хранилище заново?')]) ?><?= Html::endForm() ?><?php endif; ?>
                            <?php endif; ?>
                            <?php if ($d->source !== 'patient' && ($src === null || $src->replaceDenied($d) === null) && \frontend\modules\medadmin\Module::can('document/replace')): ?>
                            <?= $ui->formDialog('dlg-rep-' . (int) $d->id, Yii::t('medadmin', 'Заменить'), Yii::t('medadmin', 'Заменить файл документа'), Html::beginForm(['document/replace', 'id' => $d->id], 'post', ['enctype' => 'multipart/form-data']) . '<div class="mb-3">' . Html::fileInput('file', null, ['class' => 'form-control form-control-sm', 'accept' => '.pdf,.jpg,.jpeg,.png', 'required' => true]) . '</div><div class="text-end">' . Html::submitButton(Yii::t('medadmin', 'Заменить файл'), ['class' => 'btn btn-primary btn-sm']) . '</div>' . Html::endForm(), 'btn-outline-secondary', Yii::t('medadmin', 'Будет создана новая версия документа; предыдущие версии остаются в списке.')) ?>
                            <?php endif; ?>
                            <?php if (\frontend\modules\medadmin\Module::can('document/delete')): ?><?= Html::beginForm(['document/delete', 'id' => $d->id], 'post', ['class' => 'd-inline']) ?><?= Html::submitButton(Yii::t('medadmin', 'Удалить'), ['class' => 'btn btn-sm btn-outline-danger', 'data-confirm' => Yii::t('medadmin', 'Удалить документ? Пациент перестанет его видеть.')]) ?><?= Html::endForm() ?><?php endif; ?>
                        </div>
                        </div></div>
                    </div></div></div>
