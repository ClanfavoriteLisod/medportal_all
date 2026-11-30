import { Component, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { Api, errText } from '../../core/api';
import { PortalEvent } from '../../core/models';
import { Toasts } from '../../core/toast';
import { DtPipe } from '../../core/format';
import { TPipe } from '../../core/t.pipe';

const GROUPS: [string, string][] = [['', 'Все действия'], ['logins', 'Входы и выходы'], ['failures', 'Неудачи и блокировки'], ['files', 'Исследования и документы'], ['account', 'Пароль, ссылки, согласия, уведомления'], ['share', 'Доступ по ссылке (другой врач)'], ['views', 'Просмотр разделов']];

/** Журнал активности пациентов на портале (только IT): последние 300 событий по всем пациентам или по одному (?patient=), фильтр по группе — как на основном портале. */
@Component({
  selector: 'app-activity',
  imports: [RouterLink, DtPipe, TPipe],
  templateUrl: './activity.html',
})
export class ActivityPage {
  groups = GROUPS;
  group = signal('');
  patient = signal('');
  rows = signal<PortalEvent[]>([]);
  loading = signal(false);
  patientName = signal('');
  private api = inject(Api);
  private toasts = inject(Toasts);
  private route = inject(ActivatedRoute);
  private router = inject(Router);

  constructor() {
    this.route.queryParamMap.pipe(takeUntilDestroyed()).subscribe((m) => {
      this.group.set(m.get('group') ?? '');
      this.patient.set(m.get('patient') ?? '');
      void this.load();
    });
  }

  setGroup(e: Event, g: string): void {
    e.preventDefault();
    void this.router.navigate([], { queryParams: { group: g || null }, queryParamsHandling: 'merge' });
  }

  private async load(): Promise<void> {
    this.loading.set(true);
    try {
      const r = await this.api.get<PortalEvent[]>('/activity', { group: this.group(), limit: 300, ...(this.patient() ? { patient: this.patient() } : {}) });
      this.rows.set(r.data);
      this.patientName.set(String(r.meta['patient_name'] ?? ''));
    } catch (e) {
      this.toasts.error(errText(e));
    } finally {
      this.loading.set(false);
    }
  }
}
