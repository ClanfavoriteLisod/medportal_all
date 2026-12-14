// Форма подразделения: подсказка строки подключения и кодировка по умолчанию для выбранного типа МИС.
// Подключается из branch/form.php через ViewScript::js().
// Параметры страницы (PHP → window.pageConfig[имя файла]):
//   hints — типы МИС → {dsn, charset}
//   isNew — создаётся новое подразделение (кодировка подставляется)
(function () {
  var cfg = (window.pageConfig || {})['branch-form'] || {};
    var hints = cfg.hints || {};
    var type = document.getElementById("branch-mis_type");
    var hint = document.getElementById("dsn-hint");
    var charset = document.getElementById("branch-mis_charset");
    function show() { var h = hints[type.value]; hint.textContent = h ? "Пример: " + h.dsn : "Источник не используется."; }
    type.addEventListener("change", function () {
        show();
        var h = hints[type.value];
        if (h && cfg.isNew) { charset.value = h.charset; }
    });
    show();
})();
