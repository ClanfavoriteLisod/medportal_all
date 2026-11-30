import { RouterLink } from '@angular/router';
import { Component, effect, inject, input, signal, untracked } from '@angular/core';
import { Api, errText } from '../../../../core/api';
import { Auth } from '../../../../core/auth';
import { PatientEvent, PortalEvent } from '../../../../core/models';
import { Toasts } from '../../../../core/toast';
import { DtPipe } from '../../../../core/format';
import { TPipe } from '../../../../core/t.pipe';

/** Состояние одной ленты: записи, есть ли ещё и идёт ли загрузка очередной порции. */
interface Feed<T> { rows: T[]; more: boolean; next: number | null; loading: boolean }

/** Вкладка «Журнал»: действия сотрудников по пациенту и действия самого пациента на портале. Каждая лента — прокручиваемый блок, порции подгружаются по мере прокрутки. */
@Component({
  selector: 'app-events-tab',
  imports: [DtPipe, RouterLink, TPipe],
  templateUrl: './events-tab.html',
})
export class EventsTab {
  /** Порция ленты: небольшая, чтобы вкладка открывалась быстро; остальное — по прокрутке. */
  private static readonly PAGE = 30;

  patientId = input.required<number>();
  events = signal<Feed<PatientEvent>>({ rows: [], more: false, next: null, loading: false });
  activity = signal<Feed<PortalEvent>>({ rows: [], more: false, next: null, loading: false });
  auth = inject(Auth);
  private api = inject(Api);
  private toasts = inject(Toasts);

  constructor() {
    effect(() => {
      const id = this.patientId();
      // эффект зависит только от пациента; чтение и запись лент — вне отслеживания, иначе запись снова запускала бы эффект (бесконечный цикл)
      untracked(() => {
        this.events.set({ rows: [], more: false, next: null, loading: false });
        this.activity.set({ rows: [], more: false, next: null, loading: false });
        void this.more('events', id);
        void this.more('activity', id);
      });
    });
  }

  /** Дошли до низа блока (за 80 px) — просим следующую порцию. */
  onScroll(e: Event, feed: 'events' | 'activity'): void {
    const el = e.target as HTMLElement;
    if (el.scrollTop + el.clientHeight >= el.scrollHeight - 80) { void this.more(feed); }
  }

  /** Следующая порция ленты (первая — когда курсора ещё нет). Параллельные запросы одной ленты не запускаются. */
  async more(feed: 'events' | 'activity', patientId = this.patientId()): Promise<void> {
    const sig = feed === 'events' ? this.events : this.activity;
    const cur = sig() as Feed<any>;
    if (cur.loading || (cur.rows.length > 0 && !cur.more)) { return; }
    sig.update((f: any) => ({ ...f, loading: true }));
    try {
      const path = feed === 'events' ? 'events' : 'activity';
      const params: Record<string, any> = { limit: EventsTab.PAGE };
      if (cur.next) { params['before'] = cur.next; }
      const r = await this.api.get<any[]>(`/patients/${patientId}/${path}`, params);
      if (patientId !== this.patientId()) { return; } // пациент сменился, пока шёл запрос
      sig.update((f: any) => ({ rows: [...f.rows, ...r.data], more: !!r.meta['has_more'], next: (r.meta['next_before'] as number | null) ?? null, loading: false }));
    } catch (e) {
      sig.update((f: any) => ({ ...f, loading: false }));
      this.toasts.error(errText(e));
    }
  }
}
