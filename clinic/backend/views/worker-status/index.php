<?php
// namespace backend\views\worker-status

use yii\helpers\Html;
use common\components\web\ViewScript;

/** @var yii\web\View $this */
/** @var array $catalog имя => [название, описание] */
/** @var array $states имя => строка worker_state */
/** @var array $queues имя => [counts, items, note?] */
/** @var int $now */

$this->title = 'Воркеры и очереди';
$this->params['breadcrumbs'][] = $this->title;
?>
<div class="worker-status-index">
    <h1><?= Html::encode($this->title) ?></h1>
    <p class="text-muted">
        Все фоновые процессы системы работают в клинике (на портале их нет). Воркер запускается службой systemd:
        <code>systemctl enable --now medportal-worker@&lt;имя&gt;</code>; страница обновляется сама (живым потоком, пока запущен воркер live-hub; без него — кнопка «Обновить сейчас»).
        «Нет сигнала» — процесс не отмечался дольше положенного (упал, завис или остановлен); «выполняет задание» — идёт долгий проход, например скачивание.
    </p>

    <div class="d-flex align-items-center flex-wrap gap-3 mb-3" id="ws-bar">
        <span id="ws-state" class="badge text-bg-success">обновляется</span>
        <span class="small text-muted">обновлено <span id="ws-at"><?= Html::encode(date('H:i:s', $now)) ?></span></span>
        <button type="button" class="btn btn-sm btn-outline-primary" id="ws-now">Обновить сейчас</button>
        <span class="small text-danger" id="ws-err" hidden></span>
    </div>

    <div id="ws-board" data-url="<?= Html::encode(\yii\helpers\Url::to(['data'])) ?>" data-ticket-url="<?= Html::encode(\yii\helpers\Url::to(['live/ticket'])) ?>" data-now="<?= (int) $now ?>" data-job-url="<?= Html::encode(\yii\helpers\Url::to(['job'])) ?>" data-history-url="<?= Html::encode(\yii\helpers\Url::to(['history'])) ?>" data-csrf="<?= Html::encode(Yii::$app->request->csrfToken) ?>">
        <?= $this->render('_board', ['catalog' => $catalog, 'states' => $states, 'queues' => $queues, 'now' => $now]) ?>
    </div>

    <dialog id="ws-dialog" class="ws-dialog">
        <div class="d-flex align-items-center justify-content-between gap-3 px-3 py-2 border-bottom">
            <h2 class="h6 mb-0" id="ws-dialog-title">История</h2>
            <button type="button" class="btn-close" id="ws-dialog-close" aria-label="Закрыть"></button>
        </div>
        <div id="ws-dialog-body" class="ws-dialog-body"></div>
    </dialog>
    <?php ViewScript::css($this, '@backend/assets/css/worker-status.css'); ?>
    <p class="text-muted small">По каждому воркеру показаны 5 последних заданий, которые он выполнял (в том числе с ошибкой); полный список с фильтрами — кнопка «История». Состояние задания показано с точки зрения этого воркера и не зависит от того, что потом произошло с исследованием. Процент хода: скачивание — по файлам, упаковка — по выводу 7-Zip, выгрузка в хранилище — по частям (для файлов меньше 16 МБ процента нет: они уходят одним запросом). Если процент неизвестен, показывается «идёт». Подробности по отдельному заданию — в журнале (скачивания: кабинет мед.администратора → «Скачивания»; связь с порталом: Система → Портал пациента).</p>
</div>
<?php ViewScript::js($this, '@frontend/modules/medadmin/assets/js/live.js'); ?>
<?php ViewScript::js($this, '@backend/assets/js/worker-status.js'); ?>
