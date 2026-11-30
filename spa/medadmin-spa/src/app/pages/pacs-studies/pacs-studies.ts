import { Component, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { Api, errText } from '../../core/api';
import { PacsStudyRow } from '../../core/models';
import { Toasts } from '../../core/toast';
import { TPipe } from '../../core/t.pipe';

const MODALITIES = ['CT', 'MR', 'CR', 'DX', 'US', 'MG', 'XA', 'RF', 'NM', 'PT', 'OT'];
const KEYS = ['name', 'pid', 'study_date', 'added_from', 'added_to', 'modality'] as const;

/** «Исследования в PACS»: поиск прямо в PACS по ФИО, ИД, дате исследования, дате добавления и модальности (только чтение). Параметры живут в адресе страницы. */
@Component({
  selector: 'app-pacs-studies',
  imports: [RouterLink, TPipe],
  templateUrl: './pacs-studies.html',
})
export class PacsStudiesPage {
  modalities = MODALITIES;
  /** Значения полей формы (применяются кнопкой «Найти»). */
  form = signal<Record<string, string>>({});
  rows = signal<PacsStudyRow[]>([]);
  page = signal(1);
  hasMore = signal(false);
  loading = signal(false);
  failed = signal(false);
  serverErrors = signal<string[]>([]);
  private api = inject(Api);
  private toasts = inject(Toasts);
  private route = inject(ActivatedRoute);
  private router = inject(Router);

  constructor() {
    this.route.queryParamMap.pipe(takeUntilDestroyed()).subscribe((m) => {
      const f: Record<string, string> = {};
      for (const k of KEYS) { f[k] = m.get(k) ?? ''; }
      this.form.set(f);
      this.page.set(Number(m.get('page') ?? 1) || 1);
      void this.load();
    });
  }

  set(k: string, e: Event): void { this.form.update((f) => ({ ...f, [k]: (e.target as HTMLInputElement).value })); }

  search(e: Event): void {
    e.preventDefault();
    this.go(this.form(), 1);
  }
  reset(): void { this.go({}, 1); }
  goPage(p: number): void { this.go(this.form(), p); }

  /** «2026-11-24 10:00:00» → «24.11.2026 10:00» (строка без часового пояса, как отдаёт PACS). */
  fmt(v: string | null): string {
    const m = /^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/.exec(v ?? '');
    return m ? `${m[3]}.${m[2]}.${m[1]}${m[4] ? ' ' + m[4] + ':' + m[5] : ''}` : '—';
  }

  private go(f: Record<string, string>, page: number): void {
    const q: Record<string, string | null> = { page: page > 1 ? String(page) : null };
    for (const k of KEYS) { q[k] = f[k] ? f[k] : null; }
    void this.router.navigate([], { queryParams: q });
  }

  private async load(): Promise<void> {
    this.loading.set(true);
    this.failed.set(false);
    try {
      const params: Record<string, any> = { page: this.page() };
      for (const k of KEYS) { if (this.form()[k]) { params[k] = this.form()[k]; } }
      const r = await this.api.get<PacsStudyRow[]>('/pacs-studies', params);
      this.rows.set(r.data);
      this.hasMore.set(!!r.meta['has_more']);
      this.serverErrors.set(Object.keys(r.meta['server_errors'] ?? {}));
    } catch (e) {
      this.rows.set([]);
      this.hasMore.set(false);
      this.failed.set(true);
      this.toasts.error(errText(e));
    } finally {
      this.loading.set(false);
    }
  }
}
