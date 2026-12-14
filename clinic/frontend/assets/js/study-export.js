// Вкладка «Выгрузка для описания» карточки пациента (study-export/_list.php): галочка «все» и кнопка «Выгрузить для описания»
// активна, когда что-то отмечено. Делегированные обработчики: вкладка может перерисоваться.
(function () {
  function sync() {
    var btn = document.getElementById('se-submit'), all = document.getElementById('se-all');
    if (!btn) { return; }
    var rows = Array.prototype.slice.call(document.querySelectorAll('.se-row')), n = rows.filter(function (r) { return r.checked; }).length;
    btn.disabled = n === 0;
    if (all) { all.checked = n > 0 && n === rows.length; all.indeterminate = n > 0 && n < rows.length; }
  }
  document.addEventListener('change', function (e) {
    var t = e.target;
    if (t.id === 'se-all') {
      document.querySelectorAll('.se-row').forEach(function (r) { r.checked = t.checked; });
      sync();
    } else if (t.classList && t.classList.contains('se-row')) {
      sync();
    }
  });
  sync();
})();
