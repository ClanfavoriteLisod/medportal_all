// Конструктор документа пациенту (backend, handout-doc/edit): дерево блоков (перетаскивание, добавить, вырезать/вставить), настройки выбранного блока
// (тексты — на выбранном языке), предпросмотр листа / письма / текста по несохранённому документу, щелчок в предпросмотре выбирает блок, сохранение (Ctrl+S).
(function () {
  var cfg = (window.pageConfig || {})['handout-doc'] || {};
  var treeEl = document.querySelector('.js-hd-tree');
  if (!treeEl) { return; }
  var formEl = document.querySelector('.js-hd-form'), frame = document.getElementById('hd-frame');
  var warnEl = document.querySelector('.js-hd-warn'), infoEl = document.querySelector('.js-hd-info'), dirtyEl = document.querySelector('.js-hd-dirty');
  var subjectEl = document.querySelector('.js-hd-subject');
  var doc = cfg.doc, types = cfg.types, lang = cfg.lang, assets = cfg.assets || [];
  var sel = null, clip = null, target = 'print', saved = JSON.stringify(doc), leaving = false, lastField = null;
  var TR = ['text', 'textarea', 'markdown', 'code'];

  function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
  function clone(o) { return JSON.parse(JSON.stringify(o)); }
  function dirty() { return JSON.stringify(doc) !== saved; }

  // ---- переводимые значения: строка (на все языки) или {uk, ru, en} ----
  function tr(v) {
    if (v && typeof v === 'object') { return v[lang] !== undefined ? v[lang] : (v.uk !== undefined ? v.uk : ''); }
    return v == null ? '' : v;
  }
  function setTr(v, val) {
    var o = {};
    if (v && typeof v === 'object') { o = clone(v); } else { o = {uk: v == null ? '' : v, ru: v == null ? '' : v, en: v == null ? '' : v}; }
    o[lang] = val;
    return o;
  }

  // ---- путь к блоку: '0.2.1' ----
  function list(path) { // список, в котором лежит блок, и индекс в нём
    var p = path.split('.').map(Number), arr = doc.blocks;
    for (var i = 0; i < p.length - 1; i++) { arr = arr[p[i]].children; }
    return [arr, p[p.length - 1]];
  }
  function get(path) { if (path === null) { return null; } var l = list(path); return l[0][l[1]] || null; }
  function parentPath(path) { var p = path.split('.'); p.pop(); return p.join('.'); }
  function join(parent, i) { return parent === '' ? String(i) : parent + '.' + i; }

  // ---- дерево ----
  function summary(b) {
    var t = types[b.type];
    if (!t) { return ''; }
    for (var i = 0; i < t.fields.length; i++) {
      var f = t.fields[i];
      if (TR.indexOf(f.type) >= 0) {
        var v = tr(b.set[f.key] !== undefined ? b.set[f.key] : f.default);
        if (String(v).trim() !== '') { return String(v).replace(/\s+/g, ' ').slice(0, 60); }
      }
    }
    return '';
  }
  function renderTree() {
    treeEl.innerHTML = '';
    treeEl.appendChild(renderList(doc.blocks, ''));
    highlight(false);
  }
  function renderList(arr, parent) {
    var ul = document.createElement('ul');
    ul.className = 'list-unstyled mb-0' + (parent !== '' ? ' ps-3 border-start ms-2' : '');
    arr.forEach(function (b, i) {
      var path = join(parent, i), t = types[b.type] || {title: b.type + ' (нет такого типа)', container: false, fields: []};
      var li = document.createElement('li');
      var row = document.createElement('div');
      row.className = 'hd-row rounded px-1 py-1 small' + (path === sel ? ' bg-primary-subtle' : '');
      row.draggable = true;
      row.dataset.path = path;
      row.style.cursor = 'pointer';
      row.innerHTML = '<span class="text-muted me-1">⠿</span><strong>' + esc(t.title) + '</strong>'
        + (b['if'] ? ' <span class="badge text-bg-warning fw-normal" title="Показывается, только если">если: ' + esc(b['if']) + '</span>' : '')
        + (summary(b) ? '<div class="text-muted text-truncate">' + esc(summary(b)) + '</div>' : '');
      li.appendChild(row);
      if (t.container) {
        var sub = renderList(b.children || (b.children = []), path);
        var drop = document.createElement('li');
        drop.className = 'hd-drop small text-muted px-1';
        drop.dataset.into = path;
        drop.textContent = (b.children.length ? '…сюда — в конец' : 'пусто: перетащите блоки сюда') + ' (внутри «' + t.title + '»)';
        sub.appendChild(drop);
        li.appendChild(sub);
      }
      ul.appendChild(li);
    });
    return ul;
  }
  treeEl.addEventListener('click', function (e) {
    var row = e.target.closest('.hd-row');
    if (row) { select(row.dataset.path, true); }
  });

  // перетаскивание: на строку — перед ней или после (по половине), на «сюда» — внутрь, в конец
  var dragPath = null;
  treeEl.addEventListener('dragstart', function (e) { var row = e.target.closest('.hd-row'); if (row) { dragPath = row.dataset.path; e.dataTransfer.effectAllowed = 'move'; e.dataTransfer.setData('text/plain', dragPath); } });
  treeEl.addEventListener('dragover', function (e) {
    var row = e.target.closest('.hd-row, .hd-drop');
    if (!row || dragPath === null) { return; }
    e.preventDefault();
    treeEl.querySelectorAll('.hd-over-top, .hd-over-bottom, .hd-over-in').forEach(function (x) { x.classList.remove('hd-over-top', 'hd-over-bottom', 'hd-over-in'); });
    if (row.classList.contains('hd-drop')) { row.classList.add('hd-over-in'); return; }
    var r = row.getBoundingClientRect();
    row.classList.add(e.clientY < r.top + r.height / 2 ? 'hd-over-top' : 'hd-over-bottom');
  });
  treeEl.addEventListener('dragleave', function (e) { var row = e.target.closest('.hd-row, .hd-drop'); if (row) { row.classList.remove('hd-over-top', 'hd-over-bottom', 'hd-over-in'); } });
  treeEl.addEventListener('drop', function (e) {
    var row = e.target.closest('.hd-row, .hd-drop');
    if (!row || dragPath === null) { return; }
    e.preventDefault();
    var into = row.dataset.into, dest;
    if (into !== undefined) {
      dest = {parent: into, index: get(into).children.length};
    } else {
      var r = row.getBoundingClientRect(), p = row.dataset.path, l = list(p);
      dest = {parent: parentPath(p), index: l[1] + (e.clientY < r.top + r.height / 2 ? 0 : 1)};
    }
    move(dragPath, dest);
    dragPath = null;
  });
  treeEl.addEventListener('dragend', function () { dragPath = null; treeEl.querySelectorAll('.hd-over-top, .hd-over-bottom, .hd-over-in').forEach(function (x) { x.classList.remove('hd-over-top', 'hd-over-bottom', 'hd-over-in'); }); });

  // переставить блок: dest — {parent: путь списка ('' — верх), index}
  function move(from, dest) {
    if (dest.parent === from || dest.parent.indexOf(from + '.') === 0) { return; } // в самого себя нельзя
    var lf = list(from), block = lf[0][lf[1]];
    var destArr = dest.parent === '' ? doc.blocks : get(dest.parent).children;
    var index = dest.index;
    if (destArr === lf[0] && lf[1] < index) { index--; }
    // путь родителя после удаления мог сдвинуться: удаляем после вычисления массива (ссылка на массив не меняется)
    lf[0].splice(lf[1], 1);
    destArr.splice(index, 0, block);
    sel = pathOf(block);
    changed(true);
  }
  function pathOf(block) {
    var found = null;
    (function walk(arr, parent) {
      arr.forEach(function (b, i) { if (found !== null) { return; } var p = join(parent, i); if (b === block) { found = p; } else if (b.children) { walk(b.children, p); } });
    })(doc.blocks, '');
    return found;
  }

  // ---- действия панели ----
  document.querySelectorAll('.js-hd-op').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var op = btn.dataset.op;
      if (op === 'paste') { paste(); return; }
      if (sel === null) { return; }
      var l = list(sel), arr = l[0], i = l[1], b = arr[i];
      if (op === 'up' && i > 0) { arr.splice(i, 1); arr.splice(i - 1, 0, b); }
      if (op === 'down' && i < arr.length - 1) { arr.splice(i, 1); arr.splice(i + 1, 0, b); }
      if (op === 'dup') { var c = clone(b); arr.splice(i + 1, 0, c); b = c; }
      if (op === 'cut') { clip = b; arr.splice(i, 1); sel = null; changed(true); renderForm(); return; }
      if (op === 'del') {
        if (!window.confirm('Удалить блок «' + (types[b.type] ? types[b.type].title : b.type) + '»' + (b.children && b.children.length ? ' вместе с вложенными' : '') + '?')) { return; }
        arr.splice(i, 1); sel = null; changed(true); renderForm(); return;
      }
      sel = pathOf(b);
      changed(true);
    });
  });
  function paste() {
    if (clip === null) { window.alert('Сначала вырежьте блок (✂).'); return; }
    insert(clip);
    clip = null;
  }
  // вставить: после выбранного, внутрь выбранного (если у него вложенные), или в конец документа
  function insert(block, inside) {
    var cur = get(sel), t = cur ? types[cur.type] : null;
    if (cur && t && t.container && (inside || (inside === undefined && cur.children.length === 0))) {
      cur.children.push(block);
    } else if (cur) {
      var l = list(sel); l[0].splice(l[1] + 1, 0, block);
    } else {
      doc.blocks.push(block);
    }
    sel = pathOf(block);
    changed(true);
    renderForm();
  }

  // меню «+ Блок»
  var addMenu = document.querySelector('.js-hd-add');
  Object.keys(types).forEach(function (code) {
    var t = types[code], a = document.createElement('button');
    a.type = 'button';
    a.className = 'dropdown-item small';
    a.dataset.type = code;
    a.innerHTML = '<strong>' + esc(t.title) + '</strong>' + (t.container ? ' <span class="badge text-bg-light border fw-normal">с вложенными</span>' : '')
      + '<div class="text-muted text-wrap" style="max-width:24rem">' + esc(t.description) + '</div>';
    addMenu.appendChild(a);
  });
  var tip = document.createElement('div');
  tip.className = 'px-3 small text-muted border-top pt-1';
  tip.textContent = 'Добавляется после выбранного блока; в пустой блок с вложенными — внутрь. Ничего не выбрано — в конец.';
  addMenu.appendChild(tip);
  addMenu.addEventListener('click', function (e) {
    var a = e.target.closest('[data-type]');
    if (!a) { return; }
    var t = types[a.dataset.type], set = {};
    insert({type: a.dataset.type, 'if': '', set: set, children: []});
    if (!t.container && sel) { /* поля — по умолчанию типа */ }
  });

  // ---- выбор блока ----
  function select(path, fromTree) {
    sel = path;
    renderTree();
    renderForm();
    highlight(true);
  }
  function highlight(scroll) {
    try { frame.contentWindow.postMessage({tplSelect: sel === null ? '' : sel, scroll: scroll}, '*'); } catch (e) { /* нет фрейма */ }
  }
  window.addEventListener('message', function (e) {
    if (e.source === frame.contentWindow && e.data && e.data.tplPath !== undefined && get(e.data.tplPath)) {
      select(e.data.tplPath);
      var row = treeEl.querySelector('[data-path="' + e.data.tplPath + '"]');
      if (row) { row.scrollIntoView({block: 'nearest'}); }
    }
  });

  // ---- настройки блока ----
  function renderForm() {
    var b = get(sel);
    formEl.innerHTML = '';
    if (!b) { formEl.innerHTML = '<p class="text-muted small mb-0">Выберите блок слева или щёлкните по нему в предпросмотре.</p>'; return; }
    var t = types[b.type];
    if (!t) { formEl.innerHTML = '<div class="alert alert-danger small">Нет типа блока «' + esc(b.type) + '». Удалите блок или создайте тип с этим кодом.</div>'; return; }
    var h = '<div class="mb-2"><strong>' + esc(t.title) + '</strong> <code class="small">' + esc(b.type) + '</code><div class="small text-muted">' + esc(t.description) + '</div></div>';
    // условие
    h += '<div class="mb-2"><label class="form-label small mb-1">Показывать, только если</label>'
      + '<input type="text" class="form-control form-control-sm font-monospace" data-hd-if value="' + esc(b['if'] || '') + '" placeholder="всегда">'
      + '<div class="d-flex flex-wrap gap-1 mt-1">';
    Object.keys(cfg.flags).forEach(function (f) {
      h += '<button type="button" class="btn btn-outline-secondary btn-sm py-0 px-1" data-hd-flag="' + esc(f) + '" title="' + esc(cfg.flags[f]) + '">' + esc(f) + '</button>'
        + '<button type="button" class="btn btn-outline-secondary btn-sm py-0 px-1" data-hd-flag="!' + esc(f) + '" title="нет: ' + esc(cfg.flags[f]) + '">!' + esc(f) + '</button>';
    });
    h += '</div><div class="form-text">Пусто — всегда. <code>password</code> — есть, <code>!password</code> — нет, <code>a | b</code> — любое из, <code>a &amp; b</code> — оба.</div></div>';
    t.fields.forEach(function (f) {
      var v = b.set[f.key] !== undefined ? b.set[f.key] : f.default, id = 'hd-f-' + f.key;
      var label = esc(f.label) + (TR.indexOf(f.type) >= 0 ? ' <span class="badge text-bg-light border fw-normal">' + lang.toUpperCase() + '</span>' : '');
      if (b.set[f.key] === undefined && f.type !== 'bool') { label += ' <span class="text-muted small">(по умолчанию)</span>'; }
      h += '<div class="mb-2">';
      switch (f.type) {
        case 'bool':
          h += '<div class="form-check"><input class="form-check-input" type="checkbox" id="' + id + '" data-key="' + f.key + '"' + (v ? ' checked' : '') + '><label class="form-check-label small" for="' + id + '">' + label + '</label></div>';
          break;
        case 'select':
          h += '<label class="form-label small mb-1" for="' + id + '">' + label + '</label><select class="form-select form-select-sm" id="' + id + '" data-key="' + f.key + '">';
          Object.keys(f.options || {}).forEach(function (o) { h += '<option value="' + esc(o) + '"' + (String(v) === o ? ' selected' : '') + '>' + esc(f.options[o]) + '</option>'; });
          h += '</select>';
          break;
        case 'color':
          h += '<label class="form-label small mb-1" for="' + id + '">' + label + '</label><div class="input-group input-group-sm">'
            + '<input type="color" class="form-control form-control-color" data-key="' + f.key + '" data-color value="' + esc(v || '#000000') + '">'
            + '<input type="text" class="form-control font-monospace" id="' + id + '" data-key="' + f.key + '" value="' + esc(v) + '" placeholder="из оформления">'
            + '<button type="button" class="btn btn-outline-secondary" data-hd-clear="' + f.key + '" title="Как в оформлении">×</button></div>';
          break;
        case 'number':
          h += '<label class="form-label small mb-1" for="' + id + '">' + label + '</label><input type="number" step="any" class="form-control form-control-sm" id="' + id + '" data-key="' + f.key + '" value="' + esc(v) + '">';
          break;
        case 'image':
          h += '<label class="form-label small mb-1" for="' + id + '">' + label + '</label><div class="input-group input-group-sm"><select class="form-select" id="' + id + '" data-key="' + f.key + '"><option value="">— нет —</option>';
          assets.forEach(function (a) { h += '<option value="' + a.id + '"' + (String(v) === String(a.id) ? ' selected' : '') + '>' + esc(a.name) + ' (№' + a.id + ')</option>'; });
          h += '</select><label class="btn btn-outline-secondary mb-0">Загрузить…<input type="file" accept="image/png,image/jpeg,image/gif" hidden data-hd-upload="' + f.key + '"></label></div>'
            + (v ? '<img src="' + esc(cfg.assetUrl.replace('__ID__', v)) + '" alt="" class="mt-1 border" style="max-height:80px;max-width:100%">' : '');
          break;
        case 'textarea': case 'markdown': case 'code':
          h += '<div class="d-flex align-items-end gap-1"><label class="form-label small mb-1 me-auto" for="' + id + '">' + label + '</label>' + varsMenu() + '</div>'
            + '<textarea class="form-control form-control-sm' + (f.type !== 'textarea' ? ' font-monospace' : '') + '" id="' + id + '" data-key="' + f.key + '" data-tr rows="' + (f.type === 'code' ? 8 : 5) + '">' + esc(tr(v)) + '</textarea>'
            + (f.type === 'markdown' ? '<div class="form-text">**жирный**, *серым*, «1. » шаги, «- » пункты, «## » раздел, пустая строка — новый абзац.</div>' : '');
          break;
        default:
          h += '<div class="d-flex align-items-end gap-1"><label class="form-label small mb-1 me-auto" for="' + id + '">' + label + '</label>' + varsMenu() + '</div>'
            + '<input type="text" class="form-control form-control-sm" id="' + id + '" data-key="' + f.key + '" data-tr value="' + esc(tr(v)) + '">';
      }
      if (f.hint) { h += '<div class="form-text">' + esc(f.hint) + '</div>'; }
      h += '</div>';
    });
    if (!t.fields.length) { h += '<p class="small text-muted">Настроек нет.</p>'; }
    h += '<div class="form-text">Подстановки: ' + Object.keys(cfg.vars).map(function (k) { return '<code title="' + esc(cfg.vars[k]) + '">{' + esc(k) + '}</code>'; }).join(' ')
      + '; по условию — <code>{if password}…{/if}</code>.</div>';
    formEl.innerHTML = h;
  }
  function varsMenu() {
    var m = '<div class="dropdown"><button type="button" class="btn btn-link btn-sm p-0 dropdown-toggle small" data-bs-toggle="dropdown">подставить</button><ul class="dropdown-menu dropdown-menu-end">';
    Object.keys(cfg.vars).forEach(function (k) { m += '<li><button type="button" class="dropdown-item small" data-hd-var="{' + esc(k) + '}">{' + esc(k) + '} — ' + esc(cfg.vars[k]) + '</button></li>'; });
    Object.keys(cfg.flags).forEach(function (k) { m += '<li><button type="button" class="dropdown-item small" data-hd-var="{if ' + esc(k) + '}…{/if}">{if ' + esc(k) + '}…{/if} — если ' + esc(cfg.flags[k]) + '</button></li>'; });
    return m + '</ul></div>';
  }
  formEl.addEventListener('focusin', function (e) { if (e.target.matches('[data-tr]')) { lastField = e.target; } });
  formEl.addEventListener('input', onField);
  formEl.addEventListener('change', onField);
  function onField(e) {
    var b = get(sel), el = e.target;
    if (!b) { return; }
    if (el.matches('[data-hd-if]')) { b['if'] = el.value.trim(); changed(false); renderTreeKeep(); return; }
    var key = el.dataset.key;
    if (!key) { return; }
    var f = types[b.type].fields.filter(function (x) { return x.key === key; })[0];
    var val;
    if (f.type === 'bool') { val = el.checked; } else if (f.type === 'number') { val = el.value === '' ? f.default : Number(el.value); } else { val = el.value; }
    if (TR.indexOf(f.type) >= 0) { val = setTr(b.set[key] !== undefined ? b.set[key] : f.default, val); }
    if (el.matches('[data-color]')) { var txt = el.parentNode.querySelector('input[type=text]'); if (txt) { txt.value = val; } }
    if (f.type === 'image' && e.type === 'change') { b.set[key] = val; changed(false); renderForm(); return; }
    b.set[key] = val;
    changed(false);
    renderTreeKeep();
  }
  formEl.addEventListener('click', function (e) {
    var b = get(sel);
    var flag = e.target.closest('[data-hd-flag]');
    if (flag && b) {
      var inp = formEl.querySelector('[data-hd-if]');
      inp.value = (inp.value.trim() ? inp.value.trim() + ' | ' : '') + flag.dataset.hdFlag;
      b['if'] = inp.value; changed(false); renderTreeKeep(); return;
    }
    var clr = e.target.closest('[data-hd-clear]');
    if (clr && b) { b.set[clr.dataset.hdClear] = ''; changed(false); renderForm(); return; }
    var v = e.target.closest('[data-hd-var]');
    if (v && lastField) {
      var s = lastField.selectionStart, en = lastField.selectionEnd, txt = v.dataset.hdVar;
      lastField.focus();
      lastField.setRangeText(txt, s, en, 'end');
      lastField.dispatchEvent(new Event('input', {bubbles: true}));
    }
  });
  formEl.addEventListener('change', function (e) {
    var up = e.target.closest('[data-hd-upload]');
    if (!up || !up.files.length) { return; }
    var fd = new FormData();
    fd.append(cfg.csrfParam, cfg.csrf);
    fd.append('file', up.files[0]);
    fetch(cfg.uploadUrl, {method: 'POST', credentials: 'same-origin', body: fd}).then(function (r) { return r.json(); }).then(function (d) {
      if (!d.ok) { window.alert(d.message); return; }
      assets.unshift({id: d.id, name: d.name, mime: ''});
      get(sel).set[up.dataset.hdUpload] = String(d.id);
      changed(false);
      renderForm();
    });
  });
  function renderTreeKeep() { var st = treeEl.scrollTop; renderTree(); treeEl.scrollTop = st; }

  // ---- тема письма ----
  subjectEl.value = tr(doc.subject);
  subjectEl.addEventListener('input', function () { doc.subject = setTr(doc.subject, subjectEl.value); changed(false); });

  // ---- предпросмотр ----
  var timer = null, seq = 0, scrollY = 0;
  function preview() {
    var my = ++seq, fd = new FormData(), flags = {};
    document.querySelectorAll('.js-hd-flag').forEach(function (x) { flags[x.dataset.flag] = x.checked; });
    fd.append(cfg.csrfParam, cfg.csrf);
    fd.append('code', cfg.code);
    fd.append('lang', lang);
    fd.append('doc', JSON.stringify(doc));
    fd.append('target', target);
    fd.append('flags', JSON.stringify(flags));
    fd.append('hidden', document.querySelector('.js-hd-hidden').checked ? '1' : '0');
    fetch(cfg.previewUrl, {method: 'POST', credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}, body: fd})
      .then(function (r) { if (!r.ok) { throw new Error('HTTP ' + r.status); } return r.json(); })
      .then(function (d) {
        if (my !== seq) { return; }
        try { scrollY = frame.contentWindow ? frame.contentWindow.scrollY : 0; } catch (e) { scrollY = 0; }
        frame.srcdoc = d.html;
        infoEl.textContent = d.info || '';
        warnEl.hidden = !d.warnings.length;
        warnEl.innerHTML = d.warnings.map(function (w) { return '<div>' + esc(w) + '</div>'; }).join('');
      })
      .catch(function (e) { if (my === seq) { warnEl.hidden = false; warnEl.textContent = 'Предпросмотр не получился: ' + e.message; } });
  }
  frame.addEventListener('load', function () {
    try {
      frame.contentWindow.scrollTo(0, scrollY);
      var over = frame.contentWindow.document.querySelectorAll('.sheet.over').length;
      if (over) { infoEl.textContent += ' · не помещается на лист: ' + over; }
    } catch (e) { /* без доступа */ }
    highlight(false);
  });
  document.querySelectorAll('.js-hd-target').forEach(function (b) {
    b.addEventListener('click', function () {
      document.querySelectorAll('.js-hd-target').forEach(function (x) { x.classList.toggle('active', x === b); });
      target = b.dataset.target;
      preview();
    });
  });
  document.querySelectorAll('.js-hd-flag, .js-hd-hidden').forEach(function (x) { x.addEventListener('change', preview); });

  function changed(tree) {
    dirtyEl.hidden = !dirty();
    if (tree) { renderTreeKeep(); }
    clearTimeout(timer);
    timer = setTimeout(preview, 400);
  }

  // ---- сохранение ----
  function save() {
    var fd = new FormData();
    fd.append(cfg.csrfParam, cfg.csrf);
    fd.append('code', cfg.code);
    fd.append('doc', JSON.stringify(doc));
    fetch(cfg.saveUrl, {method: 'POST', credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}, body: fd})
      .then(function (r) { if (!r.ok) { throw new Error('HTTP ' + r.status); } return r.json(); })
      .then(function (d) {
        saved = JSON.stringify(doc);
        dirtyEl.hidden = true;
        if (d.warnings && d.warnings.length) { window.alert(d.message + '\n\nПроверьте:\n' + d.warnings.join('\n')); }
        leaving = true;
        window.location.reload();
      })
      .catch(function (e) { window.alert('Не сохранено: ' + e.message); });
  }
  document.querySelector('.js-hd-save').addEventListener('click', save);
  document.addEventListener('keydown', function (e) {
    if ((e.ctrlKey || e.metaKey) && (e.key.toLowerCase() === 's' || e.key.toLowerCase() === 'ы')) { e.preventDefault(); save(); }
  });
  window.addEventListener('beforeunload', function (e) { if (!leaving && dirty()) { e.preventDefault(); e.returnValue = ''; } });
  document.addEventListener('click', function (e) {
    var a = e.target.closest('[data-hd-leave]');
    if (a) {
      if (dirty() && !window.confirm('Есть несохранённые изменения. Уйти без сохранения?')) { e.preventDefault(); return; }
      leaving = true;
    }
    var c = e.target.closest('[data-hd-confirm]');
    if (c) {
      if (!window.confirm(c.dataset.hdConfirm)) { e.preventDefault(); return; }
      leaving = true;
    }
  });

  var style = document.createElement('style');
  style.textContent = '.hd-row:hover{background:#f1f5f4}.hd-over-top{box-shadow:inset 0 2px 0 #0d6efd}.hd-over-bottom{box-shadow:inset 0 -2px 0 #0d6efd}.hd-drop{border:1px dashed #ccd5d2;border-radius:4px;margin:2px 0}.hd-over-in{background:#e7f1ff;border-color:#0d6efd}';
  document.head.appendChild(style);
  renderTree();
  preview();
})();
