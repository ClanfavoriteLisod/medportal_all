<?php
// namespace frontend\views\patient

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var array $pipe ход подготовки (StudyPipeline::steps) */
/** @var string|null $pipeErr первая ошибка цепочки */
/** @var string|null $title подсказка к ходу (по умолчанию — для исследования) */
$title ??= Yii::t('medadmin', 'Ход подготовки: загрузка из PACS, упаковка, выгрузка в хранилище, передача на портал');
?>
                            <?php if ($pipe['overallState'] !== 'skip' && ($pipe['overallState'] !== 'done' || $pipeErr !== null)): // готово и без ошибок — ход подготовки не показываем: итог виден по подписи архива ?>
                                <div class="mb-1" title="<?= Html::encode($title) ?>">
                                    <?php
                                    // общая полоса прогресса — пока подготовка идёт; когда готово, ошибка или не опубликовано — только текст статуса
                                    $bs = $pipe['overallState'];
                                    $barPct = (int) $pipe['percent'];
                                    $stt = $pipe['step'];
                                    ?>
                                    <div<?= in_array($bs, ['active', 'wait'], true) ? ' data-pv-live="1"' : '' ?>>
                                        <?php if ($bs === 'active' || $bs === 'wait'): ?>
                                            <div class="pv-barcap"><span><?= Yii::t('medadmin', 'Всего') ?></span><span><?= $barPct ?>%</span></div>
                                            <div class="progress pv-bar mb-2" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= $barPct ?>">
                                                <div class="progress-bar progress-bar-striped <?= $bs === 'active' ? 'bg-primary progress-bar-animated' : 'bg-info' ?>" style="width: <?= max($barPct, 2) ?>%"></div>
                                            </div>
                                        <?php endif; ?>
                                        <ol class="pv-steps list-unstyled mb-1">
                                            <?php foreach ($pipe['steps'] as $si => [$sn, $ss, $sd]): ?>
                                                <?php
                                                $isCur = $ss === 'active' && $stt !== null && ($stt['index'] ?? $si) === $si;
                                                // идущих шагов может быть несколько (выгрузка: скачивание одного исследования и сжатие другого) — у каждого своя полоса, если процент известен
                                                $ownPct = !$isCur && $ss === 'active' && isset($pipe['percents'][$si]) ? (int) $pipe['percents'][$si] : null;
                                                ?>
                                                <li class="pv-step pv-step-<?= $ss ?>">
                                                    <span class="pv-mark"><?= ['done' => '✓', 'error' => '✗'][$ss] ?? ($si + 1) ?></span>
                                                    <div class="pv-step-body">
                                                        <div class="pv-step-line">
                                                            <span class="pv-step-name"><?= Html::encode($isCur ? $stt['name'] : $sn) ?></span>
                                                            <span class="pv-step-note"><?php
                                                                if ($isCur) {
                                                                    echo Html::encode(($stt['count'] !== null ? $stt['count'] . ' · ' : '') . ($stt['percent'] !== null ? (int) $stt['percent'] . '%' : Yii::t('medadmin', 'идёт')));
                                                                } elseif ($ss === 'done') {
                                                                    echo Html::encode($sd !== '' ? $sd : Yii::t('medadmin', 'готово'));
                                                                } elseif ($ss === 'error') {
                                                                    echo Html::encode($sd !== '' ? $sd : Yii::t('medadmin', 'ошибка'));
                                                                } elseif ($ss === 'active' && $ownPct !== null) {
                                                                    echo Html::encode(($sd !== '' ? $sd . ' · ' : '') . $ownPct . '%');
                                                                } elseif ($ss === 'active') {
                                                                    echo Html::encode($sd !== '' ? $sd : Yii::t('medadmin', 'идёт'));
                                                                } elseif ($ss === 'wait') {
                                                                    echo Html::encode($sd !== '' ? $sd : Yii::t('medadmin', 'ожидает'));
                                                                }
                                                            ?></span>
                                                        </div>
                                                        <?php if ($isCur): ?>
                                                            <div class="progress pv-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100"<?= $stt['percent'] !== null ? ' aria-valuenow="' . (int) $stt['percent'] . '"' : '' ?>>
                                                                <div class="progress-bar bg-success progress-bar-striped progress-bar-animated" style="width: <?= $stt['percent'] !== null ? max((int) $stt['percent'], 2) : 100 ?>%"></div>
                                                            </div>
                                                        <?php endif; ?>
                                                        <?php if ($ownPct !== null): ?>
                                                            <div class="progress pv-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= $ownPct ?>">
                                                                <div class="progress-bar bg-success progress-bar-striped progress-bar-animated" style="width: <?= max($ownPct, 2) ?>%"></div>
                                                            </div>
                                                        <?php endif; ?>
                                                        <?php foreach ($pipe['subs'][$si] ?? [] as $sub): // ход по исследованиям — маленькая полоса у каждого ?>
                                                            <div class="pv-isub">
                                                                <div class="pv-isub-line"><span><?= Html::encode($sub['label']) ?></span><span><?= $sub['state'] === 'done' ? '✓' : ($sub['state'] === 'error' ? '✗' : ($sub['state'] === 'active' ? (int) $sub['percent'] . '%' : Yii::t('medadmin', 'ожидает'))) ?></span></div>
                                                                <div class="progress pv-bar pv-bar-sub"><div class="progress-bar <?= $sub['state'] === 'done' ? 'bg-success' : ($sub['state'] === 'error' ? 'bg-danger' : 'bg-success progress-bar-striped progress-bar-animated') ?>" style="width: <?= $sub['state'] === 'wait' ? 0 : max((int) $sub['percent'], 2) ?>%"></div></div>
                                                            </div>
                                                        <?php endforeach; ?>
                                                    </div>
                                                </li>
                                            <?php endforeach; ?>
                                        </ol>
                                        <?php if ($bs !== 'active' && $bs !== 'wait'): ?>
                                            <div class="small mt-1 text-<?= ['done' => 'success', 'error' => 'danger'][$bs] ?? 'muted' ?>"><?= Html::encode($pipe['overall']) ?></div>
                                        <?php elseif ($bs === 'wait'): ?>
                                            <div class="small mt-1 text-muted"><?= Html::encode($pipe['current'] !== '' ? $pipe['current'] : $pipe['overall']) ?></div>
                                        <?php endif; ?>
                                    </div>
                                    <?php if ($pipeErr !== null): ?><div class="small text-danger"><?= Html::encode(mb_strimwidth($pipeErr, 0, 220, '…')) ?></div><?php endif; ?>
                                </div>
                            <?php endif; ?>
