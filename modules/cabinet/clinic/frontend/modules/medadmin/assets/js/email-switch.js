// Адреса для писем в карточке (вкладка «Кабинет на портале»): переключатель «Присылать письма» сразу показывает «да / нет»
// и приглушает строку; сохраняется кнопкой «Сохранить». Подключается из patient/_portal-contacts.php через ViewScript::js().
(function () {
  var cfg = (window.pageConfig || {})['email-switch'] || {};
  document.addEventListener('change', function (e) {
    var box = e.target;
    if (!(box instanceof HTMLInputElement) || box.name !== 'emails_on[]') { return; }
    var td = box.closest('td'), tr = box.closest('tr'), note = td && td.querySelector('[data-em-state]');
    if (note) {
      note.textContent = box.checked ? (cfg.yes || 'да') : (cfg.no || 'нет');
      note.classList.toggle('text-success', box.checked);
      note.classList.toggle('text-muted', !box.checked);
    }
    if (tr) { tr.classList.toggle('text-muted', !box.checked); }
  });
})();
