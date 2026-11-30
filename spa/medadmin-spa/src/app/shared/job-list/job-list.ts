import { Component, inject, input, output } from '@angular/core';
import { RouterLink } from '@angular/router';
import { Api, errText } from '../../core/api';
import { Job } from '../../core/models';
import { Toasts } from '../../core/toast';
import { BytesPipe, DtPipe } from '../../core/format';
import { TPipe } from '../../core/t.pipe';

const TONE: Record<string, string> = { queued: 'info', running: 'primary', downloaded: 'warning', compressing: 'primary', compressed: 'warning', preparing: 'primary', done: 'success', error: 'danger', cancelled: 'secondary' };

/** Список заданий скачивания из PACS (ход, архив, причины ошибок, журналы, повтор и отмена): общий для вкладки карточки пациента и страницы «Завантаження». */
@Component({
  selector: 'app-job-list',
  imports: [RouterLink, BytesPipe, DtPipe, TPipe],
  templateUrl: './job-list.html',
})
export class JobList {
  jobs = input.required<Job[]>();
  loading = input(false);
  /** Показывать пациента в строке (общая очередь). */
  showPatient = input(false);
  /** Действие выполнено — списку пора обновиться. */
  changed = output<void>();
  private api = inject(Api);
  private toasts = inject(Toasts);

  tone(s: string): string { return TONE[s] ?? 'secondary'; }

  async act(path: string): Promise<void> {
    try {
      const r = await this.api.post<{ message: string; level: string }>(path);
      this.toasts.show(r.data.level, r.data.message);
      this.changed.emit();
    } catch (e) {
      this.toasts.error(errText(e));
    }
  }
}
