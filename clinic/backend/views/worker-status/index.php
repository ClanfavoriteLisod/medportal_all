<?php
// namespace backend\views\worker-status

use yii\helpers\Html;
use common\components\web\ViewScript;

/** @var yii\web\View $this */
/** @var array $board раскладка WorkerBoard::build() */
/** @var array $queues имя => [counts, items, note?] */
/** @var array|null $maintenance */
/** @var string $maintenanceOff */
/** @var int $now */

$this->title = 'Воркеры и очереди';
$this->params['breadcrumbs'][] = $this->title;
?>
<div class="worker-status-index">
    <h1><?= Html::encode($this->title) ?></h1>

    <div class="d-flex align-items-center flex-wrap gap-3 mb-3" id="ws-bar">
        <span id="ws-state" class="badge text-bg-success">обновляется</span>
        <span class="small text-muted">обновлено <span id="ws-at"><?= Html::encode(date('H:i:s', $now)) ?></span></span>
        <button type="button" class="btn btn-sm btn-outline-primary" id="ws-now">Обновить сейчас</button>
        <span class="small text-danger" id="ws-err" hidden></span>
    </div>

    <div id="ws-board" data-url="<?= Html::encode(\yii\helpers\Url::to(['data'])) ?>" data-ticket-url="<?= Html::encode(\yii\helpers\Url::to(['live/ticket'])) ?>" data-now="<?= (int) $now ?>" data-job-url="<?= Html::encode(\yii\helpers\Url::to(['job'])) ?>" data-history-url="<?= Html::encode(\yii\helpers\Url::to(['history'])) ?>" data-csrf="<?= Html::encode(Yii::$app->request->csrfToken) ?>">
        <?= $this->render('_board', ['board' => $board, 'queues' => $queues, 'maintenance' => $maintenance, 'maintenanceOff' => $maintenanceOff, 'now' => $now]) ?>
    </div>

    <dialog id="ws-dialog" class="ws-dialog">
        <div class="d-flex align-items-center justify-content-between gap-3 px-3 py-2 border-bottom">
            <h2 class="h6 mb-0" id="ws-dialog-title">История</h2>
            <button type="button" class="btn-close" id="ws-dialog-close" aria-label="Закрыть"></button>
        </div>
        <div id="ws-dialog-body" class="ws-dialog-body"></div>
    </dialog>
    <?php ViewScript::css($this, '@backend/assets/css/worker-status.css'); ?>
    <details class="small text-muted mt-3">
        <summary>Что значат состояния</summary>
        <ul class="mt-2 mb-0">
            <li><strong>работает</strong> — проходы идут; <strong>выполняет задание</strong> — идёт долгий проход (скачивание, упаковка, выгрузка).</li>
            <li><strong>проход с ошибкой</strong> — воркер жив, но последний проход упал: причина в строке, подробности — <code>journalctl</code>.</li>
            <li><strong>нет сигнала</strong> — процесс не отмечался дольше положенного (упал, завис, остановлен без отметки) или проход идёт дольше 4 ч.</li>
            <li><strong>остановлен</strong> — служба остановлена; <strong>не используются</strong> — модуль выключен или служба не включена.</li>
            <li>Воркер — служба systemd <code><?= Html::encode(\common\components\worker\WorkerBoard::project()) ?>-worker@&lt;имя&gt;</code>. Задания: 5 последних в строке, полный список — «История». Процент хода известен для скачивания (по файлам), упаковки (7-Zip) и выгрузки по частям (файлы от 16 МБ), иначе — «идёт».</li>
            <li>Страница обновляется сама, пока работает воркер <code>live-hub</code>; без него — кнопка «Обновить сейчас».</li>
        </ul>
    </details>
</div>
<?php ViewScript::js($this, '@frontend/assets/js/live.js'); ?>
<?php ViewScript::js($this, '@backend/assets/js/worker-status.js'); ?>
