<?php
// namespace frontend\views\patient

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var bool $canDl архив можно скачать: готов, выгружен, не скрыт, не просрочен, файл на месте */
/** @var array $events история действий: ['cabinet'|'study'|'upload'|'doc' => ...] (PatientEvent::forPatient) */
/** @var common\models\Patient $patient */
/** @var array $pipe ход подготовки (StudyPipeline::steps) */
/** @var array $st исследование из PACS (строка $pacs['studies']) */
/** @var frontend\components\PatientViewHelper $ui общие куски разметки (диалоги, формы) */
?>
                    <div class="col-xl-3 col-md-6"><div class="pv-sub"><div class="pv-cap"><?= Yii::t('medadmin', 'Решение') ?></div>
                        <?php $dec = $st['decision'] ?? null; ?>
                        <div class="mb-2">
                            <?= $dec === 'approved' ? '<span class="badge text-bg-success">' . Yii::t('medadmin', 'Подтверждено для пациента') . '</span>' : ($dec === 'hidden' ? '<span class="badge text-bg-secondary">' . Yii::t('medadmin', 'Скрыто от пациента') . '</span>' : '<span class="badge text-bg-warning">' . Yii::t('medadmin', 'Ожидает решения') . '</span>') ?>
                            <?php if (!empty($st['decided_at'])): ?><div class="small text-muted mt-1"><?= Html::encode(date('d.m.Y H:i', (int) $st['decided_at'])) ?></div><?php endif; ?>
                        </div>
                        <?php // ожидание разрешения врача (модуль study_hold, spec/STUDY-HOLD.md): предупреждение и кнопки — рядом с решением ?>
                        <?php if ($dec === 'approved' && \Medportal\Core\Modules\ModuleRegistry::isEnabled('study_hold') && ($hold = \common\components\hold\StudyHoldView::waitingFor((int) $patient->id, (string) $st['study_iuid'])) !== null): ?>
                            <?= $this->render('@frontend/views/study-hold/_card', ['hold' => $hold, 'patient' => $patient]) ?>
                        <?php endif; ?>
                        <div class="pv-foot">
                            <?php
                            $histSummary = '<div><strong>' . Yii::t('medadmin', 'Для пациента:') . '</strong> ' . ($dec === 'approved' ? Yii::t('medadmin', 'подтверждено') : ($dec === 'hidden' ? Yii::t('medadmin', 'скрыто') : Yii::t('medadmin', 'не рассмотрено'))) . '</div>'
                                . ($pipe['overallState'] !== 'skip' ? '<div><strong>' . Yii::t('medadmin', 'Архив и передача:') . '</strong> ' . Html::encode($pipe['overall']) . '</div>' : '');
                            ?>
                            <?php if ($dec !== 'approved'): ?>
                                <?php if (\frontend\components\Cabinet::can('study/study-decision')): ?><?= Html::beginForm(['study/study-decision', 'id' => $patient->id], 'post', ['class' => 'd-inline'] + \common\components\cabinet\CabinetAuto::formAttrs($this, $patient)) ?><?= Html::hiddenInput('iuid', $st['study_iuid']) ?><?= Html::hiddenInput('decision', 'approved') ?><?= Html::submitButton(Yii::t('medadmin', 'Подтвердить'), ['class' => 'btn btn-sm btn-success']) ?><?= Html::endForm() ?><?php endif; ?>
                            <?php endif; ?>
                            <?php if ($dec !== null): ?>
                                <?php if (\frontend\components\Cabinet::can('study/study-decision')): ?><?= Html::beginForm(['study/study-decision', 'id' => $patient->id], 'post', ['class' => 'd-inline']) ?><?= Html::hiddenInput('iuid', $st['study_iuid']) ?><?= Html::hiddenInput('decision', 'pending') ?><?= Html::submitButton(Yii::t('medadmin', 'Отменить решение'), ['class' => 'btn btn-sm btn-outline-secondary']) ?><?= Html::endForm() ?><?php endif; ?>
                            <?php endif; ?>
                            <?php if ($dec === 'approved' && !\common\components\notify\PatientOrigin::study((int) $patient->id, (string) $st['study_iuid'])): ?>
                                <?php if (\frontend\components\Cabinet::can('study/notify-resend')): ?><?= Html::beginForm(['study/notify-resend', 'id' => $patient->id], 'post', ['class' => 'd-inline']) ?><?= Html::hiddenInput('iuid', $st['study_iuid']) ?><?= Html::submitButton(Yii::t('medadmin', 'Повторно уведомить'), ['class' => 'btn btn-sm btn-outline-primary', 'title' => Yii::t('medadmin', 'Повторно отправить пациенту SMS и email об этом исследовании'), 'data-confirm' => Yii::t('medadmin', 'Отправить пациенту уведомление об этом исследовании ещё раз?')]) ?><?= Html::endForm() ?><?php endif; ?>
                            <?php endif; ?>
                            <?= $ui->historyBtn('hist-st-' . substr(md5($st['study_iuid']), 0, 10), Yii::t('medadmin', 'История исследования'), $events['study'][$st['study_iuid']] ?? [], $histSummary) ?>
                        </div>
                    </div></div>
