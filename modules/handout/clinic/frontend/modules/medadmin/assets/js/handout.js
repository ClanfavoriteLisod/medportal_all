// Окно «Печать и отправка» в карточке пациента (модуль handout): страница документа сервера открывается во фрейме модального окна, а не в новой вкладке;
// печать, язык и приложения — кнопками самой страницы. Кнопки — `a[data-handout]` (Handout::button) и прежние `a[data-booklet]` (буклет исследования):
// data-mail — адрес отправки, data-title / data-to-patient / data-to-me / data-hint — подписи окна (нет — подписи буклета).
// «Отправить на почту мне / пациенту»: панель под документом — формат (письмо, + PDF, + JPG) и, для пациента, кому (все отмеченные, один адрес,
// другой адрес с «сохранить в карточке»). Язык — выбранный на странице, приложения — отмеченные там же (attach[]).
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

  function openSend(toMe) {
    if (!sendForm || !mailUrl) { return; }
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
    var d = frameDoc(), out = [];
    (d ? d.querySelectorAll('.bar .att input:checked') : []).forEach(function (i) { out.push(i.getAttribute('data-att')); });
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
