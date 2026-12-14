// Живые обновления (SSE) для страниц мед.администратора: подключение к хабу событий, переподключение, запасной опрос остаётся на странице.
// Использование:
//   var live = Live.connect({ticketUrl: '…', topics: ['study:5:1.2.3'], onUpdate: function (msg) {…}, onState: function (state) {…}});
//   live.setTopics([...]);  live.close();
// Состояния onState: 'live' — поток открыт; 'down' — оборвался, идёт переподключение (страница должна опрашивать сама); 'off' — живые обновления
// выключены или недоступны (не пытаемся снова). Билет на каждое подключение берётся новый (он одноразовый, живёт минуту).
(function () {
  function token() {
    var t = document.querySelector('meta[name="csrf-token"]'), p = document.querySelector('meta[name="csrf-param"]');
    return t && p ? {param: p.getAttribute('content'), value: t.getAttribute('content')} : null;
  }
  function connect(opts) {
    var topics = opts.topics || [], abort = null, timer = null, closed = false, off = false, delay = 3000, hiddenTimer = null, restart = false, seen = 0, hiddenAt = 0;
    function state(s) { if (opts.onState) { opts.onState(s); } }
    function ticket() {
      var body = new URLSearchParams(), c = token();
      topics.forEach(function (t) { body.append('topics[]', t); });
      if (c) { body.append(c.param, c.value); }
      return fetch(opts.ticketUrl, {method: 'POST', credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}, body: body}).then(function (r) {
        if (!r.ok) { throw new Error('ticket ' + r.status); }
        return r.json();
      });
    }
    function handle(block) {
      var ev = 'message', data = [];
      block.split('\n').forEach(function (line) {
        if (line.indexOf('event:') === 0) { ev = line.slice(6).trim(); } else if (line.indexOf('data:') === 0) { data.push(line.slice(5).replace(/^ /, '')); }
      });
      if (ev === 'update' && data.length && opts.onUpdate) {
        try { opts.onUpdate(JSON.parse(data.join('\n'))); } catch (e) { /* битое событие пропускаем */ }
      }
    }
    function run() {
      if (closed || off || timer) { return; }
      if (topics.length === 0 || document.hidden) { return; }
      abort = new AbortController();
      var mine = abort;
      ticket().then(function (t) {
        if (t.enabled === false) { off = true; state('off'); throw new Error('off'); }
        return fetch(t.path + '?ticket=' + encodeURIComponent(t.ticket), {credentials: 'omit', cache: 'no-store', signal: mine.signal, headers: {'Accept': 'text/event-stream'}});
      }).then(function (r) {
        if (!r.ok || !r.body) { throw new Error('stream ' + r.status); }
        delay = 3000;
        seen = Date.now();
        state('live');
        var reader = r.body.getReader(), dec = new TextDecoder(), buf = '';
        function pump() {
          return reader.read().then(function (x) {
            if (x.done) { return; }
            seen = Date.now(); // хаб шлёт «: ping» раз в 15 с — по этой отметке видно, что поток жив
            buf += dec.decode(x.value, {stream: true});
            var i;
            while ((i = buf.indexOf('\n\n')) >= 0) { handle(buf.slice(0, i)); buf = buf.slice(i + 2); }
            return pump();
          });
        }
        return pump();
      }).catch(function (e) {
        if (e && e.message === 'off') { return; }
      }).then(function () {
        if (closed || off) { return; }
        abort = null;
        if (restart) { restart = false; run(); return; }
        state('down');
        timer = setTimeout(function () { timer = null; run(); }, delay);
        delay = Math.min(delay * 2, 30000);
      });
    }
    // скрытая вкладка поток не держит: через минуту закрываем, при возврате открываем снова
    // вернулись после 10 с и больше — поток открываем заново: хаб пришлёт свежее состояние (в фоне браузер мог поток придержать)
    document.addEventListener('visibilitychange', function () {
      if (document.hidden) {
        hiddenAt = Date.now();
        hiddenTimer = setTimeout(function () { if (abort) { abort.abort(); } }, 60000);
      } else {
        clearTimeout(hiddenTimer);
        if (abort && Date.now() - hiddenAt >= 10000) { restart = true; abort.abort(); }
        else if (!abort && !timer) { run(); }
      }
    });
    // поток «завис» (связь оборвалась без закрытия, пингов нет 45 с) — переподключиться
    setInterval(function () {
      if (abort && !document.hidden && seen && Date.now() - seen > 45000) { restart = true; abort.abort(); }
    }, 10000);
    run();
    return {
      setTopics: function (next) {
        if (next.join('|') === topics.join('|')) { return; }
        topics = next;
        if (abort) { restart = true; abort.abort(); } else { run(); }
      },
      close: function () { closed = true; clearTimeout(timer); if (abort) { abort.abort(); } }
    };
  }
  window.Live = {connect: connect};
})();
