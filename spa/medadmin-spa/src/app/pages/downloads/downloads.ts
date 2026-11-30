import { Component, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router } from '@angular/router';
import { Api, errText } from '../../core/api';
import { Job } from '../../core/models';
import { Toasts } from '../../core/toast';
import { TPipe } from '../../core/t.pipe';
import { JobList } from '../../shared/job-list/job-list';

/** «Завантаження»: общая очередь заданий скачивания из PACS (только IT) с фильтром по состоянию; то же, что страница «Скачивания» основного портала. */
@Component({
  selector: 'app-downloads',
  imports: [JobList, TPipe],
  templateUrl: './downloads.html',
})
export class DownloadsPage {
  jobs = signal<Job[]>([]);
  statuses = signal<Record<string, string>>({});
  status = signal('');
  page = signal(1);
  total = signal(0);
  perPage = 50;
  loading = signal(false);
  private api = inject(Api);
  private toasts = inject(Toasts);
  private route = inject(ActivatedRoute);
  private router = inject(Router);

  constructor() {
    this.route.queryParamMap.pipe(takeUntilDestroyed()).subscribe((m) => {
      this.status.set(m.get('status') ?? '');
      this.page.set(Math.max(1, Number(m.get('page')) || 1));
      void this.load();
    });
  }

  codes(): string[] { return Object.keys(this.statuses()); }
  pages(): number[] { return Array.from({ length: Math.max(1, Math.ceil(this.total() / this.perPage)) }, (_, i) => i + 1); }

  nav(status: string, page = 1): void {
    void this.router.navigate([], { queryParams: { status: status || null, page: page > 1 ? page : null } });
  }

  async load(quiet = false): Promise<void> {
    if (!quiet) { this.loading.set(true); }
    try {
      const r = await this.api.get<Job[]>('/jobs', { status: this.status(), page: this.page(), per_page: this.perPage });
      this.jobs.set(r.data);
      this.total.set(Number(r.meta['total']) || 0);
      this.statuses.set(r.meta['statuses'] ?? {});
    } catch (e) { this.toasts.error(errText(e)); } finally { this.loading.set(false); }
  }
}
