// Поле телефона пациента (data-phone-ua): номер Украины сразу приводится к виду +380XXXXXXXXX во время ввода.
// 0501234567 → +380501234567, 380501234567 → +380501234567, 80501234567 → +380501234567, 501234567 → +380501234567;
// лишнее (пробелы, скобки, дефисы, буквы) убирается, длина — не больше 13 символов. Пустая заготовка «+38»/«+380» при уходе из поля очищается.
(function () {
  function format(v) {
    var d = String(v).replace(/\D/g, '');
    if (d === '') { return String(v).indexOf('+') === 0 ? '+' : ''; }
    if (d.charAt(0) === '3') {
      // уже с кодом страны (380…) или его начало («3», «38») — как есть
    } else if (d.indexOf('80') === 0) {
      d = '3' + d;
    } else if (d.charAt(0) === '0') {
      d = '38' + d;
    } else {
      d = '380' + d;
    }
    return ('+' + d).slice(0, 13);
  }
  document.querySelectorAll('input[data-phone-ua]').forEach(function (el) {
    el.addEventListener('input', function () {
      var f = format(el.value);
      if (f !== el.value) { el.value = f; el.setSelectionRange(f.length, f.length); }
    });
    el.addEventListener('blur', function () {
      if (el.value === '+' || el.value === '+3' || el.value === '+38' || el.value === '+380') {
        el.value = '';
        el.dispatchEvent(new Event('change', {bubbles: true}));
      }
    });
  });
})();
