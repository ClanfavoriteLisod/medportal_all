// Редактор типа блока и оформления (backend, handout-block/edit и handout-block/theme): предпросмотр по несохранённой форме (лист / письмо / текст),
// проверка JSON полей, Tab в шаблонах — отступ, Ctrl+S — сохранить, предупреждение о несохранённом.
(function () {
  var cfg = (window.pageConfig || {})['handout-block'] || {};
  var form = document.getElementById(cfg.form), frame = document.getElementById('hb-frame');
  if (!form || !frame) { return; }
  var warn = document.querySelector('.js-hb-warn'), dirtyEl = document.querySelector('.js-hb-dirty'), source = document.querySelector('.js-hb-source');
  var jsonErr = document.querySelector('.js-hb-json'), target = 'print', timer = null, seq = 0, scrollY = 0, leaving = false;
  var saved = new URLSearchParams(new FormData(form)).toString();

  function dirty() { return new URLSearchParams(new FormData(form)).toString() !== saved; }
  function preview() {
    var fields = form.querySelector('[name=fields]');
    if (fields) {
      try { JSON.parse(fields.value); jsonErr.hidden = true; } catch (e) { jsonErr.hidden = false; jsonErr.textContent = 'Ошибка JSON: ' + e.message; return; }
    }
    var my = ++seq, fd = new FormData(form);
    fd.set('target', target);
    if (source) { fd.set('source', source.value); }
    fetch(cfg.previewUrl, {method: 'POST', credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}, body: fd})
      .then(function (r) { if (!r.ok) { throw new Error('HTTP ' + r.status); } return r.json(); })
      .then(function (d) {
        if (my !== seq) { return; }
        try { scrollY = frame.contentWindow ? frame.contentWindow.scrollY : 0; } catch (e) { scrollY = 0; }
        frame.srcdoc = d.html;
        warn.hidden = !d.warnings.length;
        warn.innerHTML = '';
        d.warnings.forEach(function (w) { var x = document.createElement('div'); x.textContent = w; warn.appendChild(x); });
      })
      .catch(function (e) { if (my === seq) { warn.hidden = false; warn.textContent = 'Предпросмотр не получился: ' + e.message; } });
  }
  frame.addEventListener('load', function () { try { frame.contentWindow.scrollTo(0, scrollY); } catch (e) { /* без доступа */ } });
  function changed() { dirtyEl.hidden = !dirty(); clearTimeout(timer); timer = setTimeout(preview, 500); }
  form.addEventListener('input', changed);
  form.addEventListener('change', changed);
  document.querySelectorAll('.js-hb-color').forEach(function (c) {
    c.addEventListener('input', function () { var t = document.getElementById(c.dataset.for); t.value = c.value; changed(); });
  });
  document.querySelectorAll('.js-hb-target').forEach(function (b) {
    b.addEventListener('click', function () {
      document.querySelectorAll('.js-hb-target').forEach(function (x) { x.classList.toggle('active', x === b); });
      target = b.dataset.target;
      preview();
    });
  });
  if (source) { source.addEventListener('change', preview); }
  // Tab в коде — два пробела, а не переход к следующему полю
  form.addEventListener('keydown', function (e) {
    if (e.key === 'Tab' && e.target.tagName === 'TEXTAREA' && !e.shiftKey) {
      e.preventDefault();
      e.target.setRangeText('  ', e.target.selectionStart, e.target.selectionEnd, 'end');
      changed();
    }
  });
  document.addEventListener('keydown', function (e) {
    if ((e.ctrlKey || e.metaKey) && (e.key.toLowerCase() === 's' || e.key.toLowerCase() === 'ы')) { e.preventDefault(); leaving = true; form.submit(); }
  });
  form.addEventListener('submit', function () { leaving = true; });
  window.addEventListener('beforeunload', function (e) { if (!leaving && dirty()) { e.preventDefault(); e.returnValue = ''; } });
  document.addEventListener('click', function (e) {
    var c = e.target.closest('[data-hb-confirm]');
    if (c) { if (!window.confirm(c.dataset.hbConfirm)) { e.preventDefault(); return; } leaving = true; }
    if (e.target.closest('[data-hb-leave]')) { leaving = true; }
  });
  preview();
})();
