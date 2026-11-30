import { Component, ElementRef, inject, input, signal, viewChild } from '@angular/core';
import { Api, errText } from '../../core/api';
import { PatientEvent } from '../../core/models';
import { Toasts } from '../../core/toast';
import { DtPipe } from '../../core/format';
import { TPipe } from '../../core/t.pipe';

/**
 * Кнопка «історія» и модальное окно журнала: все записи по пациенту или только по одному объекту (исследование — entity="study" и key=UID,
 * документ — entity="document" и key=id). Записи подгружаются порциями по мере прокрутки; текст приходит уже с подписью исследования вместо UID.
 */
@Component({
  selector: 'app-history',
  imports: [DtPipe, TPipe],
  templateUrl: './history-button.html',
})
export class HistoryButton {
  private static readonly PAGE = 30;

  patientId = input.required<number>();
  title = input('История');
  label = input('история');
  entity = input<string>('');
  key = input<string>('');

  opened = signal(false);
  rows = signal<PatientEvent[]>([]);
  more = signal(false);
  loading = signal(false);
  private next: number | null = null;
  private dlg = viewChild.required<ElementRef<HTMLDialogElement>>('dlg');
  private api = inject(Api);
  private toasts = inject(Toasts);

  /** Открыть окно; журнал читается заново при каждом открытии, чтобы видеть свежие записи. */
  open(): void {
    this.rows.set([]);
    this.more.set(false);
    this.next = null;
    this.opened.set(true);
    this.dlg().nativeElement.showModal();
    void this.load();
  }

  backdrop(e: MouseEvent): void {
    if (e.target === this.dlg().nativeElement) { this.dlg().nativeElement.close(); }
  }

  onScroll(e: Event): void {
    const el = e.target as HTMLElement;
    if (el.scrollTop + el.clientHeight >= el.scrollHeight - 80) { void this.load(); }
  }

  async load(): Promise<void> {
    if (this.loading() || (this.rows().length > 0 && !this.more())) { return; }
    this.loading.set(true);
    try {
      const params: Record<string, any> = { limit: HistoryButton.PAGE };
      if (this.entity()) { params['entity'] = this.entity(); }
      if (this.key()) { params['key'] = this.key(); }
      if (this.next) { params['before'] = this.next; }
      const r = await this.api.get<PatientEvent[]>(`/patients/${this.patientId()}/events`, params);
      this.rows.update((a) => [...a, ...r.data]);
      this.more.set(!!r.meta['has_more']);
      this.next = (r.meta['next_before'] as number | null) ?? null;
    } catch (e) {
      this.toasts.error(errText(e));
    } finally {
      this.loading.set(false);
    }
  }
}
