import { Component, effect, inject, input, signal, untracked } from '@angular/core';
import { Api, errText } from '../../../../core/api';
import { PatientNotification } from '../../../../core/models';
import { Toasts } from '../../../../core/toast';
import { DtPipe } from '../../../../core/format';
import { TPipe } from '../../../../core/t.pipe';

const TONE: Record<string, string> = { queued: 'info', sent: 'success', failed: 'danger' };

/** Вкладка «Сповіщення»: история SMS и email пациенту — что и когда отправлено, на какой адрес, чем закончилось. Обновляется вместе с карточкой (refresh). */
@Component({
  selector: 'app-notifications-tab',
  imports: [DtPipe, TPipe],
  templateUrl: './notifications-tab.html',
})
export class NotificationsTab {
  patientId = input.required<number>();
  /** Версия карточки (patient:<ИД>): сменилась — тихо перечитываем историю. */
  refresh = input<string>('');
  rows = signal<PatientNotification[]>([]);
  loading = signal(true);
  private api = inject(Api);
  private toasts = inject(Toasts);
  private loaded = false;

  constructor() {
    effect(() => {
      this.patientId();
      untracked(() => { this.loaded = false; void this.load(); });
    });
    effect(() => {
      this.refresh();
      untracked(() => { if (this.loaded) { void this.load(true); } });
    });
  }

  tone(s: string): string { return TONE[s] ?? 'secondary'; }

  private async load(quiet = false): Promise<void> {
    if (!quiet) { this.loading.set(true); }
    try {
      this.rows.set((await this.api.get<PatientNotification[]>(`/patients/${this.patientId()}/notifications`)).data);
      this.loaded = true;
    } catch (e) {
      if (!quiet) { this.toasts.error(errText(e)); }
    } finally {
      this.loading.set(false);
    }
  }
}
