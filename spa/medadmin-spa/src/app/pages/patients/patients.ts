import { Component, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { Api, errText } from '../../core/api';
import { Auth } from '../../core/auth';
import { PatientFilters, PatientRow, Recent, Suggestion } from '../../core/models';
import { Toasts } from '../../core/toast';
import { MisDatePipe } from '../../core/format';
import { TPipe } from '../../core/t.pipe';

/** Список пациентов с поиском (те же фильтры, что в кабинете). Состояние фильтров — в адресе страницы. */
@Component({
  selector: 'app-patients',
  imports: [FormsModule, RouterLink, MisDatePipe, TPipe],
  templateUrl: './patients.html',
})
export class PatientsPage {
  auth = inject(Auth);
  private api = inject(Api);
  private route = inject(ActivatedRoute);
  private router = inject(Router);
  private toasts = inject(Toasts);

  q = '';
  admin = 'all';
  adminId = '';
  branch = '';
  filters = signal<PatientFilters>({ branches: [], admins: [] });
  deceased = false;
  cabinet = false;
  test = false;
  rows = signal<PatientRow[]>([]);
  total = signal(0);
  page = signal(1);
  pages = signal(1);
  loading = signal(false);
  hints = signal<Suggestion[]>([]);
  recent = signal<Recent[]>([]);
  hintsTotal = signal(0);
  open = signal(false);
  active = signal(-1);
  private hintTimer: ReturnType<typeof setTimeout> | null = null;
  private hintSeq = 0;

  constructor() {
    this.route.queryParamMap.pipe(takeUntilDestroyed()).subscribe((m) => {
      this.q = m.get('q') ?? '';
      this.admin = m.get('admin') ?? 'all';
      this.adminId = m.get('adminId') ?? '';
      this.branch = m.get('branch') ?? '';
      this.deceased = m.get('deceased') === '1';
      this.cabinet = m.get('cabinet') === '1';
      this.test = m.get('test') === '1';
      void this.load(Number(m.get('page') ?? 1) || 1);
    });
    void this.api.get<PatientFilters>('/patients/filters').then((r) => this.filters.set(r.data)).catch(() => undefined); // списки фильтров: без них форма работает, выбрать только нечего
  }

  search(): void {
    this.open.set(false);
    this.nav(1);
  }

  /** Ввод в поле поиска: подсказки по тем же фильтрам, от 2 знаков, с задержкой, чтобы не слать запрос на каждую букву. */
  typed(value: string): void {
    this.q = value;
    this.active.set(-1);
    if (this.hintTimer) { clearTimeout(this.hintTimer); }
    if (value.trim() === '') {
      void this.showRecent();
      return;
    }
    if (value.trim().length < 2) {
      ++this.hintSeq;
      this.hints.set([]);
      this.recent.set([]);
      this.open.set(false);
      return;
    }
    this.recent.set([]);
    this.hintTimer = setTimeout(() => { void this.loadHints(value.trim()); }, 250);
  }

  /** Фокус в поле: пустое поле — 5 последних открытых пациентов, иначе снова показываем подсказки поиска. */
  focused(): void {
    if (this.q.trim() === '') { void this.showRecent(); } else if (this.hints().length) { this.open.set(true); }
  }

  /** Количество строк открытого списка (недавние или подсказки поиска). */
  private rowsCount(): number { return this.recent().length || this.hints().length; }

  /** Время открытия карточки для строки «Открыт …». */
  openedAt(ts: number): string {
    const d = new Date(ts * 1000), p = (n: number) => String(n).padStart(2, '0');
    return `${p(d.getDate())}.${p(d.getMonth() + 1)} ${p(d.getHours())}:${p(d.getMinutes())}`;
  }

  private async showRecent(): Promise<void> {
    const seq = ++this.hintSeq;
    this.hints.set([]);
    try {
      const r = await this.api.get<Recent[]>('/patients/recent', { limit: 5 });
      if (seq !== this.hintSeq || this.q.trim() !== '') { return; }
      this.recent.set(r.data);
      this.open.set(r.data.length > 0);
    } catch {
      this.recent.set([]);
    }
  }

  key(e: KeyboardEvent): void {
    const n = this.rowsCount();
    if (e.key === 'Escape') { this.open.set(false); return; }
    if (!this.open() || n === 0) { return; }
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      e.preventDefault();
      this.active.update((i) => (e.key === 'ArrowDown' ? (i + 1) % n : (i - 1 + n) % n));
    } else if (e.key === 'Enter' && this.active() >= 0) {
      e.preventDefault();
      const id = this.recent().length ? this.recent()[this.active()].id : this.hints()[this.active()].id;
      void this.router.navigate(['/patients', id]);
    }
  }

  /** Список закрывается с задержкой: клик по подсказке должен успеть сработать до потери фокуса полем. */
  hideLater(): void { setTimeout(() => this.open.set(false), 150); }

  private async loadHints(q: string): Promise<void> {
    const seq = ++this.hintSeq;
    try {
      const r = await this.api.get<Suggestion[]>('/patients/suggest', { q, admin: this.admin, adminId: this.adminId, branch: this.branch, deceased: this.deceased, test: this.test, cabinet: this.cabinet });
      if (seq !== this.hintSeq) { return; } // пришёл ответ на уже устаревший ввод
      this.hints.set(r.data);
      this.hintsTotal.set(r.meta['total'] ?? r.data.length);
      this.open.set(r.data.length > 0);
    } catch {
      this.hints.set([]); // подсказки — удобство: сбой не мешает искать кнопкой
    }
  }
  go(page: number): void { this.nav(page); }

  private nav(page: number): void {
    void this.router.navigate([], { queryParams: { q: this.q || null, admin: this.admin, adminId: this.adminId || null, branch: this.branch || null, deceased: this.deceased ? 1 : null, test: this.test ? 1 : null, cabinet: this.cabinet ? 1 : null, page: page > 1 ? page : null } });
  }

  private async load(page: number): Promise<void> {
    this.loading.set(true);
    try {
      const r = await this.api.get<PatientRow[]>('/patients', { q: this.q, admin: this.admin, adminId: this.adminId, branch: this.branch, deceased: this.deceased, test: this.test, cabinet: this.cabinet, page, per_page: 30 });
      this.rows.set(r.data);
      this.total.set(r.meta['total'] ?? 0);
      this.page.set(r.meta['page'] ?? 1);
      this.pages.set(Math.max(1, r.meta['pages'] ?? 1));
    } catch (e) {
      this.toasts.error(errText(e));
    } finally {
      this.loading.set(false);
    }
  }
}
