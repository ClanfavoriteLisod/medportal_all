// Открытие исследования по ссылке: обмен ключа из адреса на доступ.
// Подключается из default/open.php через ViewScript::js().
// Параметры страницы (PHP → window.pageConfig[имя файла]):
//   exchangeUrl — адрес запроса на сервер
(function () {
  var pt = (function (d) { return function (k, p) { var s = d[k] !== undefined ? d[k] : k; if (p) { for (var n in p) { s = s.split('{' + n + '}').join(p[n]); } } return s; }; })(((window.pageConfig || {})['open'] || {}).i18n || {});
  var cfg = (window.pageConfig || {})['open'] || {};
    var box = document.getElementById('share-state');
    function fail(text) { box.className = 'alert alert-danger'; box.textContent = text; }
    var m = /^#k=([A-Za-z0-9_-]{32,128})$/.exec(window.location.hash);
    if (!m) { fail(pt('Ссылка неполная. Скопируйте её полностью из сообщения пациента.')); return; }
    var body = new URLSearchParams(); body.set('k', m[1]);
    var csrf = document.querySelector('meta[name=csrf-token]'), param = document.querySelector('meta[name=csrf-param]');
    if (param && csrf) { body.set(param.content, csrf.content); }
    fetch(cfg.exchangeUrl, {method: 'POST', credentials: 'same-origin', headers: {'X-CSRF-Token': csrf ? csrf.content : '', 'Accept': 'application/json'}, body: body})
        .then(function (r) { return r.json().catch(function () { return {ok: false, message: pt('Не удалось открыть ссылку. Попробуйте позже.')}; }); })
        .then(function (d) { if (d && d.ok) { window.location.replace(d.redirect + '#k=' + m[1]); } else { fail((d && d.message) || pt('Не удалось открыть ссылку.')); } })
        .catch(function () { fail(pt('Нет связи с сервером. Попробуйте позже.')); });
})();
