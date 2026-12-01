// Настройки пациента: сохранение уведомлений и контактов без перезагрузки.
// Подключается из settings/index.php через ViewScript::js().
(function () {
  var pt = (function (d) { return function (k, p) { var s = d[k] !== undefined ? d[k] : k; if (p) { for (var n in p) { s = s.split('{' + n + '}').join(p[n]); } } return s; }; })(((window.pageConfig || {})['settings'] || {}).i18n || {});
  var card = document.getElementById('notify-card');
  if (card) {
    card.addEventListener('change', function (e) {
      var cb = e.target.closest('.js-notify'); if (!cb) { return; }
      var csrf = document.querySelector('meta[name="csrf-token"]'), param = document.querySelector('meta[name="csrf-param"]');
      var state = card.querySelector('.js-notify-state'), boxes = card.querySelectorAll('.js-notify'), fd = new URLSearchParams();
      fd.set(param.content, csrf.content);
      boxes.forEach(function (b) { if (b.checked) { fd.set(b.dataset.key, '1'); } b.disabled = true; });
      state.textContent = '';
      fetch(card.dataset.url, {method: 'POST', credentials: 'same-origin', headers: {'X-CSRF-Token': csrf.content, 'X-Requested-With': 'XMLHttpRequest'}, body: fd})
        .then(function (r) { return r.json(); })
        .then(function (d) { if (!d.ok) { throw new Error('x'); } state.textContent = pt('Сохранено.'); })
        .catch(function () { cb.checked = !cb.checked; state.textContent = pt('Не удалось сохранить. Попробуйте ещё раз.'); })
        .then(function () { boxes.forEach(function (b) { b.disabled = false; }); });
    });
    card.addEventListener('click', function (e) {
      var btn = e.target.closest('.js-contact-save'); if (!btn) { return; }
      var csrf = document.querySelector('meta[name="csrf-token"]'), param = document.querySelector('meta[name="csrf-param"]');
      var state = card.querySelector('.js-notify-state'), fd = new URLSearchParams();
      fd.set(param.content, csrf.content);
      card.querySelectorAll('.js-contact').forEach(function (i) { fd.set(i.dataset.key, i.value); });
      btn.disabled = true; state.textContent = '';
      fetch(card.dataset.contacts, {method: 'POST', credentials: 'same-origin', headers: {'X-CSRF-Token': csrf.content, 'X-Requested-With': 'XMLHttpRequest'}, body: fd})
        .then(function (r) { return r.json(); })
        .then(function (d) {
          if (!d.ok) { state.textContent = d.message || pt('Не удалось сохранить.'); return; }
          card.querySelectorAll('.js-contact').forEach(function (i) { i.value = d[i.dataset.key] || ''; });
          state.textContent = pt('Сохранено.');
        })
        .catch(function () { state.textContent = pt('Не удалось сохранить. Попробуйте ещё раз.'); })
        .then(function () { btn.disabled = false; });
    });
  }
})();
