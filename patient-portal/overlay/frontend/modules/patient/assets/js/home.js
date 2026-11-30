// Главная страница пациента: пароль, ссылки доступа, окно «Поделиться».
// Подключается из default/index.php через ViewScript::js().
(function () {
  var pt = (function (d) { return function (k, p) { var s = d[k] !== undefined ? d[k] : k; if (p) { for (var n in p) { s = s.split('{' + n + '}').join(p[n]); } } return s; }; })(((window.pageConfig || {})['home'] || {}).i18n || {});
  function box(text, isError) {
    var s = document.createElement('span'); s.className = 'pw-box' + (isError ? ' pw-error' : '');
    if (isError) { s.textContent = text; return s; }
    var c = document.createElement('code'); c.className = 'user-select-all'; c.textContent = text; s.appendChild(c);
    var b = document.createElement('button'); b.type = 'button'; b.className = 'btn btn-sm btn-outline-lisod ms-2'; b.textContent = pt('Копировать');
    b.addEventListener('click', function () {
      var done = function () { b.textContent = pt('Скопировано'); setTimeout(function () { b.textContent = pt('Копировать'); }, 1500); };
      if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(text).then(done, function () {}); return; }
      var r = document.createRange(); r.selectNodeContents(c); var sel = window.getSelection(); sel.removeAllRanges(); sel.addRange(r); // без https буфер недоступен из скрипта: пробуем старый способ, иначе пароль уже выделен
      try { if (document.execCommand('copy')) { done(); } } catch (x) {}
    });
    s.appendChild(b);
    return s;
  }
  document.addEventListener('click', function (e) {
    var btn = e.target.closest('.js-reveal-pw'); if (!btn) { return; }
    var csrf = document.querySelector('meta[name="csrf-token"]'), param = document.querySelector('meta[name="csrf-param"]');
    btn.disabled = true;
    var fd = new URLSearchParams(); fd.set(param.content, csrf.content);
    fetch(btn.dataset.url, {method: 'POST', credentials: 'same-origin', headers: {'X-CSRF-Token': csrf.content, 'X-Requested-With': 'XMLHttpRequest'}, body: fd})
      .then(function (r) { return r.json(); })
      .then(function (d) { btn.replaceWith(d.ok ? box(d.password, false) : box(d.message || pt('Не удалось получить пароль.'), true)); })
      .catch(function () { btn.disabled = false; btn.replaceWith(box(pt('Не удалось получить пароль. Попробуйте позже.'), true)); });
  });
})();

(function () {
  var pt = (function (d) { return function (k, p) { var s = d[k] !== undefined ? d[k] : k; if (p) { for (var n in p) { s = s.split('{' + n + '}').join(p[n]); } } return s; }; })(((window.pageConfig || {})['home'] || {}).i18n || {});
  var csrf = document.querySelector('meta[name="csrf-token"]'), param = document.querySelector('meta[name="csrf-param"]');
  function call(url, post) {
    var o = {credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}};
    if (post) { var fd = new URLSearchParams(); fd.set(param.content, csrf.content); o.method = 'POST'; o.body = fd; o.headers['X-CSRF-Token'] = csrf.content; }
    return fetch(url, o).then(function (r) { return r.json(); });
  }
  function copy(text, done) {
    if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(text).then(done, function () {}); return; }
    var t = document.createElement('textarea'); t.value = text; t.style.position = 'fixed'; t.style.opacity = '0'; document.body.appendChild(t); t.select();
    try { if (document.execCommand('copy')) { done(); } } catch (x) {} document.body.removeChild(t);
  }
  function el(tag, cls, text) { var e = document.createElement(tag); if (cls) { e.className = cls; } if (text) { e.textContent = text; } return e; }
  document.addEventListener('click', function (e) {
    var btn = e.target.closest('.js-share'); if (!btn) { return; }
    var ov = el('div', 'sh-ov'), md = el('div', 'sh-md'); ov.appendChild(md);
    function close() { document.body.removeChild(ov); document.removeEventListener('keydown', esc); }
    function esc(k) { if (k.key === 'Escape') { close(); } }
    ov.addEventListener('click', function (x) { if (x.target === ov) { close(); } });
    document.addEventListener('keydown', esc);
    document.body.appendChild(ov);
    function draw(d, msg) {
      md.textContent = '';
      md.appendChild(el('h5', 'sh-t', pt('Доступ к исследованию')));
      md.appendChild(el('div', 'sh-s text-muted', btn.dataset.title));
      if (msg) { md.appendChild(el('div', 'sh-err', msg)); }
      if (!d || !d.ok) { md.appendChild(el('div', 'sh-err', pt('Не удалось загрузить состояние. Попробуйте позже.'))); }
      else {
        var st = el('div', 'sh-st'); st.appendChild(el('strong', null, d.open ? pt('Доступ по ссылке') : pt('Доступ ограничен')));
        st.appendChild(el('div', 'text-muted small', d.open ? pt('Любой, у кого есть ссылка, может скачать это исследование и документы к нему — до {until}.', {until: d.until}) : (d.ready && d.enabled ? pt('Ссылка действует {days} дн. (но не дольше срока хранения исследования).', {days: d.days}) : pt('Поделиться этим исследованием сейчас нельзя.'))));
        md.appendChild(st);
        if (d.open) { var inp = el('input', 'form-control form-control-sm sh-in'); inp.readOnly = true; inp.value = d.url; inp.addEventListener('focus', function () { inp.select(); }); md.appendChild(inp); }
      }
      var row = el('div', 'sh-row');
      if (d && d.ok && d.open) {
        var cp = el('button', 'btn btn-sm btn-lisod', pt('Скопировать ссылку')); cp.type = 'button';
        cp.addEventListener('click', function () { copy(d.url, function () { cp.textContent = pt('Скопировано'); setTimeout(function () { cp.textContent = pt('Скопировать ссылку'); }, 1500); }); });
        var cl = el('button', 'btn btn-sm btn-outline-danger', pt('Закрыть доступ')); cl.type = 'button';
        cl.addEventListener('click', function () { cl.disabled = true; call(btn.dataset.close, true).then(function (n) { draw(n); }, function () { draw(d, pt('Не удалось закрыть доступ.')); }); });
        row.appendChild(cp); row.appendChild(cl);
      } else if (d && d.ok && d.enabled && d.ready) {
        var op = el('button', 'btn btn-sm btn-lisod', pt('Открыть доступ')); op.type = 'button';
        op.addEventListener('click', function () { op.disabled = true; call(btn.dataset.open, true).then(function (n) { draw(n, n.ok ? null : n.message); }, function () { draw(d, pt('Не удалось открыть доступ.')); }); });
        row.appendChild(op);
      }
      var ok = el('button', 'btn btn-sm btn-outline-lisod ms-auto', pt('Закрыть')); ok.type = 'button'; ok.addEventListener('click', close); row.appendChild(ok);
      md.appendChild(row);
    }
    draw({ok: true, open: false, ready: false});
    call(btn.dataset.state, false).then(function (d) { draw(d); }, function () { draw(null); });
  });
})();
