// Самообновление списка на странице (например, «Мои выгрузки»): строки [data-pv-block="<topic>-<id>"] внутри #<id>.
// Живые обновления (live.js, тема <topic>:<id>): проценты — сразу в [data-pv-live] строки (steps-render.js); сменилось состояние — список перечитывается.
// Потока нет (выключен, оборвался) — опрос: часто, пока что-то в работе (data-pv-live), иначе редко. Вкладка скрыта — ждём.
(function (cfg) {
  'use strict';
  var box = document.getElementById(cfg.id);
  if (!box) { return; }
  var live = null, liveOn = false, timer = null, rev = {}, run = {};
  function topics() {
    var p = cfg.topic + '-';
    return Array.prototype.map.call(box.querySelectorAll('[data-pv-block^="' + p + '"]'), function (e) { return cfg.topic + ':' + e.getAttribute('data-pv-block').slice(p.length); });
  }
  function next() {
    clearTimeout(timer);
    timer = setTimeout(tick, liveOn ? 300000 : (box.querySelector('[data-pv-live]') ? cfg.fastMs : cfg.slowMs));
  }
  // заменить содержимое, сохранив раскрытые списки (<details>): иначе после обновления они сворачиваются и страница прыгает
  function setKeepOpen(el, html) {
    var d = el.querySelectorAll('details'), open = [], keys = {}, i, k, y = window.scrollY;
    for (i = 0; i < d.length; i++) { open.push(d[i].open); k = d[i].getAttribute('data-keep'); if (k) { keys[k] = d[i].open; } }
    el.innerHTML = html;
    d = el.querySelectorAll('details');
    for (i = 0; i < d.length; i++) { k = d[i].getAttribute('data-keep'); if (k && k in keys) { d[i].open = keys[k]; } else if (!k && i < open.length) { d[i].open = open[i]; } }
    window.scrollTo(window.scrollX, y);
  }
  function tick() {
    if (document.hidden) { clearTimeout(timer); timer = setTimeout(tick, 5000); return; }
    fetch(location.href, {credentials: 'same-origin', cache: 'no-store', headers: {'X-Requested-With': 'XMLHttpRequest'}}).then(function (r) {
      if (r.redirected || !r.ok) { throw new Error('http'); }
      return r.text();
    }).then(function (html) {
      var n = new DOMParser().parseFromString(html, 'text/html').getElementById(cfg.id);
      if (n && n.innerHTML !== box.innerHTML) { setKeepOpen(box, n.innerHTML); }
      if (live) { live.setTopics(topics()); }
      next();
    }).catch(function () { clearTimeout(timer); timer = setTimeout(tick, cfg.slowMs); });
  }
  function onUpdate(msg) {
    var d = msg.data;
    if (!d || !d.pipeline || !window.PvSteps) { return; }
    var row = box.querySelector('[data-pv-block="' + d.block + '"]'), el = row && row.querySelector('[data-pv-live]');
    var was = run[d.block], now = window.PvSteps.running(d.pipeline.state), prev = rev[d.block];
    run[d.block] = now; rev[d.block] = d.rev;
    if ((prev !== undefined && prev !== d.rev) || (was === true && !now) || (now && row && !el)) { tick(); return; }
    if (el && now) {
      var h = window.PvSteps.html(d.pipeline);
      if (el.innerHTML !== h) { el.innerHTML = h; }
    }
  }
  // вернулись на вкладку — сразу перечитать список: пока вкладка была скрыта, браузер мог придержать поток и таймеры
  document.addEventListener('visibilitychange', function () { if (!document.hidden) { tick(); } });
  if (cfg.liveUrl && cfg.topic && window.Live && topics().length) {
    live = window.Live.connect({ticketUrl: cfg.liveUrl, topics: topics(), onUpdate: onUpdate, onState: function (s) { liveOn = s === 'live'; next(); }});
  }
  next();
})((window.pageConfig || {})['list-refresh'] || {});
