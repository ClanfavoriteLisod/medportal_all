<?php
// namespace backend\views\ops

use common\components\ops\JobRunner;
use common\models\SystemJob;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var SystemJob[] $jobs */
/** @var array{at:int,mode:string}|null $runner */
/** @var bool $alive */
/** @var array<string,mixed>|null $maintenance */
/** @var string $name имя проекта на сервере */

$this->title = 'Задания';
$this->params['breadcrumbs'][] = $this->title;
$types = [];
foreach (JobRunner::handlers() as $t => $cls) {
    $types[$t] = (new $cls())->title();
}
?>
<div class="ops-index">
    <h1><?= Html::encode($this->title) ?></h1>
    <p class="text-muted">Системные работы — резервные копии, восстановление, обновление. Backend только ставит заявку; выполняет исполнитель на сервере, по одной за раз. Ход и журнал каждой заявки — по ссылке.</p>

    <?php foreach (['success', 'danger'] as $type): ?>
        <?php if (Yii::$app->session->hasFlash($type)): ?><div class="alert alert-<?= $type ?>"><?= Html::encode(Yii::$app->session->getFlash($type)) ?></div><?php endif; ?>
    <?php endforeach; ?>

    <?php if ($maintenance !== null): ?>
        <div class="alert alert-warning">Включён режим обслуживания с <?= Html::encode(date('d.m.Y H:i', (int) $maintenance['at'])) ?>: <?= Html::encode((string) $maintenance['reason']) ?><?= $maintenance['job'] ? ' (заявка #' . (int) $maintenance['job'] . ')' : '' ?>.
            Пользователи видят «Технические работы», воркеры стоят. Если работы не идут, а режим остался — <code>php yii ops/maintenance off</code>.</div>
    <?php endif; ?>

    <div class="card mb-3"><div class="card-body d-flex flex-wrap justify-content-between align-items-start gap-2">
        <div>
            <div class="fw-semibold">Исполнитель:
                <?php if ($runner === null): ?><span class="badge text-bg-danger">ни разу не запускался</span>
                <?php elseif ($alive): ?><span class="badge text-bg-success">работает</span> <span class="small text-muted"><?= Html::encode($runner['mode'] === 'root' ? 'служба на сервере' : 'cron') ?>, отметка <?= Html::encode(date('H:i:s', $runner['at'])) ?></span>
                <?php else: ?><span class="badge text-bg-danger">не отвечает</span> <span class="small text-muted">последняя отметка <?= Html::encode(date('d.m.Y H:i:s', $runner['at'])) ?></span><?php endif; ?>
            </div>
            <?php if (!$alive): ?>
                <div class="small text-muted mt-1">
                    Сервер: служба <code><?= Html::encode($name) ?>-ops</code> — <code>systemctl status <?= Html::encode($name) ?>-ops</code>, включить: <code>systemctl enable --now <?= Html::encode($name) ?>-ops</code> (ставит установщик).<br>
                    Хостинг без root: в панели хостинга добавьте cron раз в минуту: <code>cd <?= Html::encode(dirname(Yii::getAlias('@common'))) ?> &amp;&amp; php yii ops/run --budget=50 &gt;/dev/null 2&gt;&amp;1</code>
                </div>
            <?php endif; ?>
        </div>
        <?= Html::beginForm(['selftest'], 'post') ?><?= Html::submitButton('Проверить исполнителя', ['class' => 'btn btn-outline-primary btn-sm', 'title' => 'Режим обслуживания на 5 секунд и действие от root — пользователи на это время увидят «Технические работы»', 'data-confirm' => 'Поставить заявку «Проверка исполнителя»? На несколько секунд включится режим обслуживания.']) ?><?= Html::endForm() ?>
    </div></div>

    <div class="card"><div class="card-body p-0">
        <table class="table table-sm table-striped mb-0 align-middle">
            <thead><tr><th class="ps-3">№</th><th>Что</th><th>Состояние</th><th>Шаг</th><th>Кто</th><th>Поставлена</th><th>Закончена</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($jobs as $j): ?>
                <tr>
                    <td class="ps-3"><?= Html::a('#' . (int) $j->id, ['view', 'id' => $j->id]) ?></td>
                    <td><?= Html::encode($types[$j->type] ?? $j->type) ?></td>
                    <td><span class="badge text-bg-<?= $j->statusTone() ?>"><?= Html::encode(SystemJob::statusLabels()[$j->status] ?? $j->status) ?></span></td>
                    <td class="small text-muted"><?= Html::encode((string) $j->step) ?></td>
                    <td class="small"><?= Html::encode($j->creator?->username ?? '—') ?></td>
                    <td class="small text-nowrap"><?= Html::encode(date('d.m.Y H:i', (int) $j->created_at)) ?><?= $j->run_after ? '<div class="text-muted">не раньше ' . Html::encode(date('d.m H:i', (int) $j->run_after)) . '</div>' : '' ?></td>
                    <td class="small text-nowrap"><?= $j->finished_at ? Html::encode(date('d.m.Y H:i', (int) $j->finished_at)) : '' ?></td>
                    <td class="text-end"><?php if ($j->status === SystemJob::QUEUED): ?><?= Html::beginForm(['cancel', 'id' => $j->id], 'post', ['class' => 'd-inline']) ?><?= Html::submitButton('Отменить', ['class' => 'btn btn-outline-secondary btn-sm py-0']) ?><?= Html::endForm() ?><?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if ($jobs === []): ?><tr><td colspan="8" class="ps-3 text-muted py-3">Заявок ещё не было.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div></div>
</div>
