// Вход по ссылке: ключ берётся из #k=… адреса, один раз отправляется на сервер и сразу убирается из адресной строки.
// Подключается из auth/link.php через ViewScript::js().
// Параметры страницы (PHP → window.pageConfig[имя файла]):
//   loginUrl — адрес запроса на сервер
(function () {
  var pt = (function (d) { return function (k, p) { var s = d[k] !== undefined ? d[k] : k; if (p) { for (var n in p) { s = s.split('{' + n + '}').join(p[n]); } } return s; }; })(((window.pageConfig || {})['auth-link'] || {}).i18n || {});
  var cfg = (window.pageConfig || {})['auth-link'] || {};
    var box = document.getElementById('link-state');
    function fail(text) {
        box.className = 'alert alert-danger';
        box.textContent = text;
        document.getElementById('link-alt').hidden = false;
    }
    var m = /^#k=([A-Za-z0-9_-]{32,128})$/.exec(window.location.hash);
    // ключ сразу убираем из адресной строки и истории: он нужен ровно один раз
    try { history.replaceState(null, '', window.location.pathname); } catch (e) {}
    if (!m) { fail(pt('Ссылка неполная. Скопируйте её из сообщения клиники полностью или войдите по номеру телефона.')); return; }
    var body = new URLSearchParams(); body.set('k', m[1]);
    var csrf = document.querySelector('meta[name=csrf-token]');
    fetch(cfg.loginUrl, {method: 'POST', credentials: 'same-origin', headers: {'X-CSRF-Token': csrf ? csrf.content : '', 'Accept': 'application/json'}, body: body})
        .then(function (r) { return r.json().catch(function () { return {ok: false, message: pt('Не удалось войти. Попробуйте позже.')}; }); })
        .then(function (d) { if (d && d.ok) { window.location.replace(d.redirect); } else { fail((d && d.message) || pt('Не удалось войти.')); } })
        .catch(function () { fail(pt('Нет связи с сервером. Попробуйте позже.')); });
})();
