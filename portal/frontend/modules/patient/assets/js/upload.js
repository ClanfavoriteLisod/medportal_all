// Отправка файлов пациентом: проверка полей, загрузка в хранилище по частям (multipart), показ хода.
// Подключается из upload/index.php через ViewScript::js().
// Параметры страницы (PHP → window.pageConfig[имя файла]):
//   initUrl — начало отправки
//   partsUrl — адреса частей загрузки
//   completeUrl — завершение отправки
(function () {
  var pt = (function (d) { return function (k, p) { var s = d[k] !== undefined ? d[k] : k; if (p) { for (var n in p) { s = s.split('{' + n + '}').join(p[n]); } } return s; }; })(((window.pageConfig || {})['upload'] || {}).i18n || {});
  var cfg = (window.pageConfig || {})['upload'] || {};
  var MAX_FILES = 20;
  var csrf = document.querySelector('meta[name="csrf-token"]'), param = document.querySelector('meta[name="csrf-param"]');
  var box = document.getElementById('up-progress'), bar = document.getElementById('up-progress-bar'), txt = document.getElementById('up-progress-text'), err = document.getElementById('up-error');
  var busy = false;
  function fail(m) { err.textContent = m; err.hidden = false; box.hidden = true; busy = false; }
  function post(url, body, json) {
    var h = {'X-CSRF-Token': csrf.content};
    var o = {method: 'POST', headers: h, credentials: 'same-origin'};
    if (json) { h['Content-Type'] = 'application/json'; o.body = JSON.stringify(body); } else { var fd = new URLSearchParams(); fd.set(param.content, csrf.content); for (var k in body) fd.set(k, body[k]); o.body = fd; }
    return fetch(url, o).then(function (r) { return r.json().then(function (j) { return {ok: r.ok, status: r.status, body: j}; }, function () { return {ok: r.ok, status: r.status, body: {}}; }); });
  }
  function fields(kind) {
    var body = {kind: kind}, card = document.querySelector('[data-card="' + kind + '"]');
    card.querySelectorAll('[data-field]').forEach(function (el) { if (el.value) { body[el.getAttribute('data-field')] = el.value; } });
    return {body: body, files: Array.prototype.slice.call(card.querySelector('[data-file]').files), card: card};
  }
  function mb(n) { return (n / 1048576).toFixed(n >= 104857600 ? 0 : 1); }
  function sleep(ms) { return new Promise(function (res) { setTimeout(res, ms); }); }
  // после обрыва ждём возвращения сети (но не дольше полуминуты), затем пробуем снова
  function pause(attempt) { var ms = Math.min(30000, 1000 * Math.pow(2, attempt)); if (navigator.onLine === false) { return new Promise(function (res) { var t = setTimeout(done, 30000); function done() { clearTimeout(t); window.removeEventListener('online', done); res(); } window.addEventListener('online', done); }); } return sleep(ms); }
  function putPart(url, blob, onLoaded) {
    return new Promise(function (resolve, reject) {
      var x = new XMLHttpRequest();
      x.open('PUT', url);
      x.upload.onprogress = function (e) { if (e.lengthComputable) { onLoaded(e.loaded); } };
      x.onerror = function () { reject(new Error(pt('Ошибка сети'))); };
      x.ontimeout = x.onerror;
      x.onload = function () { if (x.status >= 200 && x.status < 300) { resolve(); } else { var m = /<Code>([^<]+)<\/Code>/.exec(x.responseText || ''); var e = new Error(pt('Хранилище отклонило часть (код {code})', {code: x.status + (m ? ': ' + m[1] : '')})); e.status = x.status; reject(e); } };
      x.send(blob);
    });
  }
  // Великий ZIP по частинах: що вже завантажено, зберігається в сховищі; після обриву повторний вибір цього ж файлу продовжує з місця обриву.
  function multipartUpload(uid, file, mp, prefix, resumed) {
    var partSize = mp.part_size, count = mp.count, done = {}, inflight = {}, stop = false, doneBytes = 0;
    (mp.done || []).forEach(function (n) { done[n] = 1; doneBytes += Math.min(partSize, file.size - (n - 1) * partSize); });
    function shown() { var t = doneBytes; for (var k in inflight) { t += inflight[k]; } var p = Math.min(99, Math.round(100 * t / file.size)); bar.style.width = p + '%'; txt.textContent = prefix + pt('отправка: {p}% ({a} из {b} МБ)', {p: p, a: mb(t), b: mb(file.size)}); }
    function onePart(n, attempt) {
      var start = (n - 1) * partSize, blob = file.slice(start, Math.min(file.size, start + partSize));
      return post(cfg.partsUrl, {uid: uid, numbers: String(n)}, false).then(function (r) {
        if (!r.ok) { var e = new Error(r.status === 410 ? pt('Время на загрузку истекло. Начните отправку заново.') : (r.body.error || pt('Не удалось подготовить часть файла.'))); e.fatal = r.status === 410 || r.status === 404 || r.status === 422; throw e; }
        return putPart(r.body.urls[n], blob, function (loaded) { inflight[n] = loaded; shown(); });
      }).then(function () { delete inflight[n]; done[n] = 1; doneBytes += blob.size; shown(); }, function (e) {
        delete inflight[n];
        if (e.fatal || stop || attempt >= 8) { throw e; }
        txt.textContent = prefix + pt('связь прервана, повторная попытка…');
        return pause(attempt).then(function () { return onePart(n, attempt + 1); });
      });
    }
    function pool(missing) {
      var queue = missing.slice();
      function worker() { if (stop || !queue.length) { return Promise.resolve(); } return onePart(queue.shift(), 0).then(worker); }
      return Promise.all([worker(), worker(), worker()]).catch(function (e) { stop = true; throw e; });
    }
    function finish(round) {
      txt.textContent = prefix + pt('проверка…');
      return post(cfg.completeUrl, {uid: uid}, false).then(function (c) {
        if (c.ok) { return; }
        if (c.status === 409 && c.body.missing && c.body.missing.length && round < 3) { stop = false; return pool(c.body.missing).then(function () { return finish(round + 1); }); }
        throw new Error(c.body.error || pt('Не удалось завершить отправку.'));
      });
    }
    var missing = []; for (var n = 1; n <= count; n++) { if (!done[n]) { missing.push(n); } }
    if (resumed && doneBytes > 0) { txt.textContent = prefix + pt('продолжаем с {p}%…', {p: Math.round(100 * doneBytes / file.size)}); }
    return pool(missing).then(function () { return finish(0); }).catch(function (e) {
      if (!e.fatal) { e.message = pt('{msg}. Уже загруженное сохранено: выберите этот же файл ещё раз и нажмите «Отправить» — загрузка продолжится с места обрыва.', {msg: (e.message || pt('Ошибка отправки')).replace(/[.\s]+$/, '')}); }
      throw e;
    });
  }
  // Один файл: init -> прямая загрузка в хранилище -> complete. Возвращает Promise; при ошибке отклоняется текстом.
  function sendOne(body, file, prefix) {
    var b = {}; for (var k in body) { b[k] = body[k]; }
    b.filename = file.name; b.size = file.size;
    return post(cfg.initUrl, b, true).then(function (r) {
      if (!r.ok) { throw new Error(r.body.error || pt('Не удалось начать отправку.')); }
      if (r.body.multipart) { return multipartUpload(r.body.uid, file, r.body.multipart, prefix, r.body.resumed); }
      var form = r.body.form, uid = r.body.uid, fd = new FormData(), put = form.method === 'PUT';
      if (!put) {
        Object.keys(form.fields).forEach(function (key) { fd.append(key, form.fields[key]); });
        fd.append('file', file);
      }
      return new Promise(function (resolve, reject) {
        var x = new XMLHttpRequest();
        x.open(put ? 'PUT' : 'POST', form.url);
        if (put) { Object.keys(form.headers || {}).forEach(function (h) { x.setRequestHeader(h, form.headers[h]); }); }
        x.upload.onprogress = function (e) { if (e.lengthComputable) { var p = Math.round(100 * e.loaded / e.total); bar.style.width = p + '%'; txt.textContent = prefix + pt('отправка: {p}%', {p: p}); } };
        x.onerror = function () { reject(new Error(pt('Ошибка сети во время отправки. Попробуйте ещё раз.'))); };
        x.onload = function () {
          if (x.status < 200 || x.status >= 300) {
            var m = /<Code>([^<]+)<\/Code>/.exec(x.responseText || ''), code = m ? ': ' + m[1] : '';
            if (window.console) { console.error('Хранилище отклонило загрузку', x.status, x.responseText); }
            return reject(new Error(pt('Файл не принят хранилищем (код {code}). Проверьте размер и формат или обратитесь к администратору.', {code: x.status + code})));
          }
          txt.textContent = prefix + pt('проверка…');
          post(cfg.completeUrl, {uid: uid}, false).then(function (c) { if (!c.ok) { return reject(new Error(c.body.error || pt('Не удалось завершить отправку.'))); } resolve(); });
        };
        x.send(put ? file : fd);
      });
    }, function () { throw new Error(pt('Нет связи. Попробуйте ещё раз.')); });
  }
  function send(kind) {
    var f = fields(kind), files = f.files, body = f.body;
    if (!files.length) { return fail(kind === 'study' ? pt('Выберите файл.') : pt('Выберите файл или несколько файлов.')); }
    if (files.length > MAX_FILES) { return fail(pt('За один раз можно отправить не более {n} файлов.', {n: MAX_FILES})); }
    if (!body.date) { return fail(kind === 'study' ? pt('Укажите дату исследования.') : pt('Укажите дату документа.')); }
    err.hidden = true; busy = true; box.hidden = false; bar.style.width = '0%';
    var done = 0;
    // файлы уходят по одному, по порядку; у каждого свой документ с одинаковыми типом, датой и комментарием
    files.reduce(function (chain, file, i) {
      return chain.then(function () {
        bar.style.width = '0%';
        var prefix = files.length > 1 ? pt('Файл {i} из {n}: ', {i: i + 1, n: files.length}) : '';
        txt.textContent = prefix + pt('подготовка…');
        return sendOne(body, file, prefix).then(function () { done++; }, function (e) { e.fileName = file.name; throw e; });
      });
    }, Promise.resolve()).then(function () { location.reload(); }, function (e) {
      var m = e.message || pt('Ошибка отправки.');
      if (files.length > 1) { m = (e.fileName ? pt('Файл «{name}»: ', {name: e.fileName}) : '') + m + (done ? pt(' Уже отправлено файлов: {done} из {n} (они в списке ниже после обновления страницы).', {done: done, n: files.length}) : ''); }
      fail(m);
    });
  }
  document.querySelectorAll('[data-send]').forEach(function (b) {
    b.addEventListener('click', function () {
      if (busy) { return; }
      send(b.getAttribute('data-send'));
    });
  });
})();
