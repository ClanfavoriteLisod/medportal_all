// @ts-nocheck
// Календарь для полей даты (input[type=date]): окно в стиле интерфейса вместо встроенного окна браузера.
// Поле остаётся обычным input[type=date]: значение, события input/change и ngModel работают как раньше.
import { tr } from './i18n';

let installed = false;

export function installDatepicker(): void {
  if (installed) { return; }
  installed = true;
  const LABEL = { today: () => tr('Сегодня'), clear: () => tr('Очистить') };
  // Календарь в стиле интерфейса вместо встроенного окна браузера. Поле остаётся обычным input[type=date]:
  // значение, события input/change и привязки страницы работают как раньше, меняется только окно выбора даты.
  let pop = null, target = null, view = null;
  function pad(n) { return (n < 10 ? '0' : '') + n; }
  function iso(y, m, d) { return y + '-' + pad(m + 1) + '-' + pad(d); }
  function parse(v) { let r = /^(\d{4})-(\d{2})-(\d{2})$/.exec(v || ''); return r ? { y: +r[1], m: +r[2] - 1, d: +r[3] } : null; }
  function lang() { return document.documentElement.lang || 'ru'; }
  function cap(s) { return s.charAt(0).toUpperCase() + s.slice(1); }
  function el(tag, cls, text) { let e = document.createElement(tag); if (cls) { e.className = cls; } if (text !== undefined) { e.textContent = text; } return e; }
  function close() { if (pop) { pop.remove(); pop = null; target = null; } }
  function setValue(v) {
    target.value = v;
    ['input', 'change'].forEach(function (t) { target.dispatchEvent(new Event(t, { bubbles: true })); });
  }
  function render() {
    let l = lang(), cur = parse(target.value), now = new Date(), todayIso = iso(now.getFullYear(), now.getMonth(), now.getDate());
    pop.textContent = '';
    let head = el('div', 'ma-dp-head');
    let prev = el('button', 'ma-dp-nav', '‹'); prev.type = 'button'; prev.setAttribute('data-dp-nav', '-1');
    let next = el('button', 'ma-dp-nav', '›'); next.type = 'button'; next.setAttribute('data-dp-nav', '1');
    head.appendChild(prev);
    head.appendChild(el('div', 'ma-dp-title', cap(new Intl.DateTimeFormat(l, { month: 'long', year: 'numeric' }).format(new Date(view.y, view.m, 1)))));
    head.appendChild(next);
    pop.appendChild(head);
    let grid = el('div', 'ma-dp-grid'), i;
    for (i = 0; i < 7; i++) { grid.appendChild(el('div', 'ma-dp-wd', new Intl.DateTimeFormat(l, { weekday: 'short' }).format(new Date(2024, 0, 1 + i)))); }
    let offset = (new Date(view.y, view.m, 1).getDay() + 6) % 7;
    for (i = 0; i < 42; i++) {
      let d = new Date(view.y, view.m, 1 - offset + i), v = iso(d.getFullYear(), d.getMonth(), d.getDate());
      let b = el('button', 'ma-dp-day' + (d.getMonth() !== view.m ? ' ma-dp-out' : '') + (v === todayIso ? ' ma-dp-today' : '') + (cur && v === iso(cur.y, cur.m, cur.d) ? ' ma-dp-sel' : ''), String(d.getDate()));
      b.type = 'button'; b.setAttribute('data-dp-day', v);
      grid.appendChild(b);
    }
    pop.appendChild(grid);
    let foot = el('div', 'ma-dp-foot');
    let clr = el('button', 'ma-dp-link', LABEL.clear()); clr.type = 'button'; clr.setAttribute('data-dp-day', '');
    let tod = el('button', 'ma-dp-link', LABEL.today()); tod.type = 'button'; tod.setAttribute('data-dp-day', todayIso);
    foot.appendChild(clr); foot.appendChild(tod);
    pop.appendChild(foot);
  }
  function place() {
    let r = target.getBoundingClientRect(), w = pop.offsetWidth, h = pop.offsetHeight;
    let left = Math.min(Math.max(8, r.left), window.innerWidth - w - 8);
    let top = r.bottom + 6;
    if (top + h > window.innerHeight - 8 && r.top - h - 6 > 8) { top = r.top - h - 6; }
    pop.style.left = (left + window.scrollX) + 'px';
    pop.style.top = (top + window.scrollY) + 'px';
  }
  function open(input) {
    close();
    target = input;
    let cur = parse(input.value), now = new Date();
    view = cur ? { y: cur.y, m: cur.m } : { y: now.getFullYear(), m: now.getMonth() };
    pop = el('div', 'ma-dp');
    pop.setAttribute('role', 'dialog');
    document.body.appendChild(pop);
    render();
    place();
  }
  document.addEventListener('click', (e: any) => {
    let t = e.target;
    if (!t || !t.closest) { return; }
    let inp = t.closest('input[type="date"]');
    if (inp && !inp.disabled && !inp.readOnly) { if (target !== inp) { open(inp); } return; }
    if (!pop) { return; }
    let nav = t.closest('[data-dp-nav]'), day = t.closest('[data-dp-day]');
    if (nav && pop.contains(nav)) {
      view.m += +nav.getAttribute('data-dp-nav');
      if (view.m < 0) { view.m = 11; view.y--; } else if (view.m > 11) { view.m = 0; view.y++; }
      render();
      return;
    }
    if (day && pop.contains(day)) { setValue(day.getAttribute('data-dp-day')); close(); return; }
    if (!pop.contains(t)) { close(); }
  });
  document.addEventListener('input', (e: any) => {
    if (pop && e.target === target) { let c = parse(target.value); if (c) { view = { y: c.y, m: c.m }; render(); place(); } }
  });
  document.addEventListener('keydown', (e: any) => { if (pop && (e.key === 'Escape' || e.key === 'Tab')) { close(); } });
  window.addEventListener('resize', close);
}
