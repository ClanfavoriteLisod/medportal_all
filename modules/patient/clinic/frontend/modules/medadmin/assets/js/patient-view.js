// Карточка пациента (мед.админ): вкладки, диалоги, живое обновление блоков без перезагрузки страницы.
// Подключается из patient/view.php через ViewScript::js().
// Параметры страницы (PHP → window.pageConfig[имя файла]):
//   pid — ИД пациента (ключ сохранения вкладки)
//   fastMs — частый опрос, мс (идёт подготовка архива)
//   slowMs — редкий опрос, мс
//   liveUrl — адрес выдачи билета живых обновлений (SSE); пустой — только опрос
//   feedUrl — адрес порций журналов вкладки «Активність» (id, feed, before → {html, more, next})
//   blockUrl — адрес HTML одного блока исследования (замена блока после окончания подготовки)
(function () {
  var cfg = (window.pageConfig || {})['patient-view'] || {};
  var tx = cfg.i18n || {};
  function mt(k, p) { var s = Object.prototype.hasOwnProperty.call(tx, k) ? tx[k] : k; if (p) { for (var n in p) { s = s.split('{' + n + '}').join(p[n]); } } return s; }
  var loc = document.documentElement.lang || 'uk-UA';
  var bookletMailUrl = '';
  // Буклет (исследование или вход в кабинет): страница сервера открывается в модальном окне, а не в новой вкладке; печать и язык — кнопками самой страницы
  document.addEventListener('click', function (e) {
    var a = e.target.closest ? e.target.closest('a[data-booklet]') : null, box = document.getElementById('booklet-modal'), fr = document.getElementById('booklet-frame');
    if (!a || !box || !fr || !window.bootstrap || e.ctrlKey || e.metaKey || e.shiftKey) { return; }
    e.preventDefault();
    fr.src = a.href + (a.href.indexOf('?') < 0 ? '?' : '&') + 'embed=1';
    bookletMailUrl = a.getAttribute('data-mail') || '';
    var msg = document.getElementById('booklet-msg'), head = box.querySelector('.modal-title');
    if (msg) { msg.textContent = ''; }
    if (head) { head.textContent = a.getAttribute('data-title') || mt('Печать буклета'); } // окно общее: буклеты и, напр., «Инструкция для пациента»
    ['booklet-mail', 'booklet-mail-me'].forEach(function (id) { var b = document.getElementById(id); if (b) { b.classList.toggle('d-none', !bookletMailUrl); } });
    window.bootstrap.Modal.getOrCreateInstance(box).show();
  });
  // «Отправить на почту мне / пациенту»: панель под буклетом — формат (письмо, + PDF, + JPG) и, для пациента, кому (все отмеченные,
  // один адрес, другой адрес с «сохранить в карточке»). Язык — тот, что выбран на странице буклета.
  var sendForm = document.getElementById('booklet-send'), sendToMe = false;
  function setMsg(ok, text) { var m = document.getElementById('booklet-msg'); if (m) { m.className = 'small me-auto ' + (ok ? 'text-success' : 'text-danger'); m.textContent = text || ''; } }
  function openSend(toMe) {
    if (!sendForm || !bookletMailUrl) { return; }
    sendToMe = toMe;
    document.getElementById('booklet-send-title').textContent = toMe ? mt('Отправить буклет на вашу почту') : mt('Отправить буклет пациенту');
    document.getElementById('booklet-send-to').classList.toggle('d-none', toMe);
    document.getElementById('booklet-actions').classList.add('d-none');
    sendForm.classList.remove('d-none');
  }
  function closeSend() {
    if (!sendForm) { return; }
    sendForm.classList.add('d-none');
    document.getElementById('booklet-actions').classList.remove('d-none');
  }
  function frameLang() {
    try {
      var d = document.getElementById('booklet-frame').contentDocument, sh = d && d.querySelector('.sheet:not([hidden])');
      return sh ? (sh.getAttribute('data-lang') || '') : '';
    } catch (err) { return ''; }
  }
  // приложения к буклету, отмеченные на его странице (напр. «Приложить инструкцию для пациента»): в письме — файлами
  function frameAttach() {
    try {
      var d = document.getElementById('booklet-frame').contentDocument, out = [];
      (d ? d.querySelectorAll('.bar .att input:checked') : []).forEach(function (i) { out.push(i.getAttribute('data-att')); });
      return out;
    } catch (err) { return []; }
  }
  ['booklet-mail', 'booklet-mail-me'].forEach(function (id) {
    var btn = document.getElementById(id);
    if (btn) { btn.addEventListener('click', function () { openSend(id === 'booklet-mail-me'); }); }
  });
  if (sendForm) {
    document.getElementById('booklet-send-cancel').addEventListener('click', closeSend);
    var sel = sendForm.querySelector('select[name="recipient"]');
    if (sel) { sel.addEventListener('change', function () { sendForm.querySelector('[data-bk-new]').classList.toggle('d-none', sel.value !== 'new'); }); }
    sendForm.addEventListener('submit', function (e) {
      e.preventDefault();
      var go = document.getElementById('booklet-send-go'), csrf = document.querySelector('meta[name="csrf-token"]'), head = {}, body = new FormData(sendForm);
      if (csrf) { head['X-CSRF-Token'] = csrf.getAttribute('content'); }
      if (sendToMe) { body.set('to', 'me'); body.delete('recipient'); body.delete('email'); body.delete('save'); }
      var lang = frameLang();
      if (lang) { body.set('lang', lang); }
      frameAttach().forEach(function (k) { body.append('attach[]', k); });
      go.disabled = true;
      fetch(bookletMailUrl, { method: 'POST', credentials: 'same-origin', headers: head, body: body })
        .then(function (r) { return r.json(); })
        .then(function (d) { setMsg(d.ok, d.message); if (d.ok) { closeSend(); } else { closeSend(); } })
        .catch(function () { setMsg(false, mt('Не удалось отправить письмо.')); closeSend(); })
        .then(function () { go.disabled = false; });
    });
  }
  var bookletBox = document.getElementById('booklet-modal');
  if (bookletBox) { bookletBox.addEventListener('hidden.bs.modal', function () { document.getElementById('booklet-frame').src = 'about:blank'; closeSend(); }); }
  var key = 'pv-tab-' + cfg.pid, panes = document.querySelectorAll('.pv-pane'), links = document.querySelectorAll('[data-pv-tab]');
  function show(name) {
    var found = false;
    panes.forEach(function (p) { var on = p.id === 'pv-' + name; p.classList.toggle('d-none', !on); found = found || on; });
    if (!found) { name = cfg.firstTab || 'studies'; var first = document.getElementById('pv-' + name); if (first) { first.classList.remove('d-none'); } }
    links.forEach(function (l) { l.classList.toggle('active', l.getAttribute('data-pv-tab') === name); });
    try { sessionStorage.setItem(key, name); } catch (e) {}
    return name;
  }
  // история — модальное окно: открыть по кнопке, закрыть по крестику, по клику на фон и по Esc (штатно)
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-pv-dialog]');
    if (b) { var dlg = document.getElementById(b.getAttribute('data-pv-dialog')); if (dlg && dlg.showModal) { dlg.showModal(); } return; }
    if (e.target.closest('[data-pv-close]')) { e.target.closest('dialog').close(); return; }
    if (e.target.tagName === 'DIALOG' && e.target.classList.contains('pv-dialog')) { e.target.close(); }
  });
  // подсветка исследования, на которое ведёт ссылка: прокрутка к нему и мягкая подсветка рамки на пару секунд
  function flash(el) {
    if (!el) { return; }
    if (el.scrollIntoView) { el.scrollIntoView({behavior: 'smooth', block: 'start'}); }
    el.classList.remove('pv-flash'); void el.offsetWidth; el.classList.add('pv-flash');
    setTimeout(function () { el.classList.remove('pv-flash'); }, 2800);
  }
  links.forEach(function (l) { l.addEventListener('click', function (e) { e.preventDefault(); show(l.getAttribute('data-pv-tab')); history.replaceState(null, '', location.pathname + location.search); }); });
  // ссылки внутри карточки на блоки других вкладок («прикреплён к исследованию» → вкладка «Исследования»)
  document.addEventListener('click', function (e) {
    var a = e.target.closest('a[href^="#study-"], a[href="#documents"]');
    if (a) {
      show(a.getAttribute('href') === '#documents' ? 'docs' : 'studies');
      if (a.getAttribute('href').indexOf('#study-') === 0) { setTimeout(function () { flash(document.getElementById(a.getAttribute('href').slice(1))); }, 30); }
    }
  });
  var q = new URLSearchParams(location.search).get('tab'), start = q || null;
  if (!start && location.hash) {
    var el = document.getElementById(decodeURIComponent(location.hash.slice(1))); // не querySelector: в UID исследования есть точки
    var pane = el && el.closest('.pv-pane');
    start = pane ? pane.id.replace('pv-', '') : null;
  }
  // вернулись на эту же карточку (действие с редиректом, фильтр, F5) — остаёмся на прежней вкладке и на прежнем месте страницы;
  // пришли с другой страницы (список пациентов и т. п.) — открываем «Основное»
  var again = false;
  try {
    var nav = performance.getEntriesByType && performance.getEntriesByType('navigation')[0];
    again = (nav && nav.type === 'reload') || (Date.now() - parseInt(sessionStorage.getItem(key + '-ret') || '0', 10)) < 120000; // метка свежая (отменённое подтверждение не считается)
    sessionStorage.removeItem(key + '-ret');
  } catch (e) {}
  if (!start && again) { try { start = sessionStorage.getItem(key); } catch (e) {} }
  show(start || cfg.firstTab || 'studies');
  if (again && !location.hash) {
    try { var sy = parseInt(sessionStorage.getItem(key + '-y') || '0', 10); if (sy > 0) { window.scrollTo(0, sy); } } catch (e) {}
  }
  // любая отправка формы с этой страницы (загрузка, прикрепление, решение…) помечает следующий заход как «возврат после действия»
  // (кнопки с data-confirm отправляют форму через jQuery: событие submit до обычных слушателей не доходит, поэтому ловим ещё и клик по кнопке отправки)
  function markReturn() { try { sessionStorage.setItem(key + '-ret', String(Date.now())); sessionStorage.setItem(key + '-y', String(window.scrollY)); } catch (e) {} }
  document.addEventListener('submit', markReturn, true);
  document.addEventListener('click', function (e) { var b = e.target.closest('button[type=submit], input[type=submit], button:not([type])'); if (b && b.form) { markReturn(); } }, true);
  window.addEventListener('pagehide', function () { try { sessionStorage.setItem(key + '-y', String(window.scrollY)); } catch (e) {} });

  // Живое обновление статусов: страница сама перечитывается и подменяет только изменившиеся блоки (вкладки, счётчики на них), не трогая
  // то, что сотрудник сейчас вводит или что у него раскрыто. Пока вкладка браузера скрыта — не опрашиваем; если долго без изменений, реже.
  // Обновляются только отмеченные блоки (data-pv-block: карточка исследования, документ, таблицы загрузок/отправок, журнал активности) и только если сотрудник с ними сейчас
  // не работает: нет выделенного текста, фокуса в поле, введённых данных, открытого окна. Остальное на странице (формы, пароли, ссылки, данные пациента) не подменяется никогда.
  var stamp = document.getElementById('pv-live'), idle = 0, timer = null, stopped = false;
  function selected(el) {
    var sel = window.getSelection ? window.getSelection() : null;
    if (!sel || sel.isCollapsed || !sel.rangeCount) { return false; }
    return el.contains(sel.anchorNode) || el.contains(sel.focusNode) || sel.getRangeAt(0).intersectsNode(el);
  }
  function busy(el) { return selected(el) || !!el.querySelector('dialog[open]') || dirty(el) || scrolledFeed(el); }
  // журнал прокручен или дозагружен — подмена блока сбросила бы место, где читает сотрудник
  function scrolledFeed(el) { var f = el.querySelector('[data-pv-feed]'); return !!f && (f.scrollTop > 0 || f.getAttribute('data-extra') === '1'); }
  function dirty(el) {
    var f = document.activeElement;
    if (f && el.contains(f) && !f.closest('[data-pv-keep]') && /^(INPUT|TEXTAREA|SELECT)$/.test(f.tagName)) { return true; }
    var fields = el.querySelectorAll('input, textarea, select');
    for (var i = 0; i < fields.length; i++) {
      var x = fields[i];
      if (x.closest('[data-pv-keep]')) { continue; }
      if (x.type === 'hidden' || x.type === 'submit' || x.type === 'button') { continue; }
      if (x.tagName === 'SELECT') {
        // у списка без атрибута selected выбран первый пункт, хотя defaultSelected у него false: сравниваем индекс выбранного с исходным
        var def = 0;
        for (var j = 0; j < x.options.length; j++) { if (x.options[j].defaultSelected) { def = j; break; } }
        if (!x.multiple && x.selectedIndex !== def) { return true; }
        if (x.multiple) { for (var m = 0; m < x.options.length; m++) { if (x.options[m].selected !== x.options[m].defaultSelected) { return true; } } }
      } else if (x.type === 'checkbox' || x.type === 'radio') {
        if (x.checked !== x.defaultChecked) { return true; }
      } else if (x.type !== 'file' && x.value !== x.defaultValue) { return true; }
      else if (x.type === 'file' && x.files && x.files.length) { return true; }
    }
    return false;
  }
  // фильтр списка исследований (дата исследования, дата добавления в PACS, модальность): на странице, без запроса к серверу
  var flt = { sf: '', st: '', af: '', at: '', mod: '' };
  function fltApply() {
    var bar = document.querySelector('[data-pv-flt]'), cards = document.querySelectorAll('#pv-studies .pv-study'), shown = 0, i;
    if (!bar) { return; }
    bar.querySelectorAll('[data-f]').forEach(function (x) { if (x.value !== flt[x.getAttribute('data-f')]) { x.value = flt[x.getAttribute('data-f')]; } });
    for (i = 0; i < cards.length; i++) {
      var c = cards[i], d = c.getAttribute('data-sd') || '', a = c.getAttribute('data-ad') || '', m = c.getAttribute('data-mod') || '';
      var ok = (!flt.sf || (d && d >= flt.sf)) && (!flt.st || (d && d <= flt.st)) && (!flt.af || (a && a >= flt.af)) && (!flt.at || (a && a <= flt.at)) && (!flt.mod || m.indexOf('|' + flt.mod + '|') >= 0);
      c.classList.toggle('d-none', !ok);
      if (ok) { shown++; }
    }
    var on = !!(flt.sf || flt.st || flt.af || flt.at || flt.mod), cnt = bar.querySelector('[data-flt-count]'), rs = bar.querySelector('[data-flt-reset]');
    if (cnt) { cnt.textContent = (bar.getAttribute('data-tpl') || '').replace('{n}', shown).replace('{total}', cards.length); }
    if (rs) { rs.classList.toggle('d-none', !on); }
  }
  document.addEventListener('input', function (e) { var x = e.target.closest && e.target.closest('[data-pv-flt] [data-f]'); if (x) { flt[x.getAttribute('data-f')] = x.value; fltApply(); } });
  document.addEventListener('change', function (e) { var x = e.target.closest && e.target.closest('[data-pv-flt] [data-f]'); if (x) { flt[x.getAttribute('data-f')] = x.value; fltApply(); } });
  document.addEventListener('click', function (e) { if (e.target.closest('[data-flt-reset]')) { flt = { sf: '', st: '', af: '', at: '', mod: '' }; fltApply(); } });
  function swap(oldEl, newEl) {
    var open = [], i, d = oldEl.querySelectorAll('details');
    for (i = 0; i < d.length; i++) { open.push(d[i].open); }
    var y = window.scrollY;
    oldEl.innerHTML = newEl.innerHTML;
    if (window.pvQr) { window.pvQr(oldEl); }
    d = oldEl.querySelectorAll('details');
    for (i = 0; i < d.length && i < open.length; i++) { d[i].open = open[i]; }
    window.scrollTo(window.scrollX, y);
    fltApply();
  }
  function keys(root) {
    return Array.prototype.map.call(root.querySelectorAll('[data-pv-block]'), function (e) { return e.getAttribute('data-pv-block'); }).join('|');
  }
  var deferred = false, deferTries = 0;
  function refresh(doc) {
    var changed = false;
    deferred = false;
    document.querySelectorAll('.pv-pane').forEach(function (pane) {
      var np = doc.getElementById(pane.id);
      if (!np) { return; }
      if (keys(pane) !== keys(np)) { // появился или исчез документ / исследование: подменяем вкладку целиком, но только если сотрудник с ней не работает
        if (pane.innerHTML !== np.innerHTML && pane.querySelector('[data-pv-block]') !== null) { if (!busy(pane)) { swap(pane, np); changed = true; } else { deferred = true; } }
        return;
      }
      pane.querySelectorAll('[data-pv-block]').forEach(function (o) {
        var n = np.querySelector('[data-pv-block="' + o.getAttribute('data-pv-block') + '"]'); // в ключах только UID и числа: кавычек нет
        if (!n || o.innerHTML === n.innerHTML || busy(o)) { return; }
        swap(o, n);
        changed = true;
      });
    });
    ['pv-header'].forEach(function (id) { // шапка: меняется при регистрации кабинета, решениях
      var o = document.getElementById(id), n = doc.getElementById(id);
      if (o && n && o.innerHTML !== n.innerHTML && !busy(o)) { o.innerHTML = n.innerHTML; changed = true; }
    });
    var nn = doc.getElementById('pv-notice'), no = document.getElementById('pv-notice');
    if (nn && no && nn.innerHTML !== no.innerHTML) { no.innerHTML = nn.innerHTML; changed = true; }
    links.forEach(function (l) {
      var n = doc.querySelector('[data-pv-tab="' + l.getAttribute('data-pv-tab') + '"]');
      if (n && n.innerHTML !== l.innerHTML) { l.innerHTML = n.innerHTML; changed = true; }
    });
    return changed;
  }
  function tick() {
    clearTimeout(timer);
    if (stopped) { return; }
    if (document.hidden) { timer = setTimeout(tick, 5000); return; }
    fetch(location.href, {credentials: 'same-origin', cache: 'no-store', headers: {'X-Requested-With': 'XMLHttpRequest'}}).then(function (r) {
      if (r.redirected || !r.ok) { throw new Error('auth'); }
      return r.text();
    }).then(function (html) {
      var doc0 = new DOMParser().parseFromString(html, 'text/html'), changed = refresh(doc0);
      idle = (changed || doc0.querySelector('[data-pv-live]')) ? 0 : idle + 1; // пока идёт подготовка — опрашиваем часто
      if (stamp) { stamp.textContent = (liveOn ? mt('● онлайн · ') : '') + mt('обновлено') + ' ' + new Date().toLocaleTimeString(loc); }
      timer = setTimeout(tick, liveOn ? Math.max(cfg.slowMs, 120000) : ((idle < 6 || doc0.querySelector('[data-pv-live]')) ? cfg.fastMs : cfg.slowMs)); // поток событий открыт — страница лишь изредка сверяется сама
      syncLive();
      if (deferred && deferTries < 12) { deferTries++; setTimeout(soon, 5000); } else if (!deferred) { deferTries = 0; } // вкладку «Документы» не заменили, пока сотрудник заполняет форму: повторяем
    }).catch(function () {
      stopped = true;
      if (stamp) { stamp.textContent = mt('автообновление остановлено — обновите страницу'); }
    });
  }
  // галочки SMS / email: зберігаються у фоні, страница не перезагружается
  document.addEventListener('change', function (e) {
    var cb = e.target, form = cb.closest ? cb.closest('form[data-pv-toggle]') : null;
    if (!form || cb.type !== 'checkbox') { return; }
    var state = form.querySelector('[data-pv-toggle-state]');
    var show = function (text, ok) { if (state) { state.textContent = text; state.className = 'small ms-2 ' + (ok ? 'text-success' : 'text-danger'); } };
    var data = new FormData(form); // собираем ДО блокировки: заблокированное поле в форму не попадает, и сервер видел бы галочку снятой
    cb.disabled = true;
    fetch(form.action, {method: 'POST', credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}, body: data})
      .then(function (r) { if (!r.ok) { throw new Error('http'); } return r.json(); })
      .then(function (d) {
        if (!d || !d.ok) { throw new Error('fail'); }
        cb.checked = !!d.enabled;
        cb.defaultChecked = cb.checked; // иначе автообновление страницы посчитает поле «изменённым» и перестанет его обновлять
        show(d.message || 'Збережено.', true);
      })
      .catch(function () { cb.checked = !cb.checked; show(mt('Не удалось сохранить. Обновите страницу и повторите.'), false); })
      .then(function () { cb.disabled = false; });
  });


  // Живые обновления (SSE): ход подготовки исследования приходит событием и рисуется на месте; смена состояния (готово, ошибка, архив) — повод
  // перечитать страницу сразу. Пока поток открыт, обычный опрос идёт редко; оборвался — страница снова опрашивает как раньше.
  var live = null, liveOn = false, seen = {}, soonTimer = null;
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;'}[c]; }); }
  function pipeHtml(p) {
    var bs = p.state, h = '', act = bs === 'active' || bs === 'wait';
    if (act) {
      h += '<div class="pv-barcap"><span>Загалом</span><span>' + p.percent + '%</span></div>' +
        '<div class="progress pv-bar mb-2" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' + p.percent + '"><div class="progress-bar progress-bar-striped ' +
        (bs === 'active' ? 'bg-primary progress-bar-animated' : 'bg-info') + '" style="width: ' + Math.max(p.percent, 2) + '%"></div></div>';
    }
    h += '<ol class="pv-steps list-unstyled mb-1">';
    p.steps.forEach(function (st, i) {
      var cur = st.state === 'active' && p.current ? p.current : null, note = '';
      if (cur) { note = (cur.count ? cur.count + ' · ' : '') + (cur.percent !== null ? cur.percent + '%' : mt('идёт')); }
      else if (st.state === 'done') { note = st.note || mt('готово'); } else if (st.state === 'error') { note = st.note || mt('ошибка'); } else if (st.state === 'wait') { note = st.note || mt('ожидает'); }
      h += '<li class="pv-step pv-step-' + esc(st.state) + '"><span class="pv-mark">' + (st.state === 'done' ? '✓' : st.state === 'error' ? '✗' : (i + 1)) + '</span><div class="pv-step-body"><div class="pv-step-line">' +
        '<span class="pv-step-name">' + esc(cur ? cur.name : st.name) + '</span><span class="pv-step-note">' + esc(note) + '</span></div>';
      if (cur) {
        h += '<div class="progress pv-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100"><div class="progress-bar bg-success progress-bar-striped progress-bar-animated" style="width: ' +
          (cur.percent !== null ? Math.max(cur.percent, 2) : 100) + '%"></div></div>';
      }
      h += '</div></li>';
    });
    h += '</ol>';
    if (bs === 'wait') { h += '<div class="small mt-1 text-muted">' + esc(p.waiting || p.overall) + '</div>'; }
    return h;
  }
  // Журналы вкладки «Активність»: прокручиваемые блоки, следующие порции подгружаются, когда прокрутка доходит до конца (или по кнопке).
  function feedMore(box) {
    if (!cfg.feedUrl || box.getAttribute('data-loading') === '1' || box.getAttribute('data-more') !== '1') { return; }
    box.setAttribute('data-loading', '1');
    var btn = box.querySelector('[data-pv-feed-more]');
    if (btn) { btn.disabled = true; btn.textContent = 'Завантаження…'; }
    fetch(cfg.feedUrl + '?id=' + encodeURIComponent(cfg.pid) + '&feed=' + encodeURIComponent(box.getAttribute('data-pv-feed')) + '&before=' + encodeURIComponent(box.getAttribute('data-next')), {credentials: 'same-origin', cache: 'no-store', headers: {'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json'}})
      .then(function (r) { if (!r.ok) { throw new Error('feed'); } return r.json(); })
      .then(function (d) {
        box.querySelector('tbody').insertAdjacentHTML('beforeend', d.html);
        box.setAttribute('data-more', d.more ? '1' : '0');
        box.setAttribute('data-next', String(d.next || 0));
        box.setAttribute('data-extra', '1');
        var m = box.querySelector('.pv-feed-more');
        if (m) { m.classList.toggle('d-none', !d.more); }
      })
      .catch(function () { /* порция не пришла — кнопка остаётся, можно нажать ещё раз */ })
      .then(function () {
        box.removeAttribute('data-loading');
        if (btn) { btn.disabled = false; btn.textContent = 'Показати ще'; }
      });
  }
  document.addEventListener('scroll', function (e) {
    var box = e.target;
    if (box && box.getAttribute && box.hasAttribute('data-pv-feed') && box.scrollTop + box.clientHeight >= box.scrollHeight - 80) { feedMore(box); }
  }, true);
  document.addEventListener('click', function (e) {
    var b = e.target.closest ? e.target.closest('[data-pv-feed-more]') : null;
    if (b) { feedMore(b.closest('[data-pv-feed]')); }
  });

  // Подготовка закончилась или сменила состояние: заменяем только блок этого исследования (запрос одного блока, а не всей страницы).
  // Сотрудник сейчас работает с блоком (выделил текст, ввёл данные, открыл окно) — повторяем через пару секунд, а после нескольких попыток — обычное обновление.
  var blockBusy = {}, blockAt = {}, blockLater = {};
  // не чаще раза в 5 с на исследование: события, пришедшие чаще, сводятся к одной замене в конце паузы
  function refreshBlockSoon(uid) {
    var wait = 5000 - (Date.now() - (blockAt[uid] || 0));
    if (wait <= 0) { refreshBlock(uid, 0); return; }
    if (!blockLater[uid]) { blockLater[uid] = setTimeout(function () { blockLater[uid] = null; refreshBlock(uid, 0); }, wait); }
  }
  function refreshBlock(uid, attempt) {
    if (!attempt) { blockAt[uid] = Date.now(); }
    var block = document.getElementById('study-' + uid);
    if (!block || !cfg.blockUrl || blockBusy[uid] && !attempt) { return; }
    blockBusy[uid] = true;
    fetch(cfg.blockUrl + '?id=' + encodeURIComponent(cfg.pid) + '&uid=' + encodeURIComponent(uid), {credentials: 'same-origin', cache: 'no-store', headers: {'X-Requested-With': 'XMLHttpRequest'}})
      .then(function (r) { if (!r.ok || r.redirected) { throw new Error('block'); } return r.text(); })
      .then(function (html) {
        var holder = document.createElement('div'), cur = document.getElementById('study-' + uid);
        holder.innerHTML = html;
        var fresh = holder.firstElementChild;
        if (!cur || !fresh) { throw new Error('block'); }
        if (busy(cur)) {
          blockBusy[uid] = false;
          if ((attempt || 0) < 5) { setTimeout(function () { refreshBlock(uid, (attempt || 0) + 1); }, 2000); } else { soon(); }
          return;
        }
        swap(cur, fresh);
        blockBusy[uid] = false;
        if (stamp) { stamp.textContent = (liveOn ? mt('● онлайн · ') : '') + mt('обновлено') + ' ' + new Date().toLocaleTimeString(loc); }
      })
      .catch(function () { blockBusy[uid] = false; soon(); }); // не вышло получить блок — обновляем страницу целиком, как раньше
  }
  function soon() { clearTimeout(soonTimer); soonTimer = setTimeout(function () { idle = 0; tick(); }, 300); }
  var tried = {};
  var docsRev = null, patientRev = null, studyRev = {};
  function onLive(msg) {
    var d = msg.data;
    if (msg.topic && msg.topic.indexOf('patient:') === 0) { // карточка пациента изменилась (кабинет, согласие, решение по исследованию, журнал): перечитываем страницу
      if (d && d.rev !== patientRev) { var firstP = patientRev === null; patientRev = d.rev; if (!firstP) { deferTries = 0; soon(); } }
      return;
    }
    if (msg.topic && msg.topic.indexOf('docs:') === 0) { // список документов изменился (добавлен, заменён, опубликован, открыт пациентом…): перечитываем страницу
      if (d && d.rev !== docsRev) { var first = docsRev === null; docsRev = d.rev; if (!first) { deferTries = 0; soon(); } }
      return;
    }
    if (!d || !d.pipeline) { return; }
    var uid = d.study_iuid;
    if (d.rev !== undefined) { // изменилось решение, архив или журнал исследования: блок (решение, действия) перерисовывается целиком
      var prevRev = studyRev[uid]; studyRev[uid] = d.rev;
      if (prevRev !== undefined && prevRev !== d.rev) { refreshBlockSoon(uid); }
    }
    var sig = d.pipeline.state, running = function (v) { return v === 'active' || v === 'wait'; };
    var changedState = seen[uid] !== undefined && running(seen[uid]) && !running(sig); // подготовка закончилась (готово / ошибка / остановлена): только тогда меняем блок целиком
    seen[uid] = sig;
    if (!running(sig)) { tried[uid] = null; }
    var block = document.getElementById('study-' + uid), el = block && block.querySelector('[data-pv-live]');
    var needBlock = !el && (d.pipeline.state === 'active' || d.pipeline.state === 'wait') && block && tried[uid] !== sig; // блока с полосой ещё нет — один раз на состояние
    if (needBlock) { tried[uid] = sig; }
    if (changedState || needBlock) { refreshBlockSoon(uid); return; } // состояние сменилось: перерисовываем только этот блок
    if (el && !busy(block)) {
      var html = pipeHtml(d.pipeline);
      if (el.innerHTML !== html) { el.innerHTML = html; }
      if (stamp) { stamp.textContent = mt('● онлайн · ') + mt('обновлено') + ' ' + new Date().toLocaleTimeString(loc); }
    }
  }
  function liveTopics() {
    return Array.prototype.map.call(document.querySelectorAll('[data-pv-block^="study-"]'), function (e) { return 'study:' + cfg.pid + ':' + e.getAttribute('data-pv-block').slice(6); }).concat(['docs:' + cfg.pid, 'patient:' + cfg.pid]);
  }
  function syncLive() { if (live) { live.setTopics(liveTopics()); } }
  if (cfg.liveUrl && window.Live) {
    live = window.Live.connect({
      ticketUrl: cfg.liveUrl,
      topics: liveTopics(),
      onUpdate: onLive,
      onState: function (s) {
        liveOn = s === 'live';
        if (stamp) {
          stamp.title = s === 'live' ? mt('Статусы обновляются в реальном времени (SSE)') : s === 'off' ? mt('Живые обновления выключены или недоступны: страница обновляется опросом') : mt('Поток событий оборвался: страница обновляется опросом, идёт переподключение');
          stamp.textContent = s === 'live' ? mt('● онлайн · ').replace(/[\s·]+$/, '') : s === 'off' ? mt('опрос (живые обновления выключены)') : mt('опрос (поток недоступен)');
        }
        if (!liveOn) { clearTimeout(timer); timer = setTimeout(tick, cfg.fastMs); } // поток оборвался или выключен: обычный опрос
      }
    });
  }

  document.addEventListener('visibilitychange', function () { if (!document.hidden && !stopped) { idle = 0; tick(); } });
  timer = setTimeout(tick, cfg.fastMs);

  // переход по ссылке «К исследованию» / «К документу» с этой же страницы (вкладка «От пациента»): страница не перезагружается — открываем вкладку и подсвечиваем
  window.addEventListener('hashchange', function () {
    var el = document.getElementById(decodeURIComponent(location.hash.slice(1))), pane = el && el.closest('.pv-pane');
    if (pane) { show(pane.id.replace('pv-', '')); setTimeout(function () { flash(el); }, 30); }
  });
  if (location.hash) { var t = document.getElementById(location.hash.slice(1)); if (t) { if (/^(study|doc)-/.test(t.id)) { flash(t); } else if (t.scrollIntoView) { t.scrollIntoView(); } } }
})();
