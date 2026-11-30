import { Component, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { Api, errText } from '../../core/api';
import { RetentionItem, RetentionRequest } from '../../core/models';
import { Toasts } from '../../core/toast';
import { DtPipe } from '../../core/format';
import { TPipe } from '../../core/t.pipe';

const FILTERS: [string, string][] = [['soon', 'Скоро истекают'], ['overdue', 'Истекли'], ['hidden', 'Скрыто / удалено по сроку'], ['requests', 'Заявки пациентов']];

/** «Терміни зберігання»: что скоро истекает, что истекло или скрыто; продлить, задать дату, закрепить, вернуть пациенту; заявки пациентов (только чтение). */
@Component({
  selector: 'app-retention',
  imports: [RouterLink, DtPipe, TPipe],
  templateUrl: './retention.html',
})
export class RetentionPage {
  filters = FILTERS;
  filter = signal('soon');
  items = signal<RetentionItem[]>([]);
  requests = signal<RetentionRequest[]>([]);
  counts = signal<Record<string, number>>({});
  policy = signal<Record<string, string>>({});
  soonDays = signal(14);
  loading = signal(false);
  days = signal(30);
  date = signal('');
  minDate = '';
  readonly reqTone: Record<string, string> = { new: 'info', done: 'success', error: 'danger' };
  readonly reqLabel: Record<string, string> = { new: 'принято', done: 'принято в работу', error: 'не выполнено' };
  private api = inject(Api);
  private toasts = inject(Toasts);
  private route = inject(ActivatedRoute);
  private router = inject(Router);

  constructor() {
    this.route.queryParamMap.pipe(takeUntilDestroyed()).subscribe((m) => {
      this.filter.set(FILTERS.some((f) => f[0] === m.get('filter')) ? m.get('filter')! : 'soon');
      void this.load();
    });
  }

  setFilter(e: Event, f: string): void {
    e.preventDefault();
    void this.router.navigate([], { queryParams: { filter: f === 'soon' ? null : f } });
  }

  async set(i: RetentionItem, mode: string, value?: string): Promise<void> {
    try {
      const r = await this.api.post<{ message: string }>('/retention/expiry', { kind: i.kind, id: i.id, mode, value });
      this.toasts.ok(r.data.message);
      await this.load(true);
    } catch (e) {
      this.toasts.error(errText(e));
    }
  }

  private async load(quiet = false): Promise<void> {
    if (!quiet) { this.loading.set(true); }
    try {
      const r = await this.api.get<any[]>('/retention', { filter: this.filter() });
      if (this.filter() === 'requests') { this.requests.set(r.data); this.items.set([]); } else { this.items.set(r.data); this.requests.set([]); }
      this.counts.set(r.meta['counts'] ?? {});
      this.soonDays.set(r.meta['soon_days'] ?? 14);
      const ext = Math.max(1, r.meta['extend_days'] ?? 30);
      this.days.set(ext);
      const iso = (n: number): string => new Date(Date.now() + n * 86400000).toISOString().slice(0, 10);
      this.date.set(iso(ext));
      this.minDate = iso(1);
      this.policy.set({ archive: r.meta['archive_policy_label'] || r.meta['archive_policy'], document: r.meta['document_policy_label'] || r.meta['document_policy'] });
    } catch (e) {
      this.toasts.error(errText(e));
    } finally {
      this.loading.set(false);
    }
  }
}
