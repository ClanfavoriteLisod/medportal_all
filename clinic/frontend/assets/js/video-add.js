// Окно «Додати відео» (карточка пациента, вкладка «Видео»): файлы источника, предпросмотр с файлового сервера, привязка к пациенту.
// Подключается из patient/_videos.php через ViewScript::js(). Параметры (PHP → window.pageConfig['video-add']):
//   browse — адрес списка файлов (JSON; source, from, to, q); preview — адрес предпросмотра (source, path);
//   add — адрес привязки (POST, JSON); sources — [{id, title, presets: [строки], doctors: [{id, name}]}] — частые названия и врачи у каждого
//   источника свои (меняются при выборе папки); source — источник по умолчанию (последний использованный); me — id сотрудника; chooseDoctor — подсказка списка.
(function () {
  var cfg = (window.pageConfig || {})['video-add'] || {};
  var tx = cfg.i18n || {};
  function mt(k, p) { var s = Object.prototype.hasOwnProperty.call(tx, k) ? tx[k] : k; if (p) { for (var n in p) { s = s.split('{' + n + '}').join(p[n]); } } return s; }
  var modal = document.getElementById('video-add-modal'), form = document.getElementById('video-add-form');
  if (!modal || !form) { return; }
  var $ = function (id) { return document.getElementById(id); };
  var src = $('va-source'), from = $('va-from'), to = $('va-to'), q = $('va-q'), list = $('va-list'), note = $('va-list-note');
  var video = $('va-preview'), picked = $('va-picked'), warn = $('va-warn'), err = $('va-error'), submit = $('va-submit');
  var timer = null, seq = 0, loaded = false;
  if (cfg.source) { src.value = String(cfg.source); }

  function url(base, params) {
    var u = new URL(base, window.location.href);
    Object.keys(params).forEach(function (k) { if (params[k] !== '' && params[k] !== null) { u.searchParams.set(k, params[k]); } });
    return u.toString();
  }
  function el(tag, cls, text) { var e = document.createElement(tag); if (cls) { e.className = cls; } if (text !== undefined) { e.textContent = text; } return e; }
  function badge(cls, text) { var b = el('span', 'badge ms-1 ' + cls, text); return b; }
  function show(box, text) { box.textContent = text || ''; box.classList.toggle('d-none', !text); }

  function reset() {
    $('va-path').value = ''; $('va-confirm').value = '0';
    video.removeAttribute('src'); video.load(); video.style.display = 'none';
    picked.textContent = mt('Выберите файл слева.');
    show(warn, ''); show(err, ''); submit.disabled = true;
  }

  function load() {
    var my = ++seq;
    list.textContent = ''; note.textContent = mt('Загрузка…');
    reset();
    fetch(url(cfg.browse, { source: src.value, from: from.value, to: to.value, q: q.value.trim() }), { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (my !== seq) { return; }
        if (!d.ok) { note.textContent = d.error || mt('Не удалось получить список файлов.'); return; }
        note.textContent = d.files.length === 0 ? mt('Файлов не найдено: измените даты или поиск.')
          : (d.total > d.files.length ? mt('Показано {n} из {total}: уточните даты или поиск.', { n: d.files.length, total: d.total }) : mt('Файлов: {n}', { n: d.total }))
            + (d.partial ? ' ' + mt('(папка большая: просмотрена часть)') : '');
        d.files.forEach(function (f) {
          var b = el('button', 'list-group-item list-group-item-action py-1');
          b.type = 'button';
          var top = el('div', 'd-flex justify-content-between gap-2');
          top.appendChild(el('span', 'fw-semibold text-nowrap', f.time + (f.from_name ? '' : ' *')));
          var right = el('span', 'text-nowrap text-muted', f.size);
          if (f.writing) { right.appendChild(badge('text-bg-warning', mt('ещё пишется'))); }
          if (f.linked) { right.appendChild(badge('text-bg-secondary', mt('привязан'))); }
          if (f.name_ok === false) { right.appendChild(badge('text-bg-danger', mt('другая фамилия?'))); }
          top.appendChild(right);
          b.appendChild(top);
          b.appendChild(el('div', 'text-break text-muted', f.path));
          if (f.writing) { b.disabled = true; b.title = mt('Файл ещё пишется — выбрать можно позже.'); }
          b.addEventListener('click', function () { pick(f, b); });
          list.appendChild(b);
        });
      })
      .catch(function () { if (my === seq) { note.textContent = mt('Не удалось получить список файлов.'); } });
  }

  function pick(f, btn) {
    Array.prototype.forEach.call(list.children, function (c) { c.classList.remove('active'); });
    btn.classList.add('active');
    $('va-path').value = f.path; $('va-confirm').value = '0';
    picked.textContent = f.path;
    $('va-at').value = f.value;
    video.src = url(cfg.preview, { source: src.value, path: f.path });
    video.style.display = '';
    var w = [];
    if (f.name_ok === false) { w.push(mt('В пути к файлу другая фамилия: проверьте, что это запись этого пациента.')); }
    if (f.linked) { w.push(mt('Файл уже привязан: {who}.', { who: f.linked })); }
    show(warn, w.join(' '));
    show(err, '');
    submit.disabled = false;
    if (!$('va-title').value) { $('va-title').focus(); }
  }

  function reload() { clearTimeout(timer); timer = setTimeout(load, 300); }
  // частые названия и врачи выбранного источника
  function sourceLists() {
    var s = (cfg.sources || []).filter(function (x) { return String(x.id) === src.value; })[0];
    if (!s) { return; }
    var dl = $('va-presets');
    if (dl) { dl.innerHTML = ''; (s.presets || []).forEach(function (t) { var o = document.createElement('option'); o.value = t; dl.appendChild(o); }); }
    var sel = form.querySelector('select[name="doctor"]');
    if (sel) {
      var was = sel.value, mine = (s.doctors || []).some(function (d) { return String(d.id) === String(cfg.me); });
      sel.innerHTML = '';
      if (!mine) { var p = document.createElement('option'); p.value = ''; p.textContent = cfg.chooseDoctor || ''; sel.appendChild(p); }
      (s.doctors || []).forEach(function (d) { var o = document.createElement('option'); o.value = String(d.id); o.textContent = d.name; sel.appendChild(o); });
      var keep = (s.doctors || []).some(function (d) { return String(d.id) === was; });
      sel.value = keep ? was : (mine ? String(cfg.me) : '');
    }
  }
  src.addEventListener('change', function () { sourceLists(); load(); });
  from.addEventListener('change', load);
  to.addEventListener('change', load);
  q.addEventListener('input', reload);
  modal.addEventListener('shown.bs.modal', function () { if (!loaded) { loaded = true; load(); } });
  modal.addEventListener('hidden.bs.modal', function () { video.pause(); });

  form.addEventListener('submit', function (e) {
    e.preventDefault();
    if (!$('va-path').value) { return; }
    var body = new FormData(form), head = { 'Accept': 'application/json' }, csrf = document.querySelector('meta[name="csrf-token"]'), param = document.querySelector('meta[name="csrf-param"]');
    if (csrf && param) { body.append(param.getAttribute('content'), csrf.getAttribute('content')); }
    submit.disabled = true; show(err, '');
    fetch(cfg.add, { method: 'POST', credentials: 'same-origin', headers: head, body: body })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (d.ok) { video.pause(); window.location.reload(); return; }
        if (d.confirm) {
          if (window.confirm(d.confirm)) { $('va-confirm').value = '1'; form.requestSubmit ? form.requestSubmit() : form.dispatchEvent(new Event('submit', { cancelable: true })); return; }
          submit.disabled = false; return;
        }
        show(err, d.error || mt('Не удалось привязать видео.'));
        submit.disabled = false;
      })
      .catch(function () { show(err, mt('Не удалось привязать видео.')); submit.disabled = false; });
  });
})();
