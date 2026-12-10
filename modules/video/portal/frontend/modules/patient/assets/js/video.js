// Портал, «Мои видео» (patient/video/index): журнал активности в клинике — «смотрел видео», один раз за открытие страницы на каждое видео.
(function () {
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
