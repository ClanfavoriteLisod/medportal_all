<?php
// namespace backend\views\worker-status

use common\components\worker\WorkerState;
use yii\helpers\Html;

/** @var array<int,array<string,mixed>> $items задания воркера (WorkerOverview::item) */
/** @var string $name имя воркера */
/** @var int $now */
?>
<table class="table table-sm mb-0 align-middle">
                <thead><tr><th class="ps-3">№</th><th>Объект</th><th>Состояние</th><th style="min-width: 9rem">Ход</th><th>Подробности</th><th>Начато</th><th>Завершено</th><th>Причина</th><th class="pe-3"></th></tr></thead>
                <tbody>
                <?php foreach ($items as $it): ?>
                    <tr>
                        <td class="ps-3"><?= Html::encode($it['id']) ?></td>
                        <td class="small"><code><?= Html::encode(mb_strimwidth((string) $it['object'], 0, 60, '…')) ?></code></td>
                        <td><span class="badge text-bg-<?= $it['tone'] ?>"><?= Html::encode($it['status']) ?></span></td>
                        <td>
                            <?php if ($it['progress'] !== null): ?>
                                <div class="progress" style="height: 1rem" role="progressbar" aria-valuenow="<?= (int) $it['progress'] ?>" aria-valuemin="0" aria-valuemax="100"><div class="progress-bar bg-<?= $it['tone'] === 'success' || ((int) $it['progress'] >= 100 && $it['tone'] !== 'danger') ? 'success' : ($it['tone'] === 'danger' ? 'danger' : 'primary') ?>" style="width: <?= (int) $it['progress'] ?>%"><?= (int) $it['progress'] ?>%</div></div>
                            <?php elseif ($it['tone'] === 'primary'): ?>
                                <div class="progress" style="height: 1rem" title="идёт, процент неизвестен"><div class="progress-bar progress-bar-striped progress-bar-animated" style="width: 100%">идёт</div></div>
                            <?php elseif ($it['tone'] === 'info'): ?>
                                <span class="small text-muted">ждёт очереди</span>
                            <?php else: ?>
                                <span class="small text-muted">—</span>
                            <?php endif; ?>
                        </td>
                        <td class="small"><?= Html::encode($it['detail']) ?></td>
                        <td class="small text-nowrap"><?= WorkerState::agoTag($it['since'] !== null ? (int) $it['since'] : null, $now) ?></td>
                        <td class="small text-nowrap"><?= WorkerState::agoTag($it['finished'] !== null ? (int) $it['finished'] : null, $now) ?></td>
                        <td class="small text-danger"><?= Html::encode(mb_strimwidth((string) ($it['error'] ?? ''), 0, 200, '…')) ?></td>
                        <td class="pe-3 text-nowrap">
                            <?php foreach ($it['actions'] ?? [] as [$op, $label, $class, $confirm]): ?>
                                <button type="button" class="btn btn-sm <?= Html::encode($class) ?> ws-act" data-worker="<?= Html::encode($name) ?>" data-id="<?= (int) ($it['ref'] ?? ltrim((string) $it['id'], '#№')) ?>" data-op="<?= Html::encode($op) ?>"<?= $confirm !== null ? ' data-confirm="' . Html::encode($confirm) . '"' : '' ?>><?= Html::encode($label) ?></button>
                            <?php endforeach; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
