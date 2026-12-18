// Настройки пациента: сохранение уведомлений, номера для SMS и адресов для писем без перезагрузки.
// Подключается из settings/index.php через ViewScript::js(); cfg.emails — адреса [{email, on, mis}], cfg.emailUrl — изменение одного адреса.
(function () {
  var cfg = (window.pageConfig || {})['settings'] || {};
  var pt = (function (d) { return function (k, p) { var s = d[k] !== undefined ? d[k] : k; if (p) { for (var n in p) { s = s.split('{' + n + '}').join(p[n]); } } return s; }; })(cfg.i18n || {});
  var card = document.getElementById('notify-card');
  if (!card) { return; }
  var state = card.querySelector('.js-notify-state');

  function post(url, data) {
    var csrf = document.querySelector('meta[name="csrf-token"]'), param = document.querySelector('meta[name="csrf-param"]'), fd = new URLSearchParams();
    fd.set(param.content, csrf.content);
    for (var k in data) { fd.set(k, data[k]); }
    return fetch(url, {method: 'POST', credentials: 'same-origin', headers: {'X-CSRF-Token': csrf.content, 'X-Requested-With': 'XMLHttpRequest'}, body: fd})
      .then(function (r) { return r.json(); });
  }

  // список адресов: строка — адрес, отметка «из карты клиники», переключатель «присылать письма», «Убрать» (у адресов из карты — нет)
  var list = card.querySelector('.js-email-list');
  function render(emails) {
    cfg.emails = emails; // последний сохранённый список: при сбое сети показывается он
    list.textContent = '';
    list.hidden = !emails.length;
    emails.forEach(function (r, i) {
      var li = document.createElement('li');
      li.className = 'list-group-item d-flex flex-wrap align-items-center gap-2 py-2' + (r.on ? '' : ' text-muted');
      var name = document.createElement('label');
      name.className = 'flex-grow-1 text-break mb-0';
      name.htmlFor = 'em-' + i;
      name.textContent = r.email;
      if (r.mis) {
        var b = document.createElement('span');
        b.className = 'badge rounded-pill text-bg-light border fw-normal ms-2';
        b.textContent = pt('из карты клиники');
        name.appendChild(b);
      }
      var sw = document.createElement('div');
      sw.className = 'form-check form-switch mb-0';
      sw.title = pt('Присылать письма на этот адрес');
      var cb = document.createElement('input');
      cb.type = 'checkbox'; cb.className = 'form-check-input js-email-on'; cb.setAttribute('role', 'switch'); cb.id = 'em-' + i; cb.checked = r.on; cb.dataset.email = r.email;
      var lab = document.createElement('label');
      lab.className = 'form-check-label small'; lab.htmlFor = 'em-' + i; lab.textContent = r.on ? pt('присылать') : pt('выключен');
      sw.appendChild(cb); sw.appendChild(lab);
      li.appendChild(name); li.appendChild(sw);
      if (!r.mis) {
        var rm = document.createElement('button');
        rm.type = 'button'; rm.className = 'btn btn-sm btn-outline-danger py-0 js-email-remove'; rm.dataset.email = r.email; rm.textContent = pt('Убрать');
        li.appendChild(rm);
      }
      list.appendChild(li);
    });
  }
  render(cfg.emails || []);

  function emailOp(op, email, done) {
    var ctl = card.querySelectorAll('.js-email-on, .js-email-remove, .js-email-add-btn');
    ctl.forEach(function (c) { c.disabled = true; });
    state.textContent = '';
    post(cfg.emailUrl, {op: op, email: email})
      .then(function (d) {
        if (d.emails) { render(d.emails); }
        if (!d.ok) { state.textContent = d.message || pt('Не удалось сохранить.'); return; }
        state.textContent = pt('Сохранено.');
        if (done) { done(); }
      })
      .catch(function () { render(cfg.emails || []); state.textContent = pt('Не удалось сохранить. Попробуйте ещё раз.'); })
      .then(function () { card.querySelectorAll('.js-email-on, .js-email-remove, .js-email-add-btn').forEach(function (c) { c.disabled = false; }); });
  }
  card.addEventListener('change', function (e) {
    var sw = e.target.closest('.js-email-on');
    if (sw) { emailOp(sw.checked ? 'on' : 'off', sw.dataset.email); return; }
    var cb = e.target.closest('.js-notify'); if (!cb) { return; }
    var boxes = card.querySelectorAll('.js-notify'), data = {};
    boxes.forEach(function (b) { if (b.checked) { data[b.dataset.key] = '1'; } b.disabled = true; });
    state.textContent = '';
    post(card.dataset.url, data)
      .then(function (d) { if (!d.ok) { throw new Error('x'); } state.textContent = pt('Сохранено.'); })
      .catch(function () { cb.checked = !cb.checked; state.textContent = pt('Не удалось сохранить. Попробуйте ещё раз.'); })
      .then(function () { boxes.forEach(function (b) { b.disabled = false; }); });
  });

  var addInput = card.querySelector('.js-email-add');
  function add() {
    var v = addInput.value.trim();
    if (!v) { addInput.focus(); return; }
    emailOp('add', v, function () { addInput.value = ''; });
  }
  addInput.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); add(); } });

  card.addEventListener('click', function (e) {
    if (e.target.closest('.js-email-add-btn')) { add(); return; }
    var rm = e.target.closest('.js-email-remove');
    if (rm) {
      if (window.confirm(pt('Убрать адрес {email}?', {email: rm.dataset.email}))) { emailOp('remove', rm.dataset.email); }
      return;
    }
    var btn = e.target.closest('.js-contact-save'); if (!btn) { return; }
    var phone = card.querySelector('.js-contact[data-key="phone"]');
    btn.disabled = true; state.textContent = '';
    post(card.dataset.contacts, {phone: window.phoneUa ? window.phoneUa.full(phone) : phone.value}) // «+380» стоит перед полем (phone-input.js)
      .then(function (d) {
        if (!d.ok) { state.textContent = d.message || pt('Не удалось сохранить.'); return; }
        phone.value = window.phoneUa ? window.phoneUa.local(d.phone || '') : (d.phone || '');
        state.textContent = pt('Сохранено.');
      })
      .catch(function () { state.textContent = pt('Не удалось сохранить. Попробуйте ещё раз.'); })
      .then(function () { btn.disabled = false; });
  });
})();
