import { Component, effect, inject, input, signal, untracked } from '@angular/core';
import { Api, errText } from '../../../../core/api';
import { Job } from '../../../../core/models';
import { Toasts } from '../../../../core/toast';
import { JobList } from '../../../../shared/job-list/job-list';

/** Вкладка «Завантаження з PACS» (только IT): задания скачивания исследований, их ход, архив, причины ошибок и журналы; повтор и отмена. */
@Component({
  selector: 'app-jobs-tab',
  imports: [JobList],
  templateUrl: './jobs-tab.html',
})
export class JobsTab {
  patientId = input.required<number>();
  jobs = signal<Job[]>([]);
  loading = signal(true);
  private api = inject(Api);
  private toasts = inject(Toasts);

  constructor() { effect(() => { this.patientId(); untracked(() => { void this.load(); }); }); }

  async load(quiet = false): Promise<void> {
    if (!quiet) { this.loading.set(true); }
    try {
      this.jobs.set((await this.api.get<Job[]>(`/patients/${this.patientId()}/jobs`)).data);
    } catch (e) {
      this.toasts.error(errText(e));
    } finally {
      this.loading.set(false);
    }
  }
}
