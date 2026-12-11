// Меню портала на узких экранах: кнопка открывает и закрывает навигацию.
// Подключается из layouts/main.php через ViewScript::js().
(function () {
    var b = document.getElementById('nav-toggle'), n = document.getElementById('portal-nav');
    if (!b || !n) { return; }
    b.addEventListener('click', function () { var o = n.classList.toggle('open'); b.setAttribute('aria-expanded', o ? 'true' : 'false'); });
})();
