// Колокольчик в шапке: раз в минуту спрашивает число непрочитанных уведомлений и обновляет значок.
(function () {
    var cfg = (window.pageConfig || {})['bell'] || {};
    var badge = document.getElementById('fe-bell-n');
    if (!badge || !cfg.url) { return; }
    function show(n) {
        badge.textContent = n > 99 ? '99+' : String(n);
        badge.hidden = !(n > 0);
    }
    function poll() {
        if (document.hidden) { return; }
        fetch(cfg.url, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (j) { if (j && typeof j.unread === 'number') { show(j.unread); } })
            .catch(function () {});
    }
    setInterval(poll, 60000);
    document.addEventListener('visibilitychange', poll);
})();
