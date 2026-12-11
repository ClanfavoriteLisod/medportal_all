// Окно «Печать и отправка» в карточке пациента (модуль handout): страница документа сервера открывается во фрейме модального окна, а не в новой вкладке;
// печать, язык и приложения — кнопками самой страницы. Кнопки — `a[data-handout]` (Handout::button) и прежние `a[data-booklet]` (буклет исследования):
// data-mail — адрес отправки, data-title / data-to-patient / data-to-me / data-hint — подписи окна (нет — подписи буклета).
// «Отправить на почту мне / пациенту»: панель под документом — формат (письмо, + PDF, + JPG) и, для пациента, кому (все отмеченные, один адрес,
// другой адрес с «сохранить в карточке»). Язык — выбранный на странице. Приложения (инструкция) — отдельные галочки панели отправки (отмечены по
// настройке «автоматически вкладывать в письмо»; список — из страницы документа, #ho-mail-attach), не связаны с галочкой печати на странице.
(function () {
  var cfg = (window.pageConfig || {}).handout || {};
  var tx = cfg.i18n || {};
  function mt(k) { return Object.prototype.hasOwnProperty.call(tx, k) ? tx[k] : k; }
  var box = document.getElementById('handout-modal'), fr = document.getElementById('handout-frame'), sendForm = document.getElementById('handout-send');
  if (!box || !fr) { return; }
  var mailUrl = '', sendToMe = false, texts = {};
  function el(id) { return document.getElementById(id); }
  function setMsg(ok, text) { var m = el('handout-msg'); if (m) { m.className = 'small me-auto ' + (ok ? 'text-success' : 'text-danger'); m.textContent = text || ''; } }

  document.addEventListener('click', function (e) {
    var a = e.target.closest ? e.target.closest('a[data-handout], a[data-booklet]') : null;
    if (!a || !window.bootstrap || e.ctrlKey || e.metaKey || e.shiftKey) { return; }
    e.preventDefault();
    fr.src = a.href + (a.href.indexOf('?') < 0 ? '?' : '&') + 'embed=1';
    mailUrl = a.getAttribute('data-mail') || '';
    texts = {
      title: a.getAttribute('data-title') || mt('Печать буклета'),
      toPatient: a.getAttribute('data-to-patient') || mt('Отправить буклет пациенту'),
      toMe: a.getAttribute('data-to-me') || mt('Отправить буклет на вашу почту'),
      hint: a.getAttribute('data-hint') || mt('В письме — текст буклета и ссылка; PDF или JPG — тот же буклет файлом во вложении.')
    };
    box.querySelector('.modal-title').textContent = texts.title;
    el('handout-hint').textContent = texts.hint;
    ['handout-mail', 'handout-mail-me'].forEach(function (id) { var b = el(id); if (b) { b.classList.toggle('d-none', !mailUrl); } });
    setMsg(true, '');
    closeSend();
    window.bootstrap.Modal.getOrCreateInstance(box).show();
  });

  // галочки приложений панели отправки: список и «отмечено по умолчанию» — из страницы документа во фрейме
  function buildAttach() {
    var holder = el('handout-send-attach'), d = frameDoc(), s = d ? d.getElementById('ho-mail-attach') : null, list = [];
    if (!holder) { return; }
    try { list = s ? JSON.parse(s.textContent) : []; } catch (err) { list = []; }
    holder.textContent = '';
    list.forEach(function (a) {
      var wrap = document.createElement('div'), i = document.createElement('input'), l = document.createElement('label');
      wrap.className = 'form-check form-check-inline mb-0';
      i.className = 'form-check-input'; i.type = 'checkbox'; i.id = 'handout-att-' + a.t; i.setAttribute('data-att', a.t); i.checked = !!a.auto;
      l.className = 'form-check-label'; l.setAttribute('for', i.id); l.textContent = a.label;
      wrap.appendChild(i); wrap.appendChild(l); holder.appendChild(wrap);
    });
    holder.classList.toggle('d-none', list.length === 0);
  }

  function openSend(toMe) {
    if (!sendForm || !mailUrl) { return; }
    buildAttach();
    sendToMe = toMe;
    el('handout-send-title').textContent = toMe ? texts.toMe : texts.toPatient;
    el('handout-send-to').classList.toggle('d-none', toMe);
    el('handout-actions').classList.add('d-none');
    sendForm.classList.remove('d-none');
  }
  function closeSend() {
    if (!sendForm) { return; }
    sendForm.classList.add('d-none');
    el('handout-actions').classList.remove('d-none');
  }
  function frameDoc() { try { return fr.contentDocument; } catch (err) { return null; } }
  function frameLang() {
    var d = frameDoc();
    if (!d || !d.body) { return ''; }
    var sh = d.querySelector('.sheet:not([hidden])');
    return d.body.getAttribute('data-lang') || (sh ? sh.getAttribute('data-lang') || '' : '');
  }
  function frameAttach() {
    var out = [];
    sendForm.querySelectorAll('#handout-send-attach input:checked').forEach(function (i) { out.push(i.getAttribute('data-att')); });
    return out;
  }
  ['handout-mail', 'handout-mail-me'].forEach(function (id) {
    var btn = el(id);
    if (btn) { btn.addEventListener('click', function () { openSend(id === 'handout-mail-me'); }); }
  });
  if (sendForm) {
    el('handout-send-cancel').addEventListener('click', closeSend);
    var sel = sendForm.querySelector('select[name="recipient"]');
    if (sel) { sel.addEventListener('change', function () { sendForm.querySelector('[data-ho-new]').classList.toggle('d-none', sel.value !== 'new'); }); }
    sendForm.addEventListener('submit', function (e) {
      e.preventDefault();
      var go = el('handout-send-go'), csrf = document.querySelector('meta[name="csrf-token"]'), head = {}, body = new FormData(sendForm);
      if (csrf) { head['X-CSRF-Token'] = csrf.getAttribute('content'); }
      if (sendToMe) { body.set('to', 'me'); body.delete('recipient'); body.delete('email'); body.delete('save'); }
      var lang = frameLang();
      if (lang) { body.set('lang', lang); }
      body.set('attach_set', '1'); // выбор приложений сделан в окне (пусто = сотрудник всё снял), а не по умолчанию
      frameAttach().forEach(function (k) { body.append('attach[]', k); });
      go.disabled = true;
      fetch(mailUrl, { method: 'POST', credentials: 'same-origin', headers: head, body: body })
        .then(function (r) { return r.json(); })
        .then(function (d) { setMsg(d.ok, d.message); closeSend(); })
        .catch(function () { setMsg(false, mt('Не удалось отправить письмо.')); closeSend(); })
        .then(function () { go.disabled = false; });
    });
  }
  box.addEventListener('hidden.bs.modal', function () { fr.src = 'about:blank'; closeSend(); });
})();
