// Колокольчик в шапке: число непрочитанных уведомлений. Живые обновления (live.js, тема inbox:<ИД сотрудника>) — сразу;
// потока нет (выключен, оборвался) — раз в минуту спрашивает сервер.
(function () {
    var cfg = (window.pageConfig || {})['bell'] || {};
    var badge = document.getElementById('fe-bell-n');
    if (!badge || !cfg.url) { return; }
    var liveOn = false;
    function show(n) {
        badge.textContent = n > 99 ? '99+' : String(n);
        badge.hidden = !(n > 0);
    }
    function poll() {
        if (document.hidden || liveOn) { return; }
        fetch(cfg.url, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (j) { if (j && typeof j.unread === 'number') { show(j.unread); } })
            .catch(function () {});
    }
    if (cfg.liveUrl && cfg.uid && window.Live) {
        window.Live.connect({
            ticketUrl: cfg.liveUrl, topics: ['inbox:' + cfg.uid],
            onUpdate: function (msg) { if (msg.data && typeof msg.data.unread === 'number') { show(msg.data.unread); } },
            onState: function (s) { liveOn = s === 'live'; }
        });
    }
    setInterval(poll, 60000);
    document.addEventListener('visibilitychange', poll);
})();
