<?php
// namespace backend\views\worker-status

use yii\helpers\Html;

/** @var array $board раскладка WorkerBoard::build(): attention, groups, unused, total, working */
/** @var array $queues имя => [counts, items, note?] */
/** @var array|null $maintenance режим обслуживания (Maintenance::state()) или null */
/** @var string $maintenanceOff команда снятия режима */
/** @var int $now */

$bad = count($board['attention']);
?>
    <?php if ($maintenance !== null): ?>
        <div class="alert alert-warning">
            <strong>Режим обслуживания — воркеры ждут, проходов нет.</strong>
            <?= $maintenance['reason'] !== '' ? Html::encode($maintenance['reason']) . ', ' : '' ?>с <?= Html::encode(date('d.m.Y H:i', (int) $maintenance['at'])) ?>.
            Снимается сам в конце обновления или копирования; если остался —
            <span class="ws-cmd"><code><?= Html::encode($maintenanceOff) ?></code> <button type="button" class="btn btn-sm btn-outline-secondary py-0 ws-copy" data-copy="<?= Html::encode($maintenanceOff) ?>">копировать</button></span>
        </div>
    <?php endif; ?>

    <div class="ws-summary mb-3">
        <?php if ($bad === 0): ?>
            <span class="ws-dot text-bg-success"></span> <strong>Все воркеры работают</strong> <span class="text-muted">(<?= (int) $board['working'] ?>)</span>
        <?php else: ?>
            <span class="ws-dot text-bg-danger"></span> <strong class="text-danger">Требуют внимания: <?= $bad ?></strong> <span class="text-muted">· работают <?= (int) $board['working'] ?> из <?= (int) $board['total'] ?></span>
        <?php endif; ?>
    </div>

    <?php $removalFails = class_exists(\common\components\storage\StorageRemoval::class) ? \common\components\storage\StorageRemoval::count() : 0; ?>
    <?php if ($removalFails > 0): ?>
        <div class="alert alert-warning py-2">
            Файлов, которые не удалось удалить из хранилищ: <strong><?= $removalFails ?></strong> — <?= Html::a('Хранилища → Ошибки удаления', ['/storage/removals']) ?> (повтор раз в сутки).
        </div>
    <?php endif; ?>

    <?php if ($bad > 0): ?>
        <div class="card border-danger mb-4">
            <div class="card-header bg-danger-subtle fw-semibold">Требует внимания</div>
            <div class="card-body p-0">
                <?php foreach ($board['attention'] as $it): ?>
                    <?= $this->render('_worker', ['it' => $it, 'q' => $queues[$it['name']] ?? null, 'open' => true, 'now' => $now]) ?>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>

    <?php foreach ($board['groups'] as $g): ?>
        <div class="card mb-3">
            <div class="card-header fw-semibold"><?= Html::encode($g['title']) ?></div>
            <div class="card-body p-0">
                <?php foreach ($g['items'] as $it): ?>
                    <?= $this->render('_worker', ['it' => $it, 'q' => $queues[$it['name']] ?? null, 'open' => false, 'now' => $now]) ?>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endforeach; ?>

    <?php if ($board['unused'] !== []): ?>
        <details class="card mb-3 ws-unused" data-ws-worker="_unused">
            <summary class="card-header fw-semibold">Не используются <span class="text-muted fw-normal">(<?= count($board['unused']) ?>)</span></summary>
            <div class="card-body p-0">
                <table class="table table-sm mb-0 align-middle">
                    <tbody>
                    <?php foreach ($board['unused'] as $it): ?>
                        <tr>
                            <td class="ps-3"><?= Html::encode($it['title']) ?> <code class="small"><?= Html::encode($it['name']) ?></code></td>
                            <td class="small text-muted"><?= Html::encode($it['reason']) ?></td>
                            <td class="small pe-3"><?php foreach ($it['commands'] as $cmd): ?><span class="ws-cmd"><code><?= Html::encode($cmd) ?></code> <button type="button" class="btn btn-sm btn-outline-secondary py-0 ws-copy" data-copy="<?= Html::encode($cmd) ?>">копировать</button></span><?php endforeach; ?>
                                <?php if (!empty($it['obsolete'])): ?><?= $this->render('_forget', ['name' => $it['name']]) ?><?php endif; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </details>
    <?php endif; ?>
