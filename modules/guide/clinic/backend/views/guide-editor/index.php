<?php
// namespace backend\views\guide-editor

use common\components\web\ViewScript;
use yii\helpers\Html;
use yii\helpers\Url;

/** @var yii\web\View $this */
/** @var string $lang суффикс языка (uk, ru, en) */
/** @var array<string,string> $langs */
/** @var array{title:string,text:string,help:string} $values */
/** @var array<string,bool> $custom язык => текст менялся (не по умолчанию) */
/** @var array<string,array{label:string,active:bool}> $conditions метки блоков */
/** @var string $portal адрес портала */

$this->title = 'Инструкция для пациента — редактор';
$this->params['breadcrumbs'][] = ['label' => 'Модули', 'url' => ['/module/index']];
$this->params['breadcrumbs'][] = ['label' => 'Инструкция для пациента', 'url' => ['/module/view', 'id' => 'guide']];
$this->params['breadcrumbs'][] = 'Редактор';

// панель разметки: [подпись, подсказка, действие, значение]
$tools = [
    ['Раздел', 'Заголовок раздела «## » — номер ставится сам', 'line', '## '],
    ['Подраздел', 'Подзаголовок «### »', 'line', '### '],
    ['1. Шаг', 'Нумерованный шаг (строки подряд — один список)', 'line', '1. '],
    ['• Пункт', 'Пункт списка без номера', 'line', '- '],
    ['<b>Ж</b>', 'Жирный (Ctrl+B)', 'wrap', '**'],
    ['<span class="text-secondary">Примечание</span>', 'Примечание — серым (Ctrl+I)', 'wrap', '*'],
    ['{portal}', 'Адрес портала пациента' . ($portal !== '' ? ': ' . $portal : ''), 'insert', '{portal}'],
    ['Новая страница', 'Строка «===» — дальше печатается с нового листа', 'page', '==='],
];
?>
<div class="guide-editor">
    <div class="d-flex flex-wrap align-items-center gap-3 mb-2">
        <h1 class="h4 mb-0 me-auto"><?= Html::encode($this->title) ?></h1>
        <ul class="nav nav-pills">
            <?php foreach ($langs as $code => $name): ?>
                <li class="nav-item">
                    <?= Html::a(Html::encode($name) . ($custom[$code] ? ' <span class="badge text-bg-light border fw-normal" title="Текст изменён — не по умолчанию">изменён</span>' : ''),
                        ['index', 'lang' => $code], ['class' => 'nav-link py-1' . ($code === $lang ? ' active' : ''), 'data-ge-leave' => 1]) ?>
                </li>
            <?php endforeach; ?>
        </ul>
    </div>

    <div class="row g-3">
        <div class="col-xl-6">
            <?= Html::beginForm(['save'], 'post', ['id' => 'ge-form']) ?>
            <?= Html::hiddenInput('lang', $lang) ?>
            <div class="mb-2">
                <label class="form-label small mb-1" for="ge-title">Заголовок (вверху первой страницы, в теме письма)</label>
                <?= Html::textInput('title', $values['title'], ['id' => 'ge-title', 'class' => 'form-control js-ge-field', 'maxlength' => 255]) ?>
            </div>

            <label class="form-label small mb-1" for="ge-text">Текст</label>
            <div class="ge-toolbar d-flex flex-wrap gap-1 mb-1">
                <?php foreach ($tools as [$label, $hint, $act, $val]): ?>
                    <button type="button" class="btn btn-sm btn-outline-secondary" title="<?= Html::encode($hint) ?>" data-ge-act="<?= $act ?>" data-ge-val="<?= Html::encode($val) ?>"><?= $label ?></button>
                <?php endforeach; ?>
                <div class="dropdown">
                    <button type="button" class="btn btn-sm btn-outline-success dropdown-toggle" data-bs-toggle="dropdown" title="Выделенные строки показываются, только когда включён модуль">Только если…</button>
                    <ul class="dropdown-menu">
                        <?php foreach ($conditions as $tag => $c): ?>
                            <li><button type="button" class="dropdown-item" data-ge-act="cond" data-ge-val="<?= Html::encode($tag) ?>">
                                <?= Html::encode($c['label']) ?>
                                <span class="badge <?= $c['active'] ? 'text-bg-success' : 'text-bg-warning' ?> ms-1"><?= $c['active'] ? 'сейчас да' : 'сейчас нет' ?></span>
                                <div class="small text-muted">[[<?= Html::encode($tag) ?>]] … [[/<?= Html::encode($tag) ?>]]</div>
                            </button></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                <button type="button" class="btn btn-sm btn-link ms-auto" data-bs-toggle="collapse" data-bs-target="#ge-syntax">Как писать</button>
            </div>
            <div class="collapse" id="ge-syntax">
                <div class="card card-body py-2 mb-2 small">
                    <table class="table table-sm mb-1">
                        <tbody>
                        <tr><td style="width:40%"><code>## Вхід на портал</code></td><td>раздел; номер («1.», «2.») ставится сам по порядку</td></tr>
                        <tr><td><code>### Вхід за посиланням</code></td><td>подраздел</td></tr>
                        <tr><td><code>1. Відкрийте…</code><br><code>2. Натисніть…</code></td><td>шаги: строки подряд, цифры можно писать любые — нумерация сама</td></tr>
                        <tr><td><code>- пункт</code></td><td>список без номеров</td></tr>
                        <tr><td><code>**«Завантажити»**</code></td><td><b>жирный</b></td></tr>
                        <tr><td><code>*Фото має бути чітким.*</code></td><td>примечание — серым</td></tr>
                        <tr><td><code>{portal}</code></td><td>адрес портала пациента</td></tr>
                        <tr><td><code>===</code> (одна на строке)</td><td>новая печатная страница</td></tr>
                        <tr><td><code>[[video]]</code><br>…<br><code>[[/video]]</code></td><td>блок только при включённом модуле; метки — каждая на своей строке</td></tr>
                        <tr><td>пустая строка</td><td>новый абзац (между списком и текстом — обязательно)</td></tr>
                        </tbody>
                    </table>
                    <div class="text-muted">Блок «Если что-то не получается» печатается внизу каждого листа, в конце письма и страницы портала.</div>
                </div>
            </div>
            <?= Html::textarea('text', $values['text'], ['id' => 'ge-text', 'class' => 'form-control font-monospace js-ge-field', 'spellcheck' => 'true', 'style' => 'height:calc(100vh - 430px);min-height:360px;font-size:.85rem;line-height:1.45']) ?>

            <label class="form-label small mb-1 mt-2" for="ge-help">Блок «Если что-то не получается»</label>
            <?= Html::textarea('help', $values['help'], ['id' => 'ge-help', 'class' => 'form-control font-monospace js-ge-field', 'rows' => 4, 'style' => 'font-size:.85rem']) ?>

            <div class="d-flex flex-wrap align-items-center gap-2 mt-2">
                <button type="submit" class="btn btn-primary">Сохранить</button>
                <span class="small text-muted js-ge-dirty" hidden>есть несохранённые изменения · Ctrl+S — сохранить</span>
                <?php if ($custom[$lang]): ?>
                    <button type="submit" class="btn btn-link btn-sm text-danger ms-auto" form="ge-reset" data-ge-confirm="Вернуть текст по умолчанию (<?= Html::encode($langs[$lang]) ?>)? Ваш текст этого языка будет потерян.">Вернуть текст по умолчанию</button>
                <?php endif; ?>
            </div>
            <?= Html::endForm() ?>
            <?= Html::beginForm(['reset'], 'post', ['id' => 'ge-reset']) . Html::hiddenInput('lang', $lang) . Html::endForm() ?>
        </div>

        <div class="col-xl-6">
            <div class="position-sticky" style="top:.5rem">
                <div class="d-flex flex-wrap align-items-center gap-3 mb-1 small">
                    <strong>Как напечатается</strong>
                    <span class="text-muted js-ge-pages"></span>
                    <div class="form-check form-switch mb-0 ms-auto">
                        <input class="form-check-input" type="checkbox" id="ge-all" checked>
                        <label class="form-check-label" for="ge-all" title="Выкл. — как увидит пациент сейчас">показывать блоки выключенных модулей</label>
                    </div>
                </div>
                <div class="alert alert-warning py-1 px-2 small mb-1 js-ge-warn" hidden></div>
                <iframe id="ge-frame" class="w-100 border rounded bg-light" style="height:calc(100vh - 150px);min-height:420px" title="Предпросмотр"></iframe>
                <div class="small text-muted mt-1">Шапка с логотипом и телефонами — как в печати, администратор пациента — пример. Письмо и страница портала — тот же текст без деления на листы.</div>
            </div>
        </div>
    </div>
</div>
<?php
ViewScript::js($this, '@backend/assets/js/guide-editor.js', ['previewUrl' => Url::to(['preview']), 'lang' => $lang]);
