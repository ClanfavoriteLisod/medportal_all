<?php
// namespace frontend\views\patient

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var common\models\StudyArchive|null $ar архив исследования */
/** @var common\models\Patient $patient */
/** @var array $pipe ход подготовки (StudyPipeline::steps) */
/** @var string|null $pipeErr первая ошибка цепочки */
/** @var array $st исследование из PACS (строка $pacs['studies']) */
?>
                    <div class="col-xl-3 col-md-6"><div class="pv-sub"><div class="pv-cap"><?= Yii::t('medadmin', 'Архив для пациента') ?></div>
<?= $this->render('_study-steps', ['pipe' => $pipe, 'pipeErr' => $pipeErr]) ?>
                            <?php if (($st['decision'] ?? null) === 'approved' && \common\modules\ModuleRegistry::isEnabled('study_hold') && ($hold = \common\components\hold\StudyHoldView::waitingFor((int) $patient->id, (string) $st['study_iuid'])) !== null): ?>
                                <?= $this->render('@frontend/views/study-hold/_card', ['hold' => $hold, 'patient' => $patient]) ?>
                            <?php endif; ?>
                            <?php if ($ar !== null): ?>
                                <?php
                                // подпись состояния архива, размер, срок, открытия и действия
                                $deleted = $ar->retention_state === 'deleted';
                                $taskErr = $ar->task_id !== null && $ar->task()?->status === 'error'; // задача архива остановилась с ошибкой (spec/TASKS.md): «Повторить»
                                if ($deleted) {
                                    $tone = 'secondary';
                                } elseif ($ar->status === 'error' || $ar->upload_status === 'error' || $taskErr) {
                                    $tone = 'danger';
                                } else {
                                    $tone = $ar->status === 'ready' && $ar->upload_status === 'uploaded' ? 'success' : 'primary';
                                }
                                if ($deleted) {
                                    $label = Yii::t('medadmin', 'Архив удалён');
                                } elseif ($ar->status === 'error' || ($taskErr && $ar->status !== 'ready')) {
                                    $label = Yii::t('medadmin', 'Ошибка подготовки');
                                } elseif ($ar->status !== 'ready') {
                                    $label = $ar->status === 'queued' ? Yii::t('medadmin', 'В очереди на подготовку') : Yii::t('medadmin', 'Готовится');
                                } else {
                                    $label = ['pending' => Yii::t('medadmin', 'Ожидает выгрузки'), 'uploading' => Yii::t('medadmin', 'Выгружается'), 'uploaded' => Yii::t('medadmin', 'Готов к скачиванию'), 'error' => Yii::t('medadmin', 'Ошибка выгрузки')][$ar->upload_status] ?? (string) $ar->upload_status;
                                }
                                $arError = \common\components\study\StudyPipeline::visibleError($ar->error ?? $ar->upload_error);
                                $system = (bool) Yii::$app->user->can('manageSystem');
                                $gone = \common\components\archive\ArchiveRetention::isExpired($ar->expires_at !== null ? (int) $ar->expires_at : null, time());
                                $canRebuild = $system || $ar->retention_state === 'deleted' || $gone;
                                ?>
                                <div class="mb-2">
                                    <span class="badge text-bg-<?= $tone ?>"><?= Html::encode($label) ?></span>
                                    <?php if ($arError && $arError !== $pipeErr): ?><div class="small text-danger mt-1"><?= Html::encode($arError) ?></div><?php endif; ?>
                                    <dl class="pv-kv mt-2">
                                        <dt><?= Yii::t('medadmin', 'Размер') ?></dt><dd><?= $ar->size !== null ? Html::encode(\common\components\study\StudyPipeline::bytes((int) $ar->size)) : '—' ?></dd>
                                        <dt><?= Yii::t('medadmin', 'Срок') ?></dt><dd><?= $ar->expires_at !== null ? Html::encode(date('d.m.Y', (int) $ar->expires_at)) : '—' ?><?= $ar->retention_state ? ' <span class="text-muted">(' . Html::encode($ar->retention_state === 'deleted' ? Yii::t('medadmin', 'удалён') : (string) $ar->retention_state) . ')</span>' : '' ?></dd>
                                        <dt><?= Yii::t('medadmin', 'Скачано') ?></dt><dd><?= (int) $ar->open_count ?></dd>
                                    </dl>
                                </div>
                                <div class="pv-foot">
                                    <?php if ($taskErr && \frontend\components\Cabinet::can('study/archive-retry')): ?><?= Html::beginForm(['study/archive-retry', 'id' => $patient->id], 'post', ['class' => 'd-inline']) ?><?= Html::hiddenInput('iuid', $st['study_iuid']) ?><?= Html::submitButton(Yii::t('medadmin', 'Повторить'), ['class' => 'btn btn-sm btn-outline-primary', 'title' => Yii::t('medadmin', 'Продолжить с шага, на котором была ошибка')]) ?><?= Html::endForm() ?><?php endif; ?>
                                    <?php if ($system && !$deleted && $ar->status === 'ready' && $ar->upload_status === 'uploaded'): ?><?= Html::a(Yii::t('medadmin', 'Ссылка на архив'), ['study/archive-download', 'id' => $patient->id, 'iuid' => $st['study_iuid']], ['class' => 'btn btn-sm btn-outline-primary', 'data-booklet' => '1']) ?><?php endif; ?>
                                    <?php if ($canRebuild): ?>
                                        <?php if (\frontend\components\Cabinet::can('study/archive-rebuild')): ?><?= Html::beginForm(['study/archive-rebuild', 'id' => $patient->id], 'post', ['class' => 'd-inline']) ?><?= Html::hiddenInput('iuid', $st['study_iuid']) ?><?= Html::submitButton(Yii::t('medadmin', 'Создать заново'), ['class' => 'btn btn-sm btn-outline-secondary', 'data-confirm' => Yii::t('medadmin', 'Создать архив заново из PACS?')]) ?><?= Html::endForm() ?><?php endif; ?>
                                    <?php endif; ?>
                                    <?php if (\frontend\components\Cabinet::can('study/archive-delete')): ?><?= Html::beginForm(['study/archive-delete', 'id' => $patient->id], 'post', ['class' => 'd-inline']) ?><?= Html::hiddenInput('iuid', $st['study_iuid']) ?><?= Html::submitButton(Yii::t('medadmin', 'Удалить архив'), ['class' => 'btn btn-sm btn-outline-danger', 'data-confirm' => Yii::t('medadmin', 'Удалить архив из хранилища? Пациент потеряет доступ к нему.')]) ?><?= Html::endForm() ?><?php endif; ?>
                                </div>
                            <?php else: ?>
                                <?php $j0 = $st['job'] ?? null; ?>
                                <?php $rm = \common\models\HistoryWorkerArchive::retentionRemoval((int) $patient->id, (string) $st['study_iuid']); ?>
                                <?php if ($rm !== null): ?>
                                    <div class="text-muted small"><?= Yii::t('medadmin', 'Архив удалён по сроку хранения ({date}). Пациент больше не может его скачать.', ['date' => date('d.m.Y', (int) $rm->removed_at)]) ?></div>
                                <?php else: ?>
                                <div class="text-muted small"><?= Yii::t('medadmin', 'Архив ещё не создавался: он готовится после подтверждения исследования.') ?></div>
                                <?php endif; ?>
                                <?php if ($j0 !== null && $rm === null): ?><div class="small mt-1"><?= Yii::t('medadmin', 'Задание PACS: {status}', ['status' => Html::encode(\common\components\study\StudyTaskJob::statusLabels()[(string) $j0->status] ?? (string) $j0->status)]) ?> <?php if ($j0->error && in_array((string) $j0->status, ['queued', 'error'], true)): ?><span class="text-danger"><?= Html::encode((string) $j0->error) ?></span><?php endif; ?></div><?php endif; ?>
                                <?php if (($st['decision'] ?? null) === 'approved' && ($j0 === null || $j0->status === 'cancelled')): ?>
                                    <div class="pv-foot"><?php if (\frontend\components\Cabinet::can('study/archive-rebuild')): ?><?= Html::beginForm(['study/archive-rebuild', 'id' => $patient->id], 'post') ?><?= Html::hiddenInput('iuid', $st['study_iuid']) ?><?= Html::submitButton(Yii::t('medadmin', 'Создать архив'), ['class' => 'btn btn-sm btn-outline-secondary', 'title' => Yii::t('medadmin', 'Загрузить из PACS, упаковать и выгрузить')]) ?><?= Html::endForm() ?><?php endif; ?></div>
                                <?php endif; ?>
                            <?php endif; ?>
                        <?php
                        // ссылка клиники на исследование: есть с подтверждения (spec/GUEST-LINKS.md) — буклет печатается сразу, пока архив готовится;
                        // архив удалён или срок хранения вышел — не показываем
                        $ar0 = \common\models\StudyArchive::latestByStudy((int) $patient->id)[(string) $st['study_iuid']] ?? null;
                        $arGone = $ar0 !== null ? ($ar0->retention_state === 'deleted' || ($ar0->expires_at !== null && (int) $ar0->expires_at <= time()))
                            : \common\models\HistoryWorkerArchive::retentionRemoval((int) $patient->id, (string) $st['study_iuid']) !== null;
                        $gl = ($st['decision'] ?? null) === 'approved' && !$arGone ? \common\components\cabinet\GuestLinks::active((int) $patient->id, (string) $st['study_iuid']) : null;
                        $glp = \common\models\PortalServer::current();
                        $glUrl = $gl !== null && $glp !== null ? $gl->url((string) $glp->url) : null;
                        ?>
                        <?php $cabClosed = $patient->cabinet !== null && !$patient->cabinet->isActive(); ?>
                        <?php if ($cabClosed && $ar0 !== null && $ar0->status === 'ready' && $ar0->upload_status === 'uploaded' && $ar0->retention_state !== 'deleted'): ?>
                            <div class="alert alert-warning small mt-3 mb-0 py-2"><?= Yii::t('medadmin', 'Кабинет пациента закрыт: скачать архив и открыть ссылку на исследование сейчас нельзя. Откройте кабинет во вкладке «Кабинет на портале».') ?></div>
                        <?php elseif ($glUrl !== null): ?>
                            <div class="pv-cred mt-3">
                                <div class="pv-cred-main pv-cred-val"><code class="small user-select-all"><?= Html::encode($glUrl) ?></code></div>
                                <div class="pv-foot">
                                    <button type="button" class="btn btn-outline-secondary btn-sm" data-url="<?= Html::encode($glUrl) ?>" onclick="navigator.clipboard&&navigator.clipboard.writeText(this.dataset.url)"><?= Yii::t('medadmin', 'Копировать') ?></button>
                                    <?= Html::a(Yii::t('medadmin', 'Печать буклета'), ['study/booklet', 'id' => $patient->id, 'iuid' => $st['study_iuid']], ['class' => 'btn btn-outline-primary btn-sm', 'data-booklet' => '1', 'data-mail' => \yii\helpers\Url::to(['study/booklet-email', 'id' => $patient->id, 'iuid' => $st['study_iuid']])]) ?>
                                </div>
                            </div>
                        <?php endif; ?>
                        </div></div>
