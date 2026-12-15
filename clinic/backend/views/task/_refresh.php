<?php
// namespace backend\views\task

use common\components\live\TaskTopic;
use common\components\web\ViewScript;
use yii\helpers\Json;
use yii\helpers\Url;

/**
 * Живое обновление страниц «Задачи обработки» и «Задача #N» (заменяет вид пакета medportal/tasks): тема `task:<id>` / `task:active` хаба live-hub.
 * Ход шагов подставляется на месте; сменилось состояние (rev) — перечитывается блок [data-task-live] (раскрытые журналы остаются раскрытыми).
 * Нет потока (воркер live-hub не запущен, поток оборвался) — как раньше: опрос раз в 3 с, пока есть задачи в работе.
 *
 * @var yii\web\View $this
 * @var bool $active есть ли задачи в работе
 * @var string|null $topic тема страницы
 */
$topic = $topic ?? null;
$rev = null;
if ($topic !== null) {
    $key = substr($topic, 5);
    $rev = (new TaskTopic())->snapshot([$key])[$key]['data']['rev'] ?? null; // версия, с которой отрисована страница: первое событие с той же версией ничего не перечитывает
    ViewScript::js($this, '@frontend/assets/js/live.js');
}
$cfg = Json::htmlEncode(['active' => (bool) $active, 'topic' => $topic, 'rev' => $rev, 'ticketUrl' => Url::to(['live/ticket'])]);
$this->registerJs("(function (cfg) {\n" . <<<'JS'
  var box = document.querySelector('[data-task-live]');
  if (!box || !window.fetch) { return; }
  var busy = false, timer = null, lastRev = cfg.rev, debounce = null, liveOn = false;
  function keep(el) {
    var open = {};
    el.querySelectorAll('details[data-keep]').forEach(function (d) { open[d.getAttribute('data-keep')] = d.open; });
    return open;
  }
  function reload() {
    var a = document.activeElement; // в фильтре что-то вводят — не мешаем
    if (busy || document.hidden || (a && box.contains(a) && /^(INPUT|SELECT|TEXTAREA)$/.test(a.tagName))) { return; }
    busy = true;
    fetch(location.href, {credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}}).then(function (r) { return r.ok ? r.text() : null; }).then(function (html) {
      busy = false;
      if (!html) { return; }
      var n = new DOMParser().parseFromString(html, 'text/html').querySelector('[data-task-live]');
      if (!n || n.innerHTML === box.innerHTML) { return; }
      var open = keep(box), y = window.scrollY;
      box.innerHTML = n.innerHTML;
      box.setAttribute('data-task-live', n.getAttribute('data-task-live'));
      box.querySelectorAll('details[data-keep]').forEach(function (d) { var k = d.getAttribute('data-keep'); if (k in open) { d.open = open[k]; } });
      window.scrollTo(window.scrollX, y);
      if (n.getAttribute('data-task-live') === 'done') { poll(false); } // всё закончилось — опрашивать нечего
    }, function () { busy = false; });
  }
  function poll(on) {
    if (on && !timer && box.getAttribute('data-task-live') === 'active') { timer = setInterval(reload, 3000); }
    if (!on && timer) { clearInterval(timer); timer = null; }
  }
  function size(b) { var n = ['Б', 'КБ', 'МБ', 'ГБ', 'ТБ'], i = 0; while (b >= 1024 && i < n.length - 1) { b /= 1024; i++; } return (i ? b.toFixed(1).replace('.', ',') : String(b)) + ' ' + n[i]; }
  function units(map) {
    Object.keys(map || {}).forEach(function (id) {
      var el = box.querySelector('[data-step-units="' + id + '"]'), u = map[id];
      if (!el || u[1] === null || !u[1]) { return; }
      var pct = Math.min(100, Math.floor(100 * u[0] / u[1])), kind = el.getAttribute('data-units') || '', t; // как Progress::unitsText
      if (kind === 'percent') { t = pct + '%'; }
      else if (kind === 'bytes') { t = size(u[0]) + ' / ' + size(u[1]) + ' (' + pct + '%)'; }
      else { t = u[0] + ' / ' + u[1] + (kind ? ' ' + kind : '') + ' (' + pct + '%)'; }
      if (el.textContent !== t) { el.textContent = t; }
    });
  }
  function onUpdate(msg) {
    if (!msg || msg.topic !== cfg.topic || !msg.data) { return; }
    units(msg.data.units);
    if (msg.data.rev !== lastRev) {
      lastRev = msg.data.rev;
      clearTimeout(debounce);
      debounce = setTimeout(reload, 250);
    }
  }
  function onState(s) {
    liveOn = s === 'live';
    poll(!liveOn); // поток открыт — опрос не нужен; оборвался или выключен — опрос, пока есть задачи в работе
  }
  document.addEventListener('visibilitychange', function () { if (!document.hidden && !liveOn) { reload(); } });
  if (cfg.topic && window.Live) {
    Live.connect({ticketUrl: cfg.ticketUrl, topics: [cfg.topic], onUpdate: onUpdate, onState: onState});
  }
  poll(true); // до первого события потока — как раньше
JS . "\n})(" . $cfg . ');');
