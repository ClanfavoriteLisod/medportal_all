// Страница согласий: кнопка «Продовжити» доступна, когда отмечены все согласия.
// Подключается из consent/index.php через ViewScript::js().
(function () {
    var boxes = document.querySelectorAll('.consent-box'), go = document.getElementById('consent-go');
    function upd() { go.disabled = !Array.prototype.every.call(boxes, function (b) { return b.checked; }); }
    Array.prototype.forEach.call(boxes, function (b) { b.addEventListener('change', upd); });
    upd();
})();
