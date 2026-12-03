// Окно «Кабинет пациента» перед публикацией (подтвердить исследование, опубликовать документ / видео, загрузить с «показать пациенту»).
// Форма с атрибутом data-cabinet-gate (CabinetAuto::formAttrs) — у пациента кабинет удалён или он против портала: без ответа сотрудника
// сервер ничего не публикует и не ставит в очередь. «Создать кабинет заново / Снять отметку и опубликовать» — форма уходит с cabinet=create,
// «Отмена» — форма не отправляется. checked=true — спрашивать, только если в форме отмечено «показать пациенту» (name=publish).
(function () {
  var cfg = (window.pageConfig || {})['cabinet-gate'] || {};
  var modal = null, pending = null;

  function build() {
    var m = document.createElement('div');
    m.className = 'modal fade';
    m.tabIndex = -1;
    m.innerHTML = '<div class="modal-dialog"><div class="modal-content">'
      + '<div class="modal-header py-2"><h5 class="modal-title"></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>'
      + '<div class="modal-body"><p class="mb-0"></p></div>'
      + '<div class="modal-footer py-2"><button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal"></button>'
      + '<button type="button" class="btn btn-primary btn-sm" data-ok="1"></button></div></div></div>';
    m.querySelector('[data-bs-dismiss="modal"].btn-outline-secondary').textContent = cfg.cancel || 'Отмена';
    m.querySelector('[data-ok]').addEventListener('click', function () {
      if (!pending) { return; }
      var f = pending; pending = null;
      var h = document.createElement('input');
      h.type = 'hidden'; h.name = 'cabinet'; h.value = 'create';
      f.appendChild(h);
      f.dataset.cabinetAnswered = '1';
      window.bootstrap.Modal.getOrCreateInstance(m).hide();
      HTMLFormElement.prototype.submit.call(f);
    });
    document.body.appendChild(m);
    return m;
  }

  document.addEventListener('submit', function (e) {
    var f = e.target;
    if (!(f instanceof HTMLFormElement) || !f.dataset.cabinetGate || f.dataset.cabinetAnswered === '1') { return; }
    var g;
    try { g = JSON.parse(f.dataset.cabinetGate); } catch (err) { return; }
    if (g.checked) {
      var box = f.querySelector('input[type="checkbox"][name="publish"]');
      if (!box || !box.checked) { return; } // загрузка без «показать пациенту» — спрашивать не о чем
    }
    if (!window.bootstrap || !window.bootstrap.Modal) { // без bootstrap — простой вопрос
      if (!window.confirm(g.title + '\n\n' + g.text)) { e.preventDefault(); return; }
      var h = document.createElement('input'); h.type = 'hidden'; h.name = 'cabinet'; h.value = 'create'; f.appendChild(h);
      return;
    }
    e.preventDefault();
    e.stopImmediatePropagation();
    modal = modal || build();
    modal.querySelector('.modal-title').textContent = g.title;
    modal.querySelector('.modal-body p').textContent = g.text;
    modal.querySelector('[data-ok]').textContent = g.ok;
    modal.querySelector('[data-ok]').className = 'btn btn-sm ' + (g.state === 'refused' ? 'btn-danger' : 'btn-primary');
    pending = f;
    window.bootstrap.Modal.getOrCreateInstance(modal).show();
  }, true);
})();
