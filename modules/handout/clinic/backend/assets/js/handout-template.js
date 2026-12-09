// Редактор шаблонов документов пациенту (backend, handout-template/edit): панель разметки над основным текстом, предпросмотр во фрейме
// (сервер собирает его из несохранённого текста и переключателей), предупреждение о несохранённых изменениях, Ctrl+S / Ctrl+B / Ctrl+I.
(function () {
  var cfg = (window.pageConfig || {})['handout-template'] || {};
  var form = document.getElementById('ht-form');
  if (!form) { return; }
  var text = document.getElementById('ht-main'), frame = document.getElementById('ht-frame');
  var warn = document.querySelector('.js-ht-warn'), info = document.querySelector('.js-ht-info'), dirtyEl = document.querySelector('.js-ht-dirty');
  var fields = form.querySelectorAll('.js-ht-field'), switches = document.querySelectorAll('.js-ht-switch'), saved = snapshot(), submitting = false;

  function snapshot() { return Array.prototype.map.call(fields, function (f) { return f.value; }).join('\u0000'); }
  function dirty() { return snapshot() !== saved; }

  // ---- правка текста: вставка с сохранением отмены (Ctrl+Z) ----
  function replace(start, end, str, selFrom, selTo) {
    text.focus();
    text.setSelectionRange(start, end);
    var ok = false;
    try { ok = document.execCommand('insertText', false, str); } catch (e) { ok = false; }
    if (!ok) { text.setRangeText(str, start, end, 'end'); }
    text.setSelectionRange(start + (selFrom === undefined ? str.length : selFrom), start + (selTo === undefined ? str.length : selTo));
    changed();
  }
  // строки, задетые выделением: [начало первой, конец последней]
  function lines() {
    var v = text.value, a = text.selectionStart, b = text.selectionEnd;
    if (b > a && v.charAt(b - 1) === '\n') { b--; }
    var s = v.lastIndexOf('\n', a - 1) + 1, e = v.indexOf('\n', b);
    return [s, e < 0 ? v.length : e];
  }
  var marks = /^(#{1,3} |\d+[.)] |- )/;
  function linePrefix(prefix) {
    var r = lines(), block = text.value.slice(r[0], r[1]).split('\n');
    var allHave = block.every(function (l) { return l.trim() === '' || l.indexOf(prefix) === 0 || (prefix === '1. ' && /^\d+[.)] /.test(l)); });
    var n = 0;
    var out = block.map(function (l) {
      if (l.trim() === '') { return l; }
      var bare = l.replace(marks, '');
      if (allHave) { return bare; } // повторное нажатие снимает разметку
      n++;
      return (prefix === '1. ' ? n + '. ' : prefix) + bare;
    }).join('\n');
    replace(r[0], r[1], out, 0, out.length);
  }
  function wrap(m) {
    var a = text.selectionStart, b = text.selectionEnd, sel = text.value.slice(a, b);
    if (sel === '') { replace(a, b, m + m, m.length, m.length); return; }
    if (sel.indexOf(m) === 0 && sel.slice(-m.length) === m && sel.length >= 2 * m.length) {
      var inner = sel.slice(m.length, -m.length);
      replace(a, b, inner, 0, inner.length);
      return;
    }
    replace(a, b, m + sel + m, 0, sel.length + 2 * m.length);
  }
  // вставка отдельной строкой
  function ownLine(str) {
    var v = text.value, a = text.selectionStart;
    var before = a === 0 || v.charAt(a - 1) === '\n' ? '' : '\n';
    var after = v.charAt(text.selectionEnd) === '\n' ? '' : '\n';
    replace(a, text.selectionEnd, before + str + after);
  }
  // обрамить выделенные строки: «открытие\nзакрытие» (без выделения — пустой блок с курсором внутри)
  function block(val) {
    var p = val.split('\n'), r = lines(), body = text.value.slice(r[0], r[1]);
    var empty = text.selectionStart === text.selectionEnd && body.trim() === '';
    var out = p[0] + '\n' + (empty ? '' : body + '\n') + p[1];
    replace(r[0], r[1], out, empty ? p[0].length + 1 : 0, empty ? p[0].length + 1 : out.length);
  }
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-ht-act]');
    if (!b) { return; }
    var v = b.getAttribute('data-ht-val');
    switch (b.getAttribute('data-ht-act')) {
      case 'line': linePrefix(v); break;
      case 'wrap': wrap(v); break;
      case 'insert': replace(text.selectionStart, text.selectionEnd, v); break;
      case 'ownline': ownLine(v); break;
      case 'block': block(v); break;
    }
  });
  if (text) {
    text.addEventListener('keydown', function (e) {
      if (!(e.ctrlKey || e.metaKey)) { return; }
      var k = e.key.toLowerCase();
      if (k === 'b' || k === 'и') { e.preventDefault(); wrap('**'); }
      if (k === 'i' || k === 'ш') { e.preventDefault(); wrap('*'); }
    });
  }
  document.addEventListener('keydown', function (e) {
    if ((e.ctrlKey || e.metaKey) && (e.key.toLowerCase() === 's' || e.key.toLowerCase() === 'ы')) { e.preventDefault(); submitting = true; form.submit(); }
  });

  // ---- предпросмотр ----
  var timer = null, seq = 0, scrollY = 0;
  function preview() {
    var my = ++seq, fd = new FormData(form);
    switches.forEach(function (s) { fd.set('sw[' + s.dataset.key + ']', s.checked ? '1' : '0'); });
    fetch(cfg.previewUrl, {method: 'POST', credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}, body: fd})
      .then(function (r) { if (!r.ok) { throw new Error('HTTP ' + r.status); } return r.json(); })
      .then(function (d) {
        if (my !== seq) { return; }
        try { scrollY = frame.contentWindow ? frame.contentWindow.scrollY : 0; } catch (e) { scrollY = 0; }
        frame.srcdoc = d.html;
        info.textContent = d.info || '';
        warn.hidden = !d.warnings.length;
        warn.innerHTML = '';
        d.warnings.forEach(function (w) { var div = document.createElement('div'); div.textContent = w; warn.appendChild(div); });
      })
      .catch(function (e) { if (my === seq) { warn.hidden = false; warn.textContent = 'Предпросмотр не получился: ' + e.message; } });
  }
  frame.addEventListener('load', function () {
    try {
      var w = frame.contentWindow;
      w.scrollTo(0, scrollY);
      var over = w.document.querySelectorAll('.sheet.over').length; // листы, на которые текст не помещается
      if (over) { info.textContent += ' · не помещается: ' + over; }
    } catch (e) { /* фрейм без доступа */ }
  });
  function changed() {
    dirtyEl.hidden = !dirty();
    clearTimeout(timer);
    timer = setTimeout(preview, 450);
  }
  fields.forEach(function (f) { f.addEventListener('input', changed); });
  switches.forEach(function (s) { s.addEventListener('change', preview); });
  preview();

  // ---- несохранённые изменения ----
  form.addEventListener('submit', function () { submitting = true; });
  window.addEventListener('beforeunload', function (e) { if (!submitting && dirty()) { e.preventDefault(); e.returnValue = ''; } });
  document.addEventListener('click', function (e) {
    var a = e.target.closest('[data-ht-leave]');
    if (a && dirty() && !window.confirm('Есть несохранённые изменения. Уйти без сохранения?')) { e.preventDefault(); return; }
    if (a) { submitting = true; }
    var c = e.target.closest('[data-ht-confirm]');
    if (c) {
      if (!window.confirm(c.getAttribute('data-ht-confirm'))) { e.preventDefault(); return; }
      submitting = true;
    }
  });
})();
