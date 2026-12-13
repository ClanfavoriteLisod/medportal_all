<?php
// namespace backend\views\worker-status

use common\components\worker\WorkerState;
use yii\helpers\Html;

/** @var array $catalog имя => [название, описание] */
/** @var array $states имя => строка worker_state */
/** @var array $queues имя => [counts, items, note?] */
/** @var int $now */

$tone = [
    WorkerState::RUNNING => 'success', WorkerState::BUSY => 'primary', WorkerState::FAILING => 'warning', WorkerState::SILENT => 'danger',
    WorkerState::STOPPED => 'secondary', WorkerState::NEVER => 'secondary',
];
?>
    <div class="card mb-4"><div class="card-body p-0">
        <table class="table mb-0 align-middle">
            <thead><tr><th class="ps-3">Воркер</th><th>Состояние</th><th>Последний проход</th><th>Запущен</th><th>Очередь</th><th class="pe-3">Последняя ошибка</th></tr></thead>
            <tbody>
            <?php foreach ($catalog as $name => [$title, $about]): ?>
                <?php
                $row = $states[$name] ?? null;
                $h = WorkerState::health($row, $now);
                $q = $queues[$name] ?? null;
                ?>
                <tr>
                    <td class="ps-3"><strong><?= Html::encode($title) ?></strong><div class="small text-muted"><code><?= Html::encode($name) ?></code></div></td>
                    <td>
                        <span class="badge text-bg-<?= $tone[$h] ?>"><?= Html::encode(WorkerState::label($h)) ?></span>
                        <?php if ($h === WorkerState::BUSY && $row['busy_since'] !== null): ?><div class="small text-muted">уже <?= WorkerState::agoTag((int) $row['busy_since'], $now, true) ?></div><?php endif; ?>
                        <?php if ($h === WorkerState::NEVER): ?><div class="small text-muted">не включён или ещё не отмечался</div><?php endif; ?>
                    </td>
                    <td class="small" data-ws-tick="<?= Html::encode($name) ?>"><?= $row ? WorkerState::agoTag($row['last_tick_at'] !== null ? (int) $row['last_tick_at'] : null, $now) . '<div class="text-muted ws-ticks">проходов ' . (int) $row['ticks'] . ($row['errors'] ? ', с ошибкой ' . (int) $row['errors'] : '') . '</div>' : '—' ?></td>
                    <td class="small"><?= $row && $row['started_at'] !== null ? Html::encode(date('d.m.Y H:i', (int) $row['started_at'])) . '<div class="text-muted">pid ' . (int) $row['pid'] . '</div>' : '—' ?></td>
                    <td class="small">
                        <?php if ($q !== null): ?>
                            <?php foreach ($q['counts'] as [$label, $n, $t]): ?>
                                <span class="badge text-bg-<?= $n === 0 && $t !== 'success' ? 'light' : $t ?> me-1" title="<?= Html::encode($label) ?>"><?= (int) $n ?> <?= Html::encode($label) ?></span>
                            <?php endforeach; ?>
                            <?php if (!empty($q['note'])): ?><div class="text-warning mt-1"><?= WorkerState::withAgo((string) $q['note'], $now) ?></div><?php endif; ?>
                        <?php else: ?>—<?php endif; ?>
                    </td>
                    <td class="small pe-3"><?= $row && $row['last_error'] ? '<span class="text-danger">' . Html::encode(mb_strimwidth(\common\components\i18n\Tr::out((string) $row['last_error']), 0, 180, '…')) . '</span><div class="text-muted">' . WorkerState::agoTag((int) $row['last_error_at'], $now) . '</div>' : '<span class="text-muted">—</span>' ?></td>
                </tr>
                <tr class="table-light"><td colspan="6" class="ps-3 small text-muted py-1"><?= Html::encode($about) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div></div>

    <h2 class="h5">Задания воркеров и их ход</h2>
    <?php foreach ($catalog as $name => [$title]): ?>
        <?php if (!isset($queues[$name])) { continue; } $items = $queues[$name]['items']; ?>
        <div class="card mb-3"><div class="card-body p-0">
            <div class="d-flex align-items-center justify-content-between gap-2 p-3 pb-2">
                <h3 class="h6 mb-0"><?= Html::encode($title) ?> <span class="text-muted fw-normal small">· <code><?= Html::encode($name) ?></code></span></h3>
                <?php if (\common\components\worker\WorkerJobList::supports($name)): ?>
                    <button type="button" class="btn btn-sm btn-outline-secondary ws-history" data-worker="<?= Html::encode($name) ?>" data-title="<?= Html::encode($title) ?>">История</button>
                <?php endif; ?>
            </div>
            <?php if (!empty($queues[$name]['receivers'])): ?>
                <div class="px-3 pb-2 small">
                    <strong>Приёмники PACS:</strong>
                    <?php foreach ($queues[$name]['receivers'] as $rc): ?>
                        <span class="badge text-bg-<?= !$rc['active'] ? 'secondary' : ($rc['job'] !== null ? 'primary' : 'success') ?> fw-normal me-1">
                            <?= Html::encode($rc['name']) ?> —
                            <?= !$rc['active'] ? 'выключен' : ($rc['job'] !== null ? ((int) $rc['job'] < 0 ? 'занят шагом задачи (шаг #' . -(int) $rc['job'] . ')' : 'занят заданием #' . (int) $rc['job']) . ($rc['since'] ? ', ' . WorkerState::agoTag((int) $rc['since'], $now, true) : '') : 'свободен') ?>
                        </span>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <?php if ($items === []): ?>
                <p class="px-3 pb-3 mb-0 text-muted small">Заданий пока нет.</p>
            <?php else: ?>
            <?= $this->render('_jobs', ['items' => $items, 'name' => $name, 'now' => $now]) ?>
            <?php endif; ?>
        </div></div>
    <?php endforeach; ?>
