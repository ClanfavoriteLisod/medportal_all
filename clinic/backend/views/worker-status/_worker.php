<?php
// namespace backend\views\worker-status

use common\components\worker\WorkerBoard;
use common\components\worker\WorkerState;
use yii\helpers\Html;

/** @var array $it воркер из WorkerBoard::build(): name, title, about, health, row, reason, commands */
/** @var array|null $q очередь воркера из WorkerOverview::queues(): counts, items, note, receivers */
/** @var bool $open раскрыт по умолчанию (блок «Требует внимания») */
/** @var int $now */

$row = $it['row'];
$h = $it['health'];
$name = $it['name'];
// в строке — только то, что требует взгляда: ненулевые счётчики, кроме накопленных «отправлено/готово»
$brief = [];
foreach ($q['counts'] ?? [] as [$label, $n, $t]) {
    if ((int) $n > 0 && !in_array($t, ['success', 'secondary'], true)) {
        $brief[] = '<span class="' . ($t === 'danger' ? 'text-danger' : ($t === 'warning' ? 'text-warning' : '')) . '">' . Html::encode($label) . ' ' . (int) $n . '</span>';
    }
}
?>
<details class="ws-w" data-ws-worker="<?= Html::encode($name) ?>"<?= $open ? ' open' : '' ?>>
    <summary class="ws-w-sum">
        <span class="ws-dot text-bg-<?= WorkerBoard::TONE[$h] ?? 'secondary' ?>"></span>
        <span class="ws-w-name"><strong><?= Html::encode($it['title']) ?></strong> <code class="small"><?= Html::encode($name) ?></code></span>
        <span class="ws-w-state small" data-ws-tick="<?= Html::encode($name) ?>">
            <?= Html::encode(WorkerState::label($h)) ?><?php if ($h === WorkerState::BUSY && $row['busy_since'] !== null): ?> · уже <?= WorkerState::agoTag((int) $row['busy_since'], $now, true) ?><?php endif; ?>
            <?php if ($row !== null && $row['last_tick_at'] !== null): ?><span class="text-muted"> · проход <?= WorkerState::agoTag((int) $row['last_tick_at'], $now) ?> · <span class="ws-ticks">проходов <?= (int) $row['ticks'] ?><?= $row['errors'] ? ', с ошибкой ' . (int) $row['errors'] : '' ?></span></span><?php endif; ?>
        </span>
        <span class="ws-w-queue small"><?= $brief === [] ? '<span class="text-muted">очередь пуста</span>' : implode(' · ', $brief) ?></span>
    </summary>
    <div class="ws-w-body">
        <?php if ($it['reason'] !== null): ?>
            <div class="mb-2"><strong class="<?= $h === WorkerState::FAILING ? 'text-warning' : 'text-danger' ?>"><?= Html::encode(mb_strtoupper(mb_substr($it['reason'], 0, 1)) . mb_substr($it['reason'], 1)) ?>.</strong></div>
        <?php endif; ?>
        <?php if ($row !== null && $row['last_error']): ?>
            <?php $fresh = $h === WorkerState::FAILING; // ошибка прошла, если после неё были удачные проходы ?>
            <div class="mb-2 small"><?= $fresh ? '' : '<span class="text-muted">Последняя ошибка (после неё проходы идут без ошибок):</span> ' ?><span class="<?= $fresh ? 'text-danger' : 'text-muted' ?>"><?= Html::encode(\common\components\i18n\Tr::out((string) $row['last_error'])) ?></span> <span class="text-muted">— <?= WorkerState::agoTag((int) $row['last_error_at'], $now) ?></span></div>
        <?php endif; ?>
        <?php foreach ($it['commands'] as $cmd): ?>
            <div class="ws-cmd mb-1"><code><?= Html::encode($cmd) ?></code> <button type="button" class="btn btn-sm btn-outline-secondary py-0 ws-copy" data-copy="<?= Html::encode($cmd) ?>">копировать</button></div>
        <?php endforeach; ?>
        <?php if (!empty($it['obsolete'])): ?><div class="mb-2"><?= $this->render('_forget', ['name' => $name]) ?></div><?php endif; ?>
        <p class="small text-muted mb-2 mt-2"><?= Html::encode($it['about']) ?></p>
        <?php if ($row !== null && $row['started_at'] !== null): ?>
            <p class="small text-muted mb-2">Запущен <?= Html::encode(date('d.m.Y H:i', (int) $row['started_at'])) ?> · pid <?= (int) $row['pid'] ?></p>
        <?php endif; ?>
        <?php if ($q !== null): ?>
            <div class="mb-2">
                <?php foreach ($q['counts'] as [$label, $n, $t]): ?>
                    <span class="badge text-bg-<?= $n === 0 && $t !== 'success' ? 'light' : $t ?> fw-normal me-1"><?= (int) $n ?> <?= Html::encode($label) ?></span>
                <?php endforeach; ?>
                <?php if (!empty($q['note'])): ?><div class="small text-warning mt-1"><?= WorkerState::withAgo((string) $q['note'], $now) ?></div><?php endif; ?>
            </div>
            <?php if (!empty($q['receivers'])): ?>
                <div class="mb-2 small">
                    <strong>Приёмники PACS:</strong>
                    <?php foreach ($q['receivers'] as $rc): ?>
                        <span class="badge text-bg-<?= !$rc['active'] ? 'secondary' : ($rc['job'] !== null ? 'primary' : 'success') ?> fw-normal me-1">
                            <?= Html::encode($rc['name']) ?> —
                            <?= !$rc['active'] ? 'выключен' : ($rc['job'] !== null ? ((int) $rc['job'] < 0 ? 'занят шагом задачи (шаг #' . -(int) $rc['job'] . ')' : 'занят заданием #' . (int) $rc['job']) . ($rc['since'] ? ', ' . WorkerState::agoTag((int) $rc['since'], $now, true) : '') : 'свободен') ?>
                        </span>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <div class="d-flex align-items-center gap-2 mb-1">
                <span class="small fw-semibold">Последние задания</span>
                <?php if (\common\components\worker\WorkerJobList::supports($name)): ?>
                    <button type="button" class="btn btn-sm btn-outline-secondary py-0 ws-history" data-worker="<?= Html::encode($name) ?>" data-title="<?= Html::encode($it['title']) ?>">История</button>
                <?php endif; ?>
                <?php if (str_starts_with($name, 'task-')): ?><a class="small" href="<?= Html::encode(\yii\helpers\Url::to(['/task/index'])) ?>">Задачи обработки</a><?php endif; ?>
            </div>
            <?php if ($q['items'] === []): ?>
                <p class="text-muted small mb-0">Заданий пока нет.</p>
            <?php else: ?>
                <div class="table-responsive"><?= $this->render('_jobs', ['items' => $q['items'], 'name' => $name, 'now' => $now]) ?></div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</details>
