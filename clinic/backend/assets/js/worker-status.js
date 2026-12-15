// Страница «Воркеры и очереди»: живое обновление доски (SSE-хаб, тема workers:board) и окно истории заданий (обновляется вместе с доской).
// Пока поток открыт, страница ничего не опрашивает: хаб присылает версию доски (rev), и только когда она сменилась, подгружается свежая разметка;
// числа последнего прохода воркеров подставляются на месте, подписи «5 с назад» пересчитываются локально раз в секунду.
// Опроса по таймеру нет: если хаб недоступен или поток оборвался, страница показывает это и обновляется кнопкой «Обновить сейчас»
// (поток переподключается сам, и при возврате первое сообщение сверяет страницу с сервером).
// Строки воркеров раскрываются (details): их состояние и «копировать» у команд — здесь же.
// Подключается из worker-status/index.php через ViewScript::js() (вместе с live.js).
(function () {
    var board = document.getElementById('ws-board'), url = board.getAttribute('data-url'), stateEl = document.getElementById('ws-state'), atEl = document.getElementById('ws-at'),
        errEl = document.getElementById('ws-err'), nowBtn = document.getElementById('ws-now');
    var busy = false, last = board.innerHTML, fails = 0, liveOn = false, lastRev = null, debounce = null, skew = 0;
    skew = (parseInt(board.getAttribute('data-now'), 10) || 0) - Math.floor(Date.now() / 1000); // разница часов сервера и браузера
    function badge(cls, text) { stateEl.className = 'badge text-bg-' + cls; stateEl.textContent = text; }
    // «5 с назад» как в WorkerState::ago(): метки .ws-ago несут время события, пересчёт — на странице
    function agoText(d, trim) {
        var t = d < 90 ? d + ' с' : d < 5400 ? Math.round(d / 60) + ' мин' : d < 172800 ? Math.round(d / 3600) + ' ч' : Math.round(d / 86400) + ' дн';
        return trim ? t : t + ' назад';
    }
    function tickAgo() {
        var now = Math.floor(Date.now() / 1000) + skew;
        Array.prototype.forEach.call(document.querySelectorAll('.ws-ago'), function (el) {
            var ts = parseInt(el.getAttribute('data-ts'), 10);
            if (ts) { var s = agoText(Math.max(0, now - ts), el.getAttribute('data-trim') === '1'); if (el.textContent !== s) { el.textContent = s; } }
        });
    }
    setInterval(tickAgo, 1000);
    // числа последнего прохода воркеров меняются каждый проход — подставляем в ячейку, не перечитывая доску
    function patchTicks(ticks) {
        Object.keys(ticks || {}).forEach(function (name) {
            var cell = board.querySelector('[data-ws-tick="' + name + '"]'), t = ticks[name];
            if (!cell) { return; }
            var ago = cell.querySelector('.ws-ago'), cnt = cell.querySelector('.ws-ticks');
            if (ago && t[0]) { ago.setAttribute('data-ts', t[0]); }
            if (cnt) { cnt.textContent = 'проходов ' + t[1] + (t[2] ? ', с ошибкой ' + t[2] : ''); }
        });
        tickAgo();
    }
    function onLive(msg) {
        var d = msg && msg.data;
        if (!d) { return; }
        patchTicks(d.ticks);
        if (d.rev !== lastRev) { // первое сообщение сверяет страницу с сервером, дальше — только при изменениях
            lastRev = d.rev;
            clearTimeout(debounce);
            debounce = setTimeout(function () { busy = false; load(); }, 250);
        }
        errEl.hidden = true; badge('success', 'живое обновление');
    }
    function onLiveState(s) {
        liveOn = s === 'live';
        if (liveOn) { badge('success', 'живое обновление'); return; }
        badge('warning', 'нет связи с хабом живых обновлений (воркер live-hub?), переподключаюсь; данные могли устареть');
    }
    function load() {
        if (busy) { return; }
        if (document.hidden) { badge('secondary', 'вкладка скрыта'); return; } // в фоне не нагружаем сервер
        busy = true;
        fetch(url, {credentials: 'same-origin', cache: 'no-store', headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'}})
            .then(function (r) { if (!r.ok || (r.headers.get('content-type') || '').indexOf('json') < 0) { throw new Error(r.status === 403 || r.redirected ? 'сессия истекла: обновите страницу' : 'сервер ответил ошибкой ' + r.status); } return r.json(); })
            .then(function (d) {
                if (d.html !== last) { board.innerHTML = d.html; last = d.html; keepOpen(); }
                if (d.now) { skew = d.now - Math.floor(Date.now() / 1000); }
                if (dlg.open) { loadHist(); } // окно истории обновляется вместе с доской: ход, состояния, новые задания
                atEl.textContent = d.at; errEl.hidden = true; fails = 0; badge(liveOn ? 'success' : 'secondary', liveOn ? 'живое обновление' : 'обновлено вручную'); tickAgo();
            })
            .catch(function (e) {
                fails++; errEl.hidden = false; errEl.textContent = (e && e.message ? e.message : 'нет связи с сервером') + (fails > 1 ? ' (попыток: ' + fails + ')' : '') + '; данные на экране могли устареть';
                badge('danger', 'нет связи');
            })
            .then(function () { busy = false; });
    }
    // кнопки в строках заданий: «Отменить», «Повторить», «Убрать» — POST и сразу свежая таблица
    function onAct(ev) {
        var b = ev.target.closest ? ev.target.closest('.ws-act') : null;
        if (!b || b.disabled) { return; }
        var ask = b.getAttribute('data-confirm');
        if (ask && !window.confirm(ask)) { return; }
        b.disabled = true;
        var body = new URLSearchParams();
        body.set('worker', b.getAttribute('data-worker')); body.set('id', b.getAttribute('data-id')); body.set('op', b.getAttribute('data-op'));
        fetch(board.getAttribute('data-job-url'), {method: 'POST', credentials: 'same-origin', headers: {'X-CSRF-Token': board.getAttribute('data-csrf'), 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'}, body: body})
            .then(function (r) { return r.json().catch(function () { return {ok: false, message: 'сервер ответил ошибкой ' + r.status}; }); })
            .then(function (d) {
                errEl.hidden = !!d.ok; errEl.textContent = d.ok ? '' : (d.message || 'не удалось');
                if (d.ok) { badge('success', d.message); }
                busy = false; load(); if (dlg.open) { loadHist(); }
            })
            .catch(function () { b.disabled = false; errEl.hidden = false; errEl.textContent = 'нет связи с сервером'; });
    }
    board.addEventListener('click', onAct);
    // раскрытые и свёрнутые оператором строки воркеров остаются такими при обновлении доски (по умолчанию «Требует внимания» раскрыт)
    var opened = {};
    board.addEventListener('toggle', function (ev) {
        var el = ev.target, n = el.getAttribute && el.getAttribute('data-ws-worker');
        if (n && !restoring) { opened[n] = el.open; }
    }, true);
    var restoring = false;
    function keepOpen() {
        restoring = true;
        Array.prototype.forEach.call(board.querySelectorAll('[data-ws-worker]'), function (el) {
            var n = el.getAttribute('data-ws-worker');
            if (Object.prototype.hasOwnProperty.call(opened, n) && el.open !== opened[n]) { el.open = opened[n]; }
        });
        setTimeout(function () { restoring = false; }, 0); // событие toggle приходит позже — не считаем его действием оператора
    }
    // «копировать» у команд: буфер обмена (на http — выделение текста команды)
    board.addEventListener('click', function (ev) {
        var b = ev.target.closest ? ev.target.closest('.ws-copy') : null;
        if (!b) { return; }
        ev.preventDefault();
        var text = b.getAttribute('data-copy'), done = function () { var t = b.textContent; b.textContent = 'скопировано'; setTimeout(function () { b.textContent = t; }, 1500); };
        if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(text).then(done, function () {}); return; }
        var code = b.parentNode.querySelector('code');
        if (code) { var r = document.createRange(); r.selectNodeContents(code); var sel = window.getSelection(); sel.removeAllRanges(); sel.addRange(r); try { document.execCommand('copy'); done(); } catch (e) {} }
    });
    nowBtn.addEventListener('click', function () { load(); });
    document.addEventListener('visibilitychange', function () { if (!document.hidden) { load(); } });
    // История заданий воркера: окно с постраничным списком и фильтром; кнопки «Отменить», «Повторить» работают и в нём
    var dlg = document.getElementById('ws-dialog'), dlgBody = document.getElementById('ws-dialog-body'), dlgTitle = document.getElementById('ws-dialog-title'),
        histUrl = board.getAttribute('data-history-url'), hist = {worker: '', filter: 'all', page: 1};
    function loadHist() {
        fetch(histUrl + (histUrl.indexOf('?') < 0 ? '?' : '&') + new URLSearchParams({worker: hist.worker, filter: hist.filter, page: hist.page}).toString(), {credentials: 'same-origin', cache: 'no-store', headers: {'X-Requested-With': 'XMLHttpRequest'}})
            .then(function (r) { if (!r.ok) { throw new Error(r.status); } return r.text(); })
            .then(function (html) {
                var top = dlgBody.scrollTop, dtop = dlg.scrollTop; // при живом обновлении не сбрасываем прокрутку
                dlgBody.innerHTML = html; dlgBody.scrollTop = top; dlg.scrollTop = dtop;
            })
            .catch(function () { dlgBody.innerHTML = '<p class="text-danger p-3 mb-0">Не удалось загрузить историю.</p>'; });
    }
    board.addEventListener('click', function (ev) {
        var b = ev.target.closest ? ev.target.closest('.ws-history') : null;
        if (!b) { return; }
        hist = {worker: b.getAttribute('data-worker'), filter: 'all', page: 1};
        dlgTitle.textContent = 'История: ' + b.getAttribute('data-title');
        dlgBody.innerHTML = '<p class="text-muted p-3 mb-0">Загрузка…</p>';
        dlg.showModal();
        loadHist();
    });
    dlgBody.addEventListener('click', function (ev) {
        var g = ev.target.closest ? ev.target.closest('.ws-hist-go') : null;
        if (g && !g.disabled) { hist.filter = g.getAttribute('data-filter'); hist.page = parseInt(g.getAttribute('data-page'), 10) || 1; loadHist(); return; }
        onAct(ev);
    });
    dlg.addEventListener('click', function (ev) { if (ev.target === dlg) { dlg.close(); } });
    document.getElementById('ws-dialog-close').addEventListener('click', function () { dlg.close(); });
    // живой поток: билет берётся на странице backend, дальше всё делает live.js (переподключение, скрытая вкладка)
    if (window.Live && board.getAttribute('data-ticket-url')) {
        Live.connect({ticketUrl: board.getAttribute('data-ticket-url'), topics: ['workers:board'], onUpdate: onLive, onState: onLiveState});
    }
    tickAgo();
})();
