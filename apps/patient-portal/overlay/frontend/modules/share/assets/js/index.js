// Страница исследования по ссылке: действия на странице.
// Подключается из default/index.php через ViewScript::js().
(function () {
  var pt = (function (d) { return function (k, p) { var s = d[k] !== undefined ? d[k] : k; if (p) { for (var n in p) { s = s.split('{' + n + '}').join(p[n]); } } return s; }; })(((window.pageConfig || {})['index'] || {}).i18n || {});
  function box(text, isError) {
    var s = document.createElement('span'); s.className = 'pw-box' + (isError ? ' pw-error' : '');
    if (isError) { s.textContent = text; return s; }
    var c = document.createElement('code'); c.className = 'user-select-all'; c.textContent = text; s.appendChild(c);
    var b = document.createElement('button'); b.type = 'button'; b.className = 'btn btn-sm btn-outline-lisod ms-2'; b.textContent = pt('Копировать');
    b.addEventListener('click', function () {
      var done = function () { b.textContent = pt('Скопировано'); setTimeout(function () { b.textContent = pt('Копировать'); }, 1500); };
      if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(text).then(done, function () {}); return; }
      var r = document.createRange(); r.selectNodeContents(c); var sel = window.getSelection(); sel.removeAllRanges(); sel.addRange(r);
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
