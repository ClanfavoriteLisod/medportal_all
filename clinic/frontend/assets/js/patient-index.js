// Список пациентов (мед.админ): подсказка при вводе в поле поиска; в пустом поле — 5 последних открытых пациентов.
// Подключается из patient/index.php через ViewScript::js().
(function () {
  var cfg = (window.pageConfig || {})['patient-index'] || {};
  var tx = cfg.i18n || {};
  function mt(k, p) { var s = Object.prototype.hasOwnProperty.call(tx, k) ? tx[k] : k; if (p) { for (var n in p) { s = s.split('{' + n + '}').join(p[n]); } } return s; }
  var loc = document.documentElement.lang || 'uk-UA';
    var wrap = document.getElementById('q-wrap'), input = document.getElementById('q'), list = document.getElementById('q-list'), form = input.form;
    var timer = null, seq = 0, items = [], active = -1;
    function esc(s) { return String(s).replace(/[&<>"']/g, function (c) { return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]; }); }
    function mark(text, q) {
        var i = text.toLowerCase().indexOf(q.toLowerCase());
        return i < 0 ? esc(text) : esc(text.slice(0, i)) + '<mark class="p-0">' + esc(text.slice(i, i + q.length)) + '</mark>' + esc(text.slice(i + q.length));
    }
    function hide() { list.hidden = true; input.setAttribute('aria-expanded', 'false'); active = -1; }
    function show(d) {
        items = d.items || [];
        if (!items.length) {
            list.innerHTML = '<div class="list-group-item small text-muted">' + esc(mt('Совпадений нет (с учётом фильтров справа)')) + '</div>';
        } else {
            list.innerHTML = items.map(function (it, i) {
                return '<a href="' + esc(it.url) + '" class="list-group-item list-group-item-action py-2" role="option" data-i="' + i + '">' +
                    '<div class="d-flex justify-content-between gap-2"><strong>' + (it.why === mt('ФИО') ? mark(it.name, d.q) : esc(it.name)) + (it.flags ? ' <span class="badge text-bg-secondary ms-1">' + esc(it.flags) + '</span>' : '') + '</strong>' +
                    '<span class="text-muted small text-nowrap">' + esc(it.dob) + '</span></div>' +
                    '<div class="small text-muted">' + esc(mt('совпало')) + ': ' + esc(it.why) + (it.why === mt('ФИО') ? '' : ' <code>' + mark(it.text, d.q) + '</code>') + (it.branches ? ' · ' + esc(it.branches) : '') + '</div></a>';
            }).join('') + (d.total > items.length ? '<div class="list-group-item small text-muted">' + esc(mt('Показано {n} из {total}: нажмите «Найти», чтобы увидеть всех.', {n: items.length, total: d.total})) + '</div>' : '');
        }
        list.hidden = false; input.setAttribute('aria-expanded', 'true'); active = -1;
    }
    function when(ts) {
        var d = new Date(ts * 1000), p = function (n) { return (n < 10 ? '0' : '') + n; };
        return p(d.getDate()) + '.' + p(d.getMonth() + 1) + ' ' + p(d.getHours()) + ':' + p(d.getMinutes());
    }
    function showRecent(d) {
        items = d.items || [];
        if (!items.length) { hide(); return; }
        list.innerHTML = '<div class="list-group-item small text-muted py-1">' + esc(mt('Недавно открытые')) + '</div>' + items.map(function (it, i) {
            return '<a href="' + esc(it.url) + '" class="list-group-item list-group-item-action py-2" role="option" data-i="' + i + '">' +
                '<div class="d-flex justify-content-between gap-2"><strong>' + esc(it.name) + (it.flags ? ' <span class="badge text-bg-secondary ms-1">' + esc(it.flags) + '</span>' : '') + '</strong>' +
                '<span class="text-muted small text-nowrap">' + esc(it.dob) + '</span></div>' +
                '<div class="small text-muted">' + esc(mt('Открыт {t}', {t: when(it.opened_at)})) + (it.branches ? ' · ' + esc(it.branches) : '') + '</div></a>';
        }).join('');
        list.hidden = false; input.setAttribute('aria-expanded', 'true'); active = -1;
    }
    function loadRecent() {
        var url = wrap.getAttribute('data-recent-url');
        if (!url) { return; }
        var my = ++seq;
        fetch(url, {credentials: 'same-origin', headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'}})
            .then(function (r) { if (!r.ok) { throw new Error(r.status); } return r.json(); })
            .then(function (d) { if (my === seq && document.activeElement === input && input.value.trim() === '') { showRecent(d); } })
            .catch(function () { if (my === seq) { hide(); } });
    }
    function load() {
        var q = input.value.trim();
        if (q === '') { loadRecent(); return; }
        if (q.length < 2) { ++seq; hide(); return; }
        var params = new URLSearchParams(new FormData(form)); params.set('q', q);
        var my = ++seq;
        fetch(wrap.getAttribute('data-url') + '?' + params.toString(), {credentials: 'same-origin', headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'}})
            .then(function (r) { if (!r.ok) { throw new Error(r.status); } return r.json(); })
            .then(function (d) { if (my === seq && document.activeElement === input) { show(d); } })
            .catch(function () { if (my === seq) { hide(); } });
    }
    input.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(load, 250); });
    input.addEventListener('focus', function () { load(); });
    input.addEventListener('keydown', function (e) {
        var links = list.querySelectorAll('a[data-i]');
        if (e.key === 'Escape') { hide(); return; }
        if (list.hidden || !links.length) { return; }
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            active = (active + (e.key === 'ArrowDown' ? 1 : -1) + links.length) % links.length;
            links.forEach(function (a, i) { a.classList.toggle('active', i === active); });
            links[active].scrollIntoView({block: 'nearest'});
        } else if (e.key === 'Enter' && active >= 0) { e.preventDefault(); window.location.href = links[active].href; }
    });
    document.addEventListener('click', function (e) { if (!wrap.contains(e.target)) { hide(); } });
})();
