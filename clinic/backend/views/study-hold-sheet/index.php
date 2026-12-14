<?php
// namespace backend\views\study-hold-sheet

use Medportal\GoogleSheets\SheetReader;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var bool $configured */
/** @var common\models\StudyHoldSheet|null $state */
/** @var string|null $email адрес сервисного аккаунта */
/** @var string|null $keyError */
/** @var bool $waiting есть задачи на шаге «Ожидание разрешения» */
/** @var array|null $check результат «Проверить подключение» */
/** @var string|null $checkError */

$this->title = 'Таблица врачей (Google Sheets)';
$s = Yii::$app->settings;
?>
<div class="study-hold-sheet-index">
    <h1><?= Html::encode($this->title) ?></h1>
    <p class="text-muted">Модуль «Выдача после разрешения»: галочка врача в его таблице разрешает выдачу исследования пациенту. Таблица читается воркером
        <code>study-hold-sheet</code> только пока есть исследования, ждущие разрешения. Настройки — <?= Html::a('Модули → «Выдача после разрешения»', ['/module/view', 'id' => 'study_hold']) ?>.</p>

    <div class="card mb-3"><div class="card-body">
        <dl class="row mb-0">
            <dt class="col-sm-3">Таблица</dt><dd class="col-sm-9"><?= trim((string) $s->get('study_hold.sheet_url')) !== '' ? Html::encode((string) $s->get('study_hold.sheet_url')) : '<span class="text-muted">не задана</span>' ?></dd>
            <dt class="col-sm-3">Лист / строка заголовка</dt><dd class="col-sm-9"><?= Html::encode(((string) $s->get('study_hold.sheet_name')) ?: 'первый лист') ?> / <?= (int) $s->get('study_hold.sheet_header_row') ?></dd>
            <dt class="col-sm-3">Колонки</dt><dd class="col-sm-9">MOID: <code><?= Html::encode((string) $s->get('study_hold.col_moid')) ?: '—' ?></code>, ФИО: <code><?= Html::encode((string) $s->get('study_hold.col_name')) ?: '—' ?></code>, дата: <code><?= Html::encode((string) $s->get('study_hold.col_date')) ?: '—' ?></code>, галочка: <code><?= Html::encode((string) $s->get('study_hold.col_ok')) ?: '—' ?></code></dd>
            <dt class="col-sm-3">Сервисный аккаунт</dt><dd class="col-sm-9"><?php if ($email !== null): ?><code><?= Html::encode($email) ?></code> — с этим адресом нужно «поделиться» таблицей (право «Читатель»)<?php elseif ($keyError !== null): ?><span class="text-danger"><?= Html::encode($keyError) ?></span><?php else: ?><span class="text-muted">ключ не задан</span><?php endif; ?></dd>
            <dt class="col-sm-3">Окно чтения</dt><dd class="col-sm-9">последние <?= (int) $s->get('study_hold.sheet_tail') ?> строк<?= $state !== null && $state->last_row !== null ? ' (конец таблицы — строка ' . (int) $state->last_row . '; следующее чтение — со строки ' . \common\components\hold\StudyHoldSheetCheck::fromRow() . ')' : ' (первое чтение — вся таблица)' ?></dd>
            <dt class="col-sm-3">Последнее чтение</dt><dd class="col-sm-9">
                <?php if ($state === null || $state->read_at === null): ?><span class="text-muted">ещё не читалась</span>
                <?php elseif ($state->ok): ?><?= Html::encode(date('d.m.Y H:i:s', (int) $state->read_at)) ?>, строк <?= (int) $state->rows ?>
                <?php else: ?><span class="text-danger"><?= Html::encode(date('d.m.Y H:i:s', (int) $state->read_at)) ?>: <?= Html::encode((string) $state->error) ?></span><?php endif; ?>
                <div class="small text-muted"><?= $waiting ? 'Есть исследования, ждущие разрешения: воркер читает таблицу.' : 'Никто не ждёт разрешения: воркер таблицу не читает.' ?></div></dd>
        </dl>
    </div></div>

    <?= Html::beginForm(['check'], 'post', ['class' => 'mb-3']) ?><?= Html::submitButton('Проверить подключение', ['class' => 'btn btn-primary', 'disabled' => !$configured]) ?>
    <span class="text-muted small ms-2"><?= $configured ? 'Прочитать таблицу сейчас (только нужные колонки) и показать найденные колонки и последние строки; разрешения не ставятся.' : 'Заполните адрес, ключ и колонки MOID и галочки.' ?></span><?= Html::endForm() ?>

    <?php if ($checkError !== null): ?><div class="alert alert-danger"><?= Html::encode($checkError) ?></div><?php endif; ?>
    <?php if ($check !== null): ?>
        <div class="alert alert-success">Таблица прочитана: строк данных <?= count($check['rows']) ?>, последняя — <?= (int) $check['last_row'] ?>; ниже — последние 10. Колонки: <?php foreach ($check['columns'] as $name => $letter): ?><code><?= Html::encode($name) ?> = <?= Html::encode($letter) ?></code> <?php endforeach; ?></div>
        <table class="table table-sm table-bordered">
            <thead><tr><th>Строка</th><th>MOID</th><th>ФИО</th><th>Дата</th><th>Галочка</th></tr></thead>
            <tbody>
            <?php foreach (array_slice($check['rows'], -10, 10, true) as $n => $row): ?>
                <tr><td><?= (int) $n ?></td><td><?= Html::encode((string) ($row['moid'] ?? '')) ?></td><td><?= Html::encode((string) ($row['name'] ?? '')) ?></td>
                    <td><?= Html::encode(SheetReader::date($row['date'] ?? null) ?? '—') ?> <span class="text-muted small"><?= Html::encode(var_export($row['date'] ?? null, true)) ?></span></td>
                    <td><?= SheetReader::checked($row['ok'] ?? null) ? '✓' : '—' ?> <span class="text-muted small"><?= Html::encode(var_export($row['ok'] ?? null, true)) ?></span></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>

    <h2 class="h6 mt-4">Подключение (один раз; подробно — clinic/docs/GOOGLE-SHEETS.md)</h2>
    <ol class="small">
        <li>Google Cloud (рабочий аккаунт клиники) → проект → «APIs &amp; Services» → включить <b>Google Sheets API</b>.</li>
        <li>IAM → Сервисные аккаунты → создать → «Ключи» → «Добавить ключ» → JSON. Содержимое файла — в настройку «ключ сервисного аккаунта» (хранится зашифрованным).</li>
        <li>Врач-владелец таблицы: «Поделиться» → адрес сервисного аккаунта (выше) → «Читатель». Работает и для таблицы в личном аккаунте.</li>
        <li>Серверу клиники нужен доступ к <code>oauth2.googleapis.com</code> и <code>sheets.googleapis.com</code> (HTTPS, порт 443).</li>
        <li>Включить воркер <code>study-hold-sheet</code> (Мониторинг → Воркеры), заполнить колонки, нажать «Проверить подключение».</li>
    </ol>
</div>
