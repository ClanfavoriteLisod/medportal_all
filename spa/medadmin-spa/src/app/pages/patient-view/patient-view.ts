import { DestroyRef, Component, computed, effect, inject, input, signal } from '@angular/core';
import { Router, RouterLink } from '@angular/router';
import { Api, errText } from '../../core/api';
import { PatientCard } from '../../core/models';
import { Toasts } from '../../core/toast';
import { MisDatePipe, focusRow } from '../../core/format';
import { StudiesTab } from './tabs/studies-tab/studies-tab';
import { DocsTab } from './tabs/docs-tab/docs-tab';
import { PortalTab } from './tabs/portal-tab/portal-tab';
import { EventsTab } from './tabs/events-tab/events-tab';
import { MainTab } from './tabs/main-tab/main-tab';
import { JobsTab } from './tabs/jobs-tab/jobs-tab';
import { NotificationsTab } from './tabs/notifications-tab/notifications-tab';
import { UploadsPage } from '../uploads/uploads';
import { Auth } from '../../core/auth';
import { Live, LiveHandle, LiveMessage } from '../../core/live';
import { Study } from '../../core/models';
import { TPipe } from '../../core/t.pipe';

const ALL_TABS: [string, string][] = [['studies', 'Исследования'], ['docs', 'Документы'], ['main', 'Основное'], ['portal', 'Кабинет на портале'], ['jobs', 'Загрузки из PACS'], ['uploads', 'От пациента'], ['notifications', 'Уведомления'], ['events', 'Журнал']];

/** Картка пациента: шапка и вкладки (исследования, документы, кабинет и ссылки, журнал). Вкладка — в параметре ?tab. */
@Component({
  selector: 'app-patient-view',
  imports: [RouterLink, MisDatePipe, StudiesTab, DocsTab, MainTab, PortalTab, EventsTab, JobsTab, NotificationsTab, UploadsPage, TPipe],
  templateUrl: './patient-view.html',
})
export class PatientViewPage {
  /** Параметры маршрута (withComponentInputBinding): :id и ?tab. */
  id = input.required<string>();
  tab = input<string>();
  /** ?focus=study-<uid> | doc-<id>: после открытия вкладки прокрутить к строке и подсветить её. */
  focus = input<string>();

  auth = inject(Auth);
  /** Вкладки по правам, как на основном портале: «Завантаження з PACS» — только IT; «Від пацієнта» — если приём отправок включён или у пациента они есть. */
  tabs = computed(() => ALL_TABS.filter((t) => (t[0] !== 'jobs' || this.auth.isSystem()) && (t[0] !== 'uploads' || this.uploadsOn())));
  uploadsCount = signal(0);
  studiesCount = signal(0);
  docsCount = signal(0);
  notificationsCount = signal(0);
  liveOn = signal(false);
  updated = signal(new Date().toLocaleTimeString(localStorage.getItem('lang') || 'uk-UA'));
  private live: LiveHandle | null = null;
  private liveService = inject(Live);
  private uploadsOn = signal(false);
  patient = signal<PatientCard | null>(null);
  /** Предупреждение между шапкой и вкладками; обновляется вместе с карточкой и при каждом событии. */
  notice = signal<string | null>(null);
  error = signal('');
  private api = inject(Api);
  private router = inject(Router);
  private toasts = inject(Toasts);

  constructor() {
    effect(() => { void this.load(this.id()); });
    effect(() => { const f = this.focus(); this.tab(); if (f) { focusRow(f); } });
    this.live = this.liveService.watch({
      topics: [],
      onUpdate: (m) => this.onLive(m),
      onState: (st) => { this.liveOn.set(st === 'live'); this.stamp(); },
    });
    inject(DestroyRef).onDestroy(() => this.live?.close());
  }

  current(): string { return this.tabs().some((t) => t[0] === this.tab()) ? this.tab()! : 'studies'; }

  open(e: Event, tab: string): void {
    e.preventDefault();
    void this.router.navigate([], { queryParams: { tab }, queryParamsHandling: 'merge' });
    void this.loadCounts(this.id());
  }

  /** Бейдж количества на вкладке (0 — без бейджа). */
  countOf(tab: string): number {
    return tab === 'studies' ? this.studiesCount() : tab === 'docs' ? this.docsCount() : tab === 'uploads' ? this.uploadsCount() : tab === 'notifications' ? this.notificationsCount() : 0;
  }

  /** Версия карточки (тема patient:<ИД>): растёт при любом изменении данных пациента, кабинета, решений, журнала. */
  rev = signal('');
  private lastRev: string | null = null;

  private onLive(m: LiveMessage<{ rev?: string }>): void {
    if (m.topic.startsWith('patient:')) {
      const rev = m.data?.rev;
      if (!rev || rev === this.lastRev) { return; }
      const first = this.lastRev === null;
      this.lastRev = rev;
      if (!first) { void this.refreshCard(this.id()); this.rev.set(rev); }
      return;
    }
    this.stamp();
    void this.loadCounts(this.id());
  }

  /** Тихо перечитать карточку (шапка, бейджи, предупреждение), не сбрасывая вкладку. */
  private async refreshCard(id: string): Promise<void> {
    try {
      const card = (await this.api.get<PatientCard>('/patients/' + id)).data;
      this.patient.set(card);
      this.notice.set(card.notice ?? null);
      this.notificationsCount.set(card.notifications_count ?? 0);
      this.stamp();
    } catch { /* следующее событие повторит */ }
  }

  private stamp(): void { this.updated.set(new Date().toLocaleTimeString(localStorage.getItem('lang') || 'uk-UA')); }

  /** Количества исследований и документов для бейджей; подписка живых обновлений следует за списком исследований. */
  private async loadCounts(id: string): Promise<void> {
    try {
      const [st, dc, card] = await Promise.all([
        this.api.get<Study[]>(`/patients/${id}/studies`),
        this.api.get<unknown[]>(`/patients/${id}/documents`),
        this.api.get<PatientCard>(`/patients/${id}`),
      ]);
      this.notice.set(card.data.notice ?? null);
      this.notificationsCount.set(card.data.notifications_count ?? 0);
      this.studiesCount.set(st.data.length);
      this.docsCount.set(dc.data.length);
      this.live?.setTopics([`patient:${id}`, ...st.data.map((x) => `study:${id}:${x.study_iuid}`)]);
      this.stamp();
    } catch { /* бейджи не критичны */ }
  }

  reload(): void { void this.load(this.id()); }

  /** Число документов изменилось на экране вкладки: обновляем бейджи. */
  recount(): void { void this.loadCounts(this.id()); }

  /** Сколько отправок у пациента и включён ли приём: от этого зависит вкладка «Від пацієнта». */
  private async loadUploads(id: string): Promise<void> {
    try {
      const r = await this.api.get<unknown[]>('/uploads', { filter: 'all', patient: id, per_page: 1 });
      const total = Number(r.meta['total'] ?? 0);
      this.uploadsCount.set(total);
      this.uploadsOn.set(r.meta['enabled'] !== false || total > 0);
    } catch {
      this.uploadsOn.set(false); // нет права на отправки (например, врач) — вкладки нет
    }
  }

  private async load(id: string): Promise<void> {
    this.error.set('');
    try {
      const card = (await this.api.get<PatientCard>('/patients/' + id)).data;
      this.patient.set(card);
      this.notice.set(card.notice ?? null);
      void this.api.post('/patients/' + id + '/opened').catch(() => undefined); // журнал «недавно открытых»; сбой не мешает
      void this.loadUploads(id);
      void this.loadCounts(id);
    } catch (e) {
      this.patient.set(null);
      this.error.set(errText(e));
      this.toasts.error(errText(e));
    }
  }
}
