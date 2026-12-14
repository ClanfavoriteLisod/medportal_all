// Портал, «Мои видео» (patient/video/index): «Смотреть» / «Свернуть» — плеер под рядом записи;
// журнал активности в клинике — «смотрел видео», один раз за открытие страницы на каждое видео.
(function () {
  document.querySelectorAll('.js-vid-toggle').forEach(function (b) {
    b.addEventListener('click', function () {
      var box = document.getElementById(b.getAttribute('aria-controls'));
      if (!box) { return; }
      var v = box.querySelector('video'), open = box.hidden;
      box.hidden = !open;
      b.setAttribute('aria-expanded', open ? 'true' : 'false');
      b.textContent = open ? b.dataset.hide : b.dataset.show;
      if (!v) { return; }
      if (open) { v.play().catch(function () {}); } else { v.pause(); }
    });
  });
  document.querySelectorAll('video[data-played]').forEach(function (v) {
    v.addEventListener('play', function () {
      if (v.dataset.sent) { return; }
      v.dataset.sent = '1';
      var t = document.querySelector('meta[name="csrf-token"]'), p = document.querySelector('meta[name="csrf-param"]'), b = new FormData();
      if (t && p) { b.append(p.getAttribute('content'), t.getAttribute('content')); }
      fetch(v.dataset.played, { method: 'POST', credentials: 'same-origin', body: b }).catch(function () {});
    });
  });
})();
