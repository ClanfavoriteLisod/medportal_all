<?php
// namespace backend\views\handout-doc

use common\components\handout\tpl\TplFields;
use yii\helpers\Html;

/** Справка по конструктору документов: как устроены документы, блоки, шаблоны блоков (Twig), оформление; что и где править. */
/** @var yii\web\View $this */
/** @var array<string,array> $types */
/** @var array<string,common\components\handout\tpl\TplSource> $sources */

$this->title = 'Как устроены блоки и шаблоны';
$this->params['breadcrumbs'][] = ['label' => 'Модули', 'url' => ['/module/index']];
$this->params['breadcrumbs'][] = ['label' => 'Печать и отправка пациенту', 'url' => ['/module/view', 'id' => 'handout']];
$this->params['breadcrumbs'][] = ['label' => 'Шаблоны документов', 'url' => ['index']];
$this->params['breadcrumbs'][] = 'Справка';
$c = static fn (string $s): string => '<code>' . Html::encode($s) . '</code>';
$pre = static fn (string $s): string => '<pre class="bg-light border rounded p-2 small mb-2" style="white-space:pre-wrap">' . Html::encode($s) . '</pre>';
?>
<div class="handout-help" style="max-width:62rem">
<h1 class="h4"><?= Html::encode($this->title) ?></h1>
<div class="list-group list-group-horizontal-md small mb-3 flex-wrap">
    <a class="list-group-item" href="#h-idea">1. Из чего состоит</a><a class="list-group-item" href="#h-doc">2. Конструктор</a><a class="list-group-item" href="#h-subst">3. Подстановки и условия</a>
    <a class="list-group-item" href="#h-types">4. Встроенные блоки</a><a class="list-group-item" href="#h-code">5. Шаблоны блоков (код)</a><a class="list-group-item" href="#h-rules">6. Правила вёрстки</a>
    <a class="list-group-item" href="#h-new">7. Свой блок по шагам</a><a class="list-group-item" href="#h-fix">8. Если сломалось</a><a class="list-group-item" href="#h-dev">9. Для разработчика</a>
</div>

<h2 class="h5 mt-4" id="h-idea">1. Из чего состоит</h2>
<ul>
    <li><strong>Документ</strong> (буклет входа, буклет исследования, инструкция…) — список <strong>блоков</strong> по порядку: шапка, заголовок, текст, колонки, блок в рамке, QR-код, поле, предупреждение… Блоки бывают вложенными
        (в «Колонках» — «Блоки в рамке», в рамке — текст, QR-код, поля). Блоки и их порядок общие для всех языков, тексты — у каждого языка свои.</li>
    <li><strong>Тип блока</strong> — как блок выглядит: его <em>поля</em> (что настраивается в конструкторе: текст, цвет, размер…) и <em>шаблоны</em> — код для печати и PDF, для письма,
        для текста письма и CSS. Изменение типа действует сразу во всех документах. Встроенные типы можно менять и вернуть; можно сделать свой тип — копией любого.</li>
    <li><strong>Оформление</strong> — общие цвета, шрифты и вид письма (фон, ширина карточки); шаблоны блоков берут их как <?= $c('{{ theme.primary }}') ?>.</li>
    <li><strong>Рамка документа</strong> (особый тип <?= $c('frame') ?>) — общий CSS листа, оболочка письма (фон, белая карточка, «Отправлено …») и текста письма. Правится как тип блока.</li>
    <li>Каждое сохранение документа, типа блока или оформления — <strong>версия</strong> (кто и когда): любую можно вернуть. Документ можно <strong>выгрузить файлом</strong> и загрузить
        на другом сервере (dev → prod): вместе с ним переносятся изменённые и свои типы блоков, которые в нём есть, и картинки.</li>
    <li><strong>Инструкция</strong> ещё и страница портала: после каждого сохранения (документа, типа блока, оформления) клиника сама собирает её на трёх языках и отправляет
        порталу. Блоки «только если модуль включён» портал решает сам — при включении модуля пересобирать не нужно. Предпросмотр — кнопка «Портал».</li>
    <li>Что получается: <strong>лист</strong> (печать в браузере, PDF через Chromium или dompdf, JPG), <strong>письмо</strong> (HTML, картинки и QR-коды — вложениями) и <strong>текст письма</strong>
        (для почтовых программ без HTML; он же — в истории уведомлений, пароль там точками).</li>
</ul>

<h2 class="h5 mt-4" id="h-doc">2. Конструктор документа</h2>
<ul>
    <li>Слева — блоки. Перетаскивайте мышкой: на строку — перед ней или после (по верхней/нижней половине), на «…сюда» — внутрь блока с вложенными.
        Кнопки: ↑ ↓ — переставить, ⧉ — копия, ✂ — вырезать, ⎘ — вставить вырезанный (после выбранного; в выбранный блок с вложенными — внутрь), ✕ — удалить.</li>
    <li>«+ Блок» — новый блок после выбранного (в пустой блок с вложенными — внутрь).</li>
    <li>В середине — настройки выбранного блока. Текстовые поля помечены языком (UK/RU/EN) — правится выбранный вверху язык. «(по умолчанию)» — значение из типа блока.</li>
    <li>Справа — предпросмотр на примере данных: «Лист», «Письмо», «Текст письма». Переключатели над ним — условия (выдана ли ссылка, есть ли пароль…), «скрытые условием» —
        показать штриховой рамкой блоки, которые сейчас не видны. Щелчок по блоку в предпросмотре выбирает его слева. Красная рамка листа — текст не помещается на лист.</li>
    <li>Сверху — тема письма (она же имя файла PDF); «Сохранить» (Ctrl+S). «Ещё» — версии, выгрузить файлом, загрузить из файла, вернуть по умолчанию.</li>
</ul>

<h2 class="h5 mt-4" id="h-subst">3. Подстановки и условия</h2>
<p>В текстовых полях блоков и в теме письма:</p>
<ul>
    <li><?= $c('{name}') ?> — значение (ФИО, ссылка, пароль…). Какие есть у документа — в конструкторе, ссылка «подставить» над полем. У всех документов есть <?= $c('{today}') ?> — сегодняшняя дата.</li>
    <li><?= $c('{if until} до {until}{/if}') ?> — кусок текста только при условии (без вложенности). <?= $c('{if !link}…{/if}') ?> — если нет.</li>
</ul>
<p>У всех документов есть и условия «где»: <?= $c('print') ?> — в печати и PDF, <?= $c('mail') ?> — в письме (и тексте письма), <?= $c('web') ?> — на странице портала
    (у инструкции). Например, шапка с логотипом — <?= $c('!web') ?>: на портале своя шапка сайта.</p>
<p>У блока — «Показывать, только если»: пусто — всегда; <?= $c('password') ?> — есть; <?= $c('!password') ?> — нет; <?= $c('password | !link') ?> — любое из; <?= $c('a & b') ?> — оба сразу (& сильнее |).
    Скрытый блок не занимает места; в «Колонках» и «Блоке в рамке» номер и ширина считаются по видимым.</p>
<table class="table table-sm small">
    <thead><tr><th>Документ</th><th>Подстановки</th><th>Условия</th></tr></thead>
    <?php foreach ($sources as $code => $s): ?>
        <tr><td><?= Html::encode($s->title()) ?><br><code><?= Html::encode($code) ?></code></td>
            <td><?php foreach ($s->vars() as $k => $v): ?><?= $c('{' . $k . '}') ?> — <?= Html::encode($v) ?><br><?php endforeach; ?></td>
            <td><?php foreach ($s->flags() as $k => $v): ?><?= $c($k) ?> — <?= Html::encode($v) ?><br><?php endforeach; ?></td></tr>
    <?php endforeach; ?>
</table>

<h2 class="h5 mt-4" id="h-types">4. Встроенные блоки</h2>
<table class="table table-sm small">
    <thead><tr><th>Блок</th><th>Код</th><th>Что это и поля (<?= $c('b.поле') ?> в шаблоне)</th></tr></thead>
    <?php foreach ($types as $code => $t): ?>
        <tr><td class="text-nowrap"><?= Html::a(Html::encode($t['title']), ['/handout-block/edit', 'code' => $code]) ?></td><td><code><?= Html::encode($code) ?></code></td>
            <td><?= Html::encode($t['description']) ?>
                <?php if ($t['fields'] !== []): ?><br><?php foreach ($t['fields'] as $f): ?><?= $c('b.' . $f['key']) ?> — <?= Html::encode($f['label']) ?> (<?= Html::encode($f['type']) ?>); <?php endforeach; ?><?php endif; ?></td></tr>
    <?php endforeach; ?>
</table>
<p class="small">Особые типы (поведение задано кодом, вид — шаблоном): <?= $c('frame') ?> — рамка документа (в документ не добавляется); <?= $c('page-break') ?> — дальше с нового листа;
    <?= $c('page-footer') ?> — его вложенные блоки внизу каждого листа (в письме — по полю «Показывать и в письме»). Оба работают только на верхнем уровне документа.</p>

<h2 class="h5 mt-4" id="h-code">5. Шаблоны блоков (код)</h2>
<p>Шаблоны пишутся на <strong>Twig</strong> (документация: <a href="https://twig.symfony.com/doc/3.x/" target="_blank" rel="noopener">twig.symfony.com/doc/3.x</a>) в безопасном режиме:
    доступны только перечисленные ниже теги, фильтры и функции. У каждого типа четыре шаблона (вкладки на странице типа):</p>
<ul>
    <li><strong>Печать и PDF</strong> — HTML листа. Классы — из «CSS печати».</li>
    <li><strong>Письмо</strong> — HTML письма (таблицы, стили в <?= $c('style="…"') ?>). Пусто — как печать.</li>
    <li><strong>Текст письма</strong> — без разметки; пусто — блок в тексте не выводится.</li>
    <li><strong>CSS печати</strong> — стили листа (один раз на документ, не на каждый блок); значения оформления — <?= $c('{{ theme.border }}') ?>.</li>
</ul>
<h3 class="h6">Что доступно в шаблоне</h3>
<table class="table table-sm small">
    <tr><td><?= $c('b') ?></td><td>настройки этого блока: <?= $c('b.title') ?>, <?= $c('b.text') ?>… — уже на языке документа и с подстановками ({name} заменено). Тексты экранируются сами (<?= $c('{{ b.title }}') ?> безопасно).</td></tr>
    <tr><td><?= $c('children') ?></td><td>готовый HTML вложенных блоков (у типа «с вложенными»): <?= $c('{{ children }}') ?></td></tr>
    <tr><td><?= $c('items') ?></td><td>то же списком, по одному вложенному блоку: <?= $c('{% for it in items %}<td>{{ it }}</td>{% endfor %}') ?>; <?= $c('items|length') ?> — сколько видно</td></tr>
    <tr><td><?= $c('pos') ?>, <?= $c('count') ?></td><td>номер блока среди видимых соседей (с 1) и сколько их — для нумерации и «если блок один — по центру»</td></tr>
    <tr><td><?= $c('data') ?></td><td>данные пациента: <?= $c('data.name') ?>, <?= $c('data.link') ?>, <?= $c('data.today') ?>… (как подстановки)</td></tr>
    <tr><td><?= $c('flags') ?></td><td>условия: <?= $c('{% if flags.password %}') ?></td></tr>
    <tr><td><?= $c('theme') ?></td><td>оформление: <?= $c('theme.primary') ?>, <?= $c('theme.primary_dark') ?>, <?= $c('theme.text') ?>, <?= $c('theme.muted') ?>, <?= $c('theme.faint') ?>, <?= $c('theme.border') ?>,
        <?= $c('theme.soft') ?>, <?= $c('theme.warn_bg') ?>, <?= $c('theme.warn_border') ?>, <?= $c('theme.font') ?>, <?= $c('theme.mono') ?>, <?= $c('theme.font_size') ?>, <?= $c('theme.mail_*') ?>, <?= $c('theme.brand_text') ?>, <?= $c('theme.brand_color') ?></td></tr>
    <tr><td><?= $c('lang') ?>, <?= $c('target') ?>, <?= $c('mask') ?></td><td>язык (uk, ru, en); что собирается (print, mail, text, web — страница портала по шаблону печати); в тексте для истории уведомлений — true (прятать пароли)</td></tr>
    <tr><td><?= $c('content') ?>, <?= $c('subject') ?></td><td>только в рамке документа (<?= $c('frame') ?>): собранные блоки и тема письма</td></tr>
</table>
<h3 class="h6">Функции и фильтры</h3>
<table class="table table-sm small">
    <tr><td><?= $c('qr(ссылка)') ?></td><td>адрес картинки QR-кода: <?= $c('<img src="{{ qr(b.value) }}">') ?> (в письме — вложение, в печати — встроенная картинка); пустая ссылка — пусто</td></tr>
    <tr><td><?= $c('logo()') ?></td><td>адрес логотипа (backend → Оформление портала) или пусто</td></tr>
    <tr><td><?= $c('image(b.image)') ?></td><td>адрес загруженной картинки (поле типа image)</td></tr>
    <tr><td><?= $c('contacts(телефоны, администратор)') ?></td><td>список <?= $c('{label, value}') ?>: телефоны клиники, личный администратор пациента; <?= $c('contacts(true, false)') ?> — только телефоны</td></tr>
    <tr><td><?= $c("t('Русский текст', {date: data.today})") ?></td><td>перевод на язык документа из словаря портала (для своих подписей лучше поле блока)</td></tr>
    <tr><td><?= $c('|md') ?>, <?= $c('|md(true)') ?></td><td>Markdown → HTML (безопасный); true — разделы «## » нумеруются по порядку во всём документе. В письме абзацы и списки получают отступы в атрибутах.</td></tr>
    <tr><td>теги</td><td><?= $c('if') ?>, <?= $c('for') ?>, <?= $c('set') ?>, <?= $c('apply') ?></td></tr>
    <tr><td>фильтры</td><td><?= $c('escape e raw upper lower capitalize title trim length join default nl2br replace split first last slice number_format url_encode striptags format abs round keys merge batch reverse sort json_encode md date') ?></td></tr>
    <tr><td>функции</td><td><?= $c('qr logo image contacts t range max min cycle') ?>; операторы Twig — все (<?= $c('~') ?> — склеить строки, <?= $c('?:') ?>, <?= $c('and or not') ?>, математика)</td></tr>
</table>
<p class="small">Нельзя: вызывать методы объектов, подключать другие шаблоны, обращаться к файлам и базе — безопасный режим остановит шаблон с ошибкой.</p>
<h3 class="h6">Пример: блок «Подпись врача» (поля и шаблоны)</h3>
<?= $pre('Поля:
[
  {"key": "name", "label": "Врач", "type": "text", "default": ""},
  {"key": "role", "label": "Должность", "type": "text", "default": ""},
  {"key": "align", "label": "Выравнивание", "type": "select", "default": "right", "options": {"left": "слева", "right": "справа"}}
]

Печать и PDF:
{% if b.name|trim %}<div class="t-sign" style="text-align:{{ b.align }}"><strong>{{ b.name }}</strong><br><span>{{ b.role }}</span></div>{% endif %}

Письмо:
{% if b.name|trim %}<p style="margin:12px 0 0;text-align:{{ b.align }};font-size:14px;line-height:20px;color:{{ theme.text }};font-family:{{ theme.mail_font }};"><strong>{{ b.name }}</strong><br><span style="color:{{ theme.muted }};">{{ b.role }}</span></p>{% endif %}

Текст письма:
{{ b.name }}, {{ b.role }}

CSS печати:
.t-sign { margin-top: 6mm; }
.t-sign span { color: {{ theme.muted }}; font-size: 9pt; }') ?>
<h3 class="h6">Пример: блок с вложенными (две колонки, номер)</h3>
<?= $pre('{% set num = count > 1 %}
<div class="t-card">
  {% if num %}<span class="t-n">{{ pos }}</span>{% endif %}<strong>{{ b.title }}</strong>
  {{ children }}
</div>') ?>

<h2 class="h5 mt-4" id="h-rules">6. Правила вёрстки</h2>
<ul>
    <li><strong>Печать и PDF.</strong> Один и тот же HTML идёт в браузер, Chromium и dompdf. dompdf не знает flex и grid — колонки делайте таблицей (<?= $c('<table class="t-cols">') ?>, ширины ячеек в %).
        Размеры — в мм или pt. Лист A4, поля 14 мм; шапка, низ листа и «новый лист» — блоками. Красная рамка в предпросмотре — текст не помещается на лист.</li>
    <li><strong>Письмо.</strong> Outlook (движок Word) не понимает CSS-классы, flex, grid, max-width у блоков, margin у таблиц с фоном, border-radius:
        только таблицы с атрибутами <?= $c('width') ?>, <?= $c('bgcolor') ?> и стили в <?= $c('style') ?> у каждой ячейки; шрифт — на каждой ячейке; отступ над плашкой — отдельным
        <?= $c('<div style="height:16px;line-height:16px;font-size:0">&nbsp;</div>') ?>; кнопка — VML (см. тип «Кнопка-ссылка»). Картинки — только PNG/JPEG (через qr(), logo(), image() — они вкладываются в письмо).</li>
    <li><strong>Текст письма.</strong> Без разметки; каждая строка шаблона — строка письма; лишние пустые строки убираются.</li>
    <li>Проверка: предпросмотр «Лист», «Письмо», «Текст» с разными условиями; затем отправить себе («Отправить на мою почту» в окне печати) и открыть в Outlook.</li>
</ul>

<h2 class="h5 mt-4" id="h-new">7. Свой блок по шагам</h2>
<ol>
    <li>Шаблоны документов → Типы блоков → откройте похожий тип → «Создать копию»: код (латиница, напр. <?= $c('sign') ?>) и название.</li>
    <li>Вкладка «Поля» — что будет настраиваться (JSON, см. пример выше). Типы полей: <?php foreach (TplFields::LABELS as $k => $v): ?><?= $c($k) ?> — <?= Html::encode($v) ?>; <?php endforeach; ?></li>
    <li>Вкладки «Печать и PDF», «Письмо», «Текст письма», «CSS печати» — шаблоны; справа — предпросмотр с полями по умолчанию.</li>
    <li>«Сохранить» — тип появился в «+ Блок» конструктора. Добавьте блок в документ, заполните поля, проверьте предпросмотр, сохраните документ.</li>
</ol>

<h2 class="h5 mt-4" id="h-fix">8. Если сломалось</h2>
<ul>
    <li>Ошибка в шаблоне блока не ломает документ: на месте блока — красная пометка «Ошибка шаблона», в предпросмотре — текст ошибки с номером строки.</li>
    <li>«Версии» у документа, типа блока и оформления — вернуть любую прежнюю. «Вернуть по умолчанию» / «Вернуть встроенный» — как было в программе.</li>
    <li>Неизвестная подстановка <?= $c('{xxx}') ?> или условие — остаются как есть и показываются предупреждением.</li>
</ul>

<h2 class="h5 mt-4" id="h-dev">9. Для разработчика</h2>
<ul class="small">
    <li>Движок: <?= $c('modules/handout/clinic/common/components/handout/tpl/') ?> — <?= $c('Tpl') ?> (хранилище), <?= $c('TplRenderer') ?> (сборка, Twig в песочнице), <?= $c('TplFields') ?>, <?= $c('TplExpr') ?>, <?= $c('TplDoc') ?> (документ с данными пациента для окна печати и писем), <?= $c('TplSource') ?>.</li>
    <li>Встроенные типы блоков: <?= $c('tpl/blocks/<код>/') ?> — <?= $c('block.json') ?> (название, поля, особый), <?= $c('print.twig') ?>, <?= $c('mail.twig') ?>, <?= $c('text.twig') ?>, <?= $c('style.css') ?>.</li>
    <li>Документы по умолчанию — у модуля-владельца (точка <?= $c('handout.document') ?>, класс <?= $c('TplSource') ?>): буклеты — <?= $c('modules/cabinet/clinic/common/components/cabinet/documents/*.json') ?>, данные пациента — <?= $c('BookletDocs') ?>.</li>
    <li>Изменённое в backend — таблицы <?= $c('handout_block_type') ?>, <?= $c('handout_document') ?> (оформление — код <?= $c('_theme') ?>), <?= $c('handout_version') ?>, <?= $c('handout_asset') ?>.</li>
    <li>Новый документ: класс с <?= $c('TplSource') ?> (подстановки, условия, пример, документ по умолчанию) в extensions() модуля под <?= $c('handout.document') ?> + место, где он собирается (<?= $c('new TplDoc(код, данные)') ?>).</li>
</ul>
</div>
