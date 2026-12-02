<?php
// namespace frontend\modules\medadmin\views\patient

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var array $docs документы пациента (PatientController::documentList) */
/** @var common\models\Patient $patient */
/** @var array $st исследование из PACS (строка $pacs['studies']) */
/** @var array<string,string> $studyLabels study_iuid => подпись исследования («тип · дата») */
/** @var frontend\modules\medadmin\components\PatientViewHelper $ui общие куски разметки (диалоги, формы) */
?>
                    <div class="col-xl-3 col-md-6"><div class="pv-sub"><div class="pv-cap"><?= Yii::t('medadmin', 'Документы') ?></div>
                            <?php $attached = $docs['byStudy'][$st['study_iuid']] ?? []; $attachedIds = array_map(static fn ($x) => (int) $x->id, $attached); ?>
                            <?php foreach ($attached as $d): ?>
                                <div class="pv-doc">
                                    <?= Html::a(Html::encode($d->typeLabel . ' ' . $d->doc_date), ['document/file', 'id' => $d->id], ['class' => 'pv-doc-name', 'target' => '_blank', 'rel' => 'noopener', 'title' => $d->filename]) ?>
                                    <?php if (\frontend\modules\medadmin\Module::can('document/detach')): ?><?= Html::beginForm(['document/detach', 'id' => $d->id], 'post', ['class' => 'd-inline']) ?><?= Html::hiddenInput('iuid', $st['study_iuid']) ?><?= Html::hiddenInput('ret', 'study') ?><?= Html::submitButton(Yii::t('medadmin', 'открепить'), ['class' => 'btn btn-sm btn-outline-secondary', 'data-confirm' => Yii::t('medadmin', 'Открепить документ от исследования? Из списка документов он не удаляется.')]) ?><?= Html::endForm() ?><?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                            <?php if ($attached === []): ?><div class="text-muted small"><?= Yii::t('medadmin', 'Документов к этому исследованию нет.') ?></div><?php endif; ?>
                            <div class="pv-foot">
                            <?php
                            $free = array_filter($docs['all'], static fn ($x) => !in_array((int) $x->id, $attachedIds, true));
                            $freeOpts = [];
                            foreach ($free as $x) {
                                $freeOpts[(int) $x->id] = $x->typeLabel . ' ' . $x->doc_date . ' — ' . mb_strimwidth($x->filename, 0, 48, '…');
                            }
                            $sk = substr(md5($st['study_iuid']), 0, 10);
                            $stHint = Yii::t('medadmin', 'Исследование: {label}', ['label' => '<strong>' . Html::encode($studyLabels[(string) $st['study_iuid']] ?? '') . '</strong>']);
                            ?>
                            <?php if (\frontend\modules\medadmin\Module::can('document/attach')): ?><?= $ui->formDialog('dlg-statt-' . $sk, Yii::t('medadmin', 'Прикрепить'), Yii::t('medadmin', 'Прикрепить документ к исследованию'), $ui->attachForm((int) $patient->id, $freeOpts, 'iuid', (string) $st['study_iuid'], 'doc', $docs['all'] === [] ? Yii::t('medadmin', 'У пациента ещё нет документов — сначала загрузите файл.') : Yii::t('medadmin', 'Все документы пациента уже прикреплены к этому исследованию.')), 'btn-outline-primary', $stHint) ?><?php endif; ?>
                            <?php if (\frontend\modules\medadmin\Module::can('document/upload')): ?><?= $ui->formDialog('dlg-stup-' . $sk, Yii::t('medadmin', 'Загрузить файлы'), Yii::t('medadmin', 'Загрузить документы к исследованию'), $ui->uploadForm((int) $patient->id, (string) $st['study_iuid'], 'description', substr((string) ($st['study_datetime'] ?? ''), 0, 10) ?: date('Y-m-d')), 'btn-outline-primary', $stHint) ?><?php endif; ?>
                            </div>
                        </div></div>
