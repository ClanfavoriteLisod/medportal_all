// Всплывающие сообщения кабинета: flash-сообщения макета (success, warning, info, error) и danger-сообщения страниц показываются так же,
// как в SPA — плавающими карточками в правом нижнем углу (стили .ma-toasts — в общем medadmin.css). Успех исчезает через 5 с, ошибка — через 9 с.
(function () {
  'use strict';
  var alerts = document.querySelectorAll('.fe-main > .alert, .ma-flash');
  if (!alerts.length) { return; }
  var box = document.createElement('div');
  box.className = 'ma-toasts';
  box.setAttribute('aria-live', 'polite');
  document.body.appendChild(box);
  Array.prototype.forEach.call(alerts, function (a) {
    a.classList.add('alert-dismissible');
    var close = a.querySelector('.btn-close');
    if (!close) {
      close = document.createElement('button');
      close.type = 'button';
      close.className = 'btn-close';
      close.setAttribute('aria-label', 'Закрити');
      a.appendChild(close);
    }
    close.addEventListener('click', function () { a.remove(); });
    box.appendChild(a);
    setTimeout(function () { a.remove(); }, a.classList.contains('alert-danger') ? 9000 : 5000);
  });
})();
