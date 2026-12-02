// Форма профиля хранилища: показывает поля выбранного драйвера (S3 или локальный каталог).
// Подключается из storage/form.php через ViewScript::js().
(function () {
    var d = document.getElementById('sp-driver'), s3 = document.getElementById('sp-s3'), r2 = document.getElementById('sp-r2'), l = document.getElementById('sp-local');
    function show(box, on) { box.style.display = on ? '' : 'none'; box.querySelectorAll('input,select').forEach(function (i) { i.disabled = !on; }); }
    function sync() { show(s3, d.value === 's3'); show(r2, d.value === 'r2'); show(l, d.value === 'local'); }
    d.addEventListener('change', sync); sync();
})();
