// Поле телефона пациента в кабинете (data-phone-ua): код «+380» стоит перед полем и не стирается, в поле — 9 цифр номера.
// Ввод приводится сразу: 0501234567 → 501234567, вставка +380501234567 / 380501234567 / 80501234567 → 501234567;
// лишнее убирается, не больше 9 цифр. Полный номер собирает сервер (PhoneNumber::fromLocal). Те же правила — на портале (phone-input.js портала).
(function () {
  function local(v) {
    var d = String(v).replace(/\D/g, '');
    if (d.length > 9 && d.indexOf('380') === 0) { d = d.slice(3); }
    else if (d.length > 9 && d.indexOf('80') === 0) { d = d.slice(2); }
    if (d.charAt(0) === '0') { d = d.slice(1); }
    return d.slice(0, 9);
  }
  document.querySelectorAll('input[data-phone-ua]').forEach(function (el) {
    el.value = local(el.value);
    el.addEventListener('input', function () {
      var d = local(el.value);
      if (d !== el.value) { el.value = d; el.setSelectionRange(d.length, d.length); }
    });
  });
})();
