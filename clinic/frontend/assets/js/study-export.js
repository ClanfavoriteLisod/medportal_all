// Вкладка «Выгрузка для описания» карточки пациента (study-export/_list.php): галочка «все» и кнопка «Выгрузить для описания»
// активна, когда что-то отмечено; «Документы для врача» (если включено) — сами отмечаются документы, прикреплённые к отмеченным
// исследованиям (data-studies), снимаются, когда их исследования сняты и сотрудник отметку не трогал. Делегированные обработчики: вкладка может перерисоваться.
(function () {
  function sync() {
    var btn = document.getElementById('se-submit'), all = document.getElementById('se-all');
    if (!btn) { return; }
    var rows = Array.prototype.slice.call(document.querySelectorAll('.se-row')), n = rows.filter(function (r) { return r.checked; }).length;
    btn.disabled = n === 0;
    if (all) { all.checked = n > 0 && n === rows.length; all.indeterminate = n > 0 && n < rows.length; }
  }
  function autoDocs() {
    var box = document.getElementById('se-docs');
    if (!box || box.dataset.auto !== '1') { return; }
    var on = {};
    document.querySelectorAll('.se-row').forEach(function (r) { if (r.checked) { on[r.value] = true; } });
    box.querySelectorAll('.se-doc').forEach(function (d) {
      if (d.dataset.manual === '1') { return; }
      var studies = [];
      try { studies = JSON.parse(d.dataset.studies || '[]'); } catch (x) { studies = []; }
      d.checked = studies.some(function (u) { return on[u]; });
    });
  }
  document.addEventListener('change', function (e) {
    var t = e.target;
    if (t.id === 'se-all') {
      document.querySelectorAll('.se-row').forEach(function (r) { r.checked = t.checked; });
      autoDocs();
      sync();
    } else if (t.classList && t.classList.contains('se-row')) {
      autoDocs();
      sync();
    } else if (t.classList && t.classList.contains('se-doc')) {
      t.dataset.manual = '1';
    }
  });
  sync();
})();
