// Самообновление списка на странице (например, «Мои выгрузки»): блок #<id> подменяется свежим с сервера.
// Пока в нём идёт обработка (data-pv-live) — часто (fastMs), иначе редко (slowMs). Вкладка скрыта — ждём.
(function (cfg) {
  'use strict';
  var box = document.getElementById(cfg.id);
  if (!box) { return; }
  function next() { setTimeout(tick, box.querySelector('[data-pv-live]') ? cfg.fastMs : cfg.slowMs); }
  function tick() {
    if (document.hidden) { setTimeout(tick, 5000); return; }
    fetch(location.href, {credentials: 'same-origin', cache: 'no-store', headers: {'X-Requested-With': 'XMLHttpRequest'}}).then(function (r) {
      if (r.redirected || !r.ok) { throw new Error('http'); }
      return r.text();
    }).then(function (html) {
      var n = new DOMParser().parseFromString(html, 'text/html').getElementById(cfg.id);
      if (n && n.innerHTML !== box.innerHTML) { box.innerHTML = n.innerHTML; }
      next();
    }).catch(function () { setTimeout(tick, cfg.slowMs); });
  }
  next();
})((window.pageConfig || {})['list-refresh'] || {});
