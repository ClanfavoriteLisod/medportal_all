// Адреса для писем в карточке (вкладка «Кабинет на портале»): переключатель «Присылать письма» и «Убрать» сохраняются сразу
// (POST cabinet/email-set), без кнопки «Сохранить»; ответ — всплывающим сообщением. Подключается из patient/_portal-contacts.php через ViewScript::js().
// Параметры: yes / no — подписи «да» / «нет», url — адрес cabinet/email-set.
(function () {
  var cfg = (window.pageConfig || {})['email-switch'] || {};
  function toast(ok, text) {
    if (!text) { return; }
    var box = document.querySelector('.ma-toasts');
    if (!box) { box = document.createElement('div'); box.className = 'ma-toasts'; box.setAttribute('aria-live', 'polite'); document.body.appendChild(box); }
    var a = document.createElement('div'), close = document.createElement('button');
    a.className = 'alert alert-dismissible ' + (ok ? 'alert-success' : 'alert-danger');
    a.textContent = text;
    close.type = 'button'; close.className = 'btn-close'; close.addEventListener('click', function () { a.remove(); });
    a.appendChild(close); box.appendChild(a);
    setTimeout(function () { a.remove(); }, ok ? 5000 : 9000);
  }
  function post(data) {
    var csrf = document.querySelector('meta[name="csrf-token"]'), body = new FormData();
    for (var k in data) { body.append(k, data[k]); }
    if (csrf) { body.append(document.querySelector('meta[name="csrf-param"]').getAttribute('content'), csrf.getAttribute('content')); }
    return fetch(cfg.url, { method: 'POST', credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' }, body: body })
      .then(function (r) { return r.json(); })
      .catch(function () { return { ok: false, message: 'Error' }; });
  }
  function paint(box) {
    var td = box.closest('td'), tr = box.closest('tr'), note = td && td.querySelector('[data-em-state]');
    if (note) {
      note.textContent = box.checked ? (cfg.yes || 'да') : (cfg.no || 'нет');
      note.classList.toggle('text-success', box.checked);
      note.classList.toggle('text-muted', !box.checked);
    }
    if (tr) { tr.classList.toggle('text-muted', !box.checked); }
  }
  document.addEventListener('change', function (e) {
    var box = e.target;
    if (!(box instanceof HTMLInputElement) || box.name !== 'emails_on[]') { return; }
    paint(box);
    if (!cfg.url) { return; }
    box.disabled = true;
    post({ email: box.value, on: box.checked ? 1 : 0 }).then(function (d) {
      box.disabled = false;
      if (!d.ok) { box.checked = !box.checked; paint(box); }
      toast(d.ok, d.message);
    });
  });
  document.addEventListener('click', function (e) {
    var btn = e.target.closest ? e.target.closest('[data-em-remove]') : null;
    if (!btn || !cfg.url) { return; }
    e.preventDefault();
    if (!window.confirm(btn.getAttribute('data-em-remove'))) { return; }
    btn.disabled = true;
    post({ email: btn.value, remove: 1 }).then(function (d) {
      toast(d.ok, d.message);
      if (d.ok) { var tr = btn.closest('tr'); if (tr) { tr.remove(); } } else { btn.disabled = false; }
    });
  });
})();
