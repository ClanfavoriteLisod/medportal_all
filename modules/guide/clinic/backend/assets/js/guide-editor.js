// Редактор инструкции для пациента (backend, guide-editor/index): панель разметки над текстом, предпросмотр листов во фрейме
// (сервер собирает их из несохранённого текста), предупреждение о несохранённых изменениях, Ctrl+S / Ctrl+B / Ctrl+I.
(function () {
  var cfg = (window.pageConfig || {})['guide-editor'] || {};
  var form = document.getElementById('ge-form');
  if (!form) { return; }
  var text = document.getElementById('ge-text'), frame = document.getElementById('ge-frame'), all = document.getElementById('ge-all');
  var warn = document.querySelector('.js-ge-warn'), pagesEl = document.querySelector('.js-ge-pages'), dirtyEl = document.querySelector('.js-ge-dirty');
  var fields = form.querySelectorAll('.js-ge-field'), saved = snapshot(), submitting = false;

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
  var marks = /^(#{2,3} |\d+[.)] |- )/;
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
  // вставка отдельной строкой (с пустыми строками вокруг)
  function ownLine(str) {
    var v = text.value, a = text.selectionStart;
    var before = a === 0 || v.charAt(a - 1) === '\n' ? (a > 1 && v.charAt(a - 2) !== '\n' ? '\n' : '') : '\n\n';
    var after = v.charAt(a) === '\n' ? '\n' : '\n\n';
    replace(a, text.selectionEnd, before + str + after);
  }
  function cond(tag) {
    var r = lines(), body = text.value.slice(r[0], r[1]);
    if (text.selectionStart === text.selectionEnd && body.trim() === '') { body = '## '; }
    var out = '[[' + tag + ']]\n' + body + '\n[[/' + tag + ']]';
    replace(r[0], r[1], out, 0, out.length);
  }
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-ge-act]');
    if (!b) { return; }
    var v = b.getAttribute('data-ge-val');
    switch (b.getAttribute('data-ge-act')) {
      case 'line': linePrefix(v); break;
      case 'wrap': wrap(v); break;
      case 'insert': replace(text.selectionStart, text.selectionEnd, v); break;
      case 'page': ownLine(v); break;
      case 'cond': cond(v); break;
    }
  });
  text.addEventListener('keydown', function (e) {
    if (!(e.ctrlKey || e.metaKey)) { return; }
    var k = e.key.toLowerCase();
    if (k === 'b' || k === 'и') { e.preventDefault(); wrap('**'); }
    if (k === 'i' || k === 'ш') { e.preventDefault(); wrap('*'); }
  });
  document.addEventListener('keydown', function (e) {
    if ((e.ctrlKey || e.metaKey) && (e.key.toLowerCase() === 's' || e.key.toLowerCase() === 'ы')) { e.preventDefault(); submitting = true; form.submit(); }
  });

  // ---- предпросмотр ----
  var timer = null, seq = 0, scrollY = 0;
  function preview() {
    var my = ++seq, fd = new FormData(form);
    fd.set('all', all.checked ? '1' : '0');
    fetch(cfg.previewUrl, {method: 'POST', credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}, body: fd})
      .then(function (r) { if (!r.ok) { throw new Error('HTTP ' + r.status); } return r.json(); })
      .then(function (d) {
        if (my !== seq) { return; }
        try { scrollY = frame.contentWindow ? frame.contentWindow.scrollY : 0; } catch (e) { scrollY = 0; }
        frame.srcdoc = d.html;
        pagesEl.textContent = 'листов: ' + d.pages;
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
      // листы, на которые текст не помещается
      var over = w.document.querySelectorAll('.sheet.over').length;
      if (over) { pagesEl.textContent += ' · не помещается: ' + over; }
    } catch (e) { /* фрейм без доступа */ }
  });
  function changed() {
    dirtyEl.hidden = !dirty();
    clearTimeout(timer);
    timer = setTimeout(preview, 450);
  }
  fields.forEach(function (f) { f.addEventListener('input', changed); });
  all.addEventListener('change', preview);
  preview();

  // ---- несохранённые изменения ----
  form.addEventListener('submit', function () { submitting = true; });
  window.addEventListener('beforeunload', function (e) { if (!submitting && dirty()) { e.preventDefault(); e.returnValue = ''; } });
  document.addEventListener('click', function (e) {
    var a = e.target.closest('[data-ge-leave]');
    if (a && dirty() && !window.confirm('Есть несохранённые изменения. Уйти без сохранения?')) { e.preventDefault(); return; }
    if (a) { submitting = true; }
    var c = e.target.closest('[data-ge-confirm]');
    if (c) {
      if (!window.confirm(c.getAttribute('data-ge-confirm'))) { e.preventDefault(); return; }
      submitting = true;
    }
  });
})();
