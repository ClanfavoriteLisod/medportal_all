// Ход по шагам (исследование, видео, выгрузка) из данных живых обновлений — та же разметка, что шаблон patient/_study-steps
// (содержимое блока [data-pv-live]). PvSteps.html(pipeline); подписи («Всего», «идёт»…) — на языке страницы.
(function () {
  'use strict';
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;'}[c]; }); }
  var tx = ((window.pageConfig || {})['steps-render'] || {}).i18n || {}; // переводы подписей этого файла (ScriptI18nHooks находит их в тексте файла)
  function mt(k) { return Object.prototype.hasOwnProperty.call(tx, k) ? tx[k] : k; }
  function html(p) {
    var bs = p.state, h = '', act = bs === 'active' || bs === 'wait';
    if (act) {
      h += '<div class="pv-barcap"><span>' + esc(mt('Всего')) + '</span><span>' + p.percent + '%</span></div>' +
        '<div class="progress pv-bar mb-2" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' + p.percent + '"><div class="progress-bar progress-bar-striped ' +
        (bs === 'active' ? 'bg-primary progress-bar-animated' : 'bg-info') + '" style="width: ' + Math.max(p.percent, 2) + '%"></div></div>';
    }
    h += '<ol class="pv-steps list-unstyled mb-1">';
    p.steps.forEach(function (st, i) {
      // идущих шагов может быть несколько — полоса и проценты у того, что в current (index), у остальных — пояснение
      var cur = st.state === 'active' && p.current && (p.current.index == null || p.current.index === i) ? p.current : null, note = '';
      var own = !cur && st.state === 'active' && st.percent != null ? st.percent : null; // у каждого идущего шага своя полоса
      if (cur) { note = (cur.count ? cur.count + ' · ' : '') + (cur.percent !== null ? cur.percent + '%' : mt('идёт')); }
      else if (own !== null) { note = (st.note ? st.note + ' · ' : '') + own + '%'; }
      else if (st.state === 'active') { note = st.note || mt('идёт'); }
      else if (st.state === 'done') { note = st.note || mt('готово'); } else if (st.state === 'error') { note = st.note || mt('ошибка'); } else if (st.state === 'wait') { note = st.note || mt('ожидает'); }
      h += '<li class="pv-step pv-step-' + esc(st.state) + '"><span class="pv-mark">' + (st.state === 'done' ? '✓' : st.state === 'error' ? '✗' : (i + 1)) + '</span><div class="pv-step-body"><div class="pv-step-line">' +
        '<span class="pv-step-name">' + esc(cur ? cur.name : st.name) + '</span><span class="pv-step-note">' + esc(note) + '</span></div>';
      if (cur) {
        h += '<div class="progress pv-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100"><div class="progress-bar bg-success progress-bar-striped progress-bar-animated" style="width: ' +
          (cur.percent !== null ? Math.max(cur.percent, 2) : 100) + '%"></div></div>';
      } else if (own !== null) {
        h += '<div class="progress pv-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100"><div class="progress-bar bg-success progress-bar-striped progress-bar-animated" style="width: ' + Math.max(own, 2) + '%"></div></div>';
      }
      (st.items || []).forEach(function (x) { // ход по исследованиям — маленькая полоса у каждого
        var mark = x.state === 'done' ? '✓' : x.state === 'error' ? '✗' : x.state === 'active' ? (x.percent || 0) + '%' : mt('ожидает');
        var cls = x.state === 'done' ? 'bg-success' : x.state === 'error' ? 'bg-danger' : 'bg-success progress-bar-striped progress-bar-animated';
        h += '<div class="pv-isub"><div class="pv-isub-line"><span>' + esc(x.label) + '</span><span>' + esc(mark) + '</span></div>' +
          '<div class="progress pv-bar pv-bar-sub"><div class="progress-bar ' + cls + '" style="width: ' + (x.state === 'wait' ? 0 : Math.max(x.percent || 0, 2)) + '%"></div></div></div>';
      });
      h += '</div></li>';
    });
    h += '</ol>';
    if (bs === 'wait') { h += '<div class="small mt-1 text-muted">' + esc(p.waiting || p.overall) + '</div>'; }
    return h;
  }
  function running(s) { return s === 'active' || s === 'wait'; }
  window.PvSteps = {html: html, running: running};
})();
