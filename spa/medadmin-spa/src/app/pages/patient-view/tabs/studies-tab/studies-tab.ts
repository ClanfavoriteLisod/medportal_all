import { Component, DestroyRef, ElementRef, computed, effect, inject, input, signal, untracked, viewChild } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { Api, errText } from '../../../../core/api';
import { Auth } from '../../../../core/auth';
import { Live, LiveHandle, LiveMessage } from '../../../../core/live';
import { DOC_TYPES, Doc, Study } from '../../../../core/models';
import { Toasts } from '../../../../core/toast';
import { Booklet } from '../../../../core/booklet';
import { HistoryButton } from '../../../../shared/history-button/history-button';
import { BytesPipe, DtPipe, MisDatePipe, openBlob } from '../../../../core/format';
import { TPipe } from '../../../../core/t.pipe';
import { I18n } from '../../../../core/i18n';

/** Вкладка «Дослідження»: решение мед.администратора, размер, уведомление пациента и архив (подготовка, выгрузка, срок). */
@Component({
  selector: 'app-studies-tab',
  imports: [FormsModule, BytesPipe, DtPipe, MisDatePipe, HistoryButton, TPipe],
  templateUrl: './studies-tab.html',
})
export class StudiesTab {
  private i18n = inject(I18n);
  patientId = input.required<number>();
  /** Версия карточки пациента от родителя: сменилась (решение, кабинет, журнал) — список перечитывается тихо. */
  refresh = input<string>('');
  /** Кабинет пациента закрыт: ссылки на исследования и скачивание архива сейчас не работают. */
  cabinetClosed = input<boolean>(false);
  studies = signal<Study[]>([]);
  /** Фильтр списка: дата исследования и дата добавления в PACS (гггг-мм-дд), модальность. */
  fStudyFrom = signal(''); fStudyTo = signal(''); fAddedFrom = signal(''); fAddedTo = signal(''); fMod = signal('');
  private mods = (s: Study): string[] => (s.modality ?? '').split('\\').map((m) => m.trim()).filter(Boolean);
  modalities = computed(() => [...new Set(this.studies().flatMap((s) => this.mods(s)))].sort());
  filtered = computed(() => {
    const [sf, st, af, at, m] = [this.fStudyFrom(), this.fStudyTo(), this.fAddedFrom(), this.fAddedTo(), this.fMod()];
    const day = (v: string | null) => (v ?? '').slice(0, 10);
    return this.studies().filter((s) => {
      const d = day(s.study_datetime), a = day(s.created_time);
      return (!sf || (d && d >= sf)) && (!st || (d && d <= st)) && (!af || (a && a >= af)) && (!at || (a && a <= at)) && (!m || this.mods(s).includes(m));
    });
  });
  filterOn = computed(() => !!(this.fStudyFrom() || this.fStudyTo() || this.fAddedFrom() || this.fAddedTo() || this.fMod()));
  resetFilter(): void { this.fStudyFrom.set(''); this.fStudyTo.set(''); this.fAddedFrom.set(''); this.fAddedTo.set(''); this.fMod.set(''); }
  docs = signal<Doc[]>([]);
  info = signal('');
  configured = signal(true);
  /** Недоступные серверы PACS: список исследований может быть неполным. */
  warnings = signal<string[]>([]);
  pacsIds = signal<string[]>([]);
  pacsIdsText = () => this.pacsIds().map((i) => `${i}…`).join(', ');
  loading = signal(true);
  busy = signal('');
  attachingTo = signal<Study | null>(null);
  attachId = '';
  private adlg = viewChild.required<ElementRef<HTMLDialogElement>>('adlg');
  auth = inject(Auth);
  readonly max = Math.max;
  private api = inject(Api);
  private toasts = inject(Toasts);
  private booklet = inject(Booklet);
  private timer: ReturnType<typeof setTimeout> | null = null;
  private destroyed = false;
  private live: LiveHandle | null = null;
  private liveOn = false;
  private revs = new Map<string, string>();
  private liveService = inject(Live);

  /** Как часто спрашиваем ход подготовки, пока что-то готовится (запрос лёгкий: только база клиники, без PACS). */
  private static readonly POLL_MS = 1500;
  /** Пока поток событий открыт, опрос нужен лишь как страховка. */
  private static readonly LIVE_FALLBACK_MS = 20000;

  constructor() {
    effect(() => { void this.load(); });
    effect(() => { if (this.refresh()) { untracked(() => { void this.load(true); }); } });
    inject(DestroyRef).onDestroy(() => { this.destroyed = true; this.live?.close(); if (this.timer) { clearTimeout(this.timer); } });
    this.schedule();
    this.live = this.liveService.watch({
      topics: [],
      onUpdate: (m) => this.onLive(m),
      onState: (s) => { this.liveOn = s === 'live'; },
    });
    // подписка следует за списком исследований на экране
    effect(() => { this.live?.setTopics(this.studies().map((s) => `study:${this.patientId()}:${s.study_iuid}`)); });
  }

  /** Событие хода подготовки: данные исследования обновляются на месте; когда подготовка закончилась — один раз перечитываем список целиком. */
  private onLive(m: LiveMessage<Partial<Study>>): void {
    const n = m.data as (Partial<Study> & { rev?: string }) | null;
    if (!n?.study_iuid) { return; }
    // версия блоков решения и действий (решение, архив, журнал исследования) сменилась — перечитываем список целиком
    let revChanged = false;
    if (n.rev !== undefined) { const prev = this.revs.get(n.study_iuid); this.revs.set(n.study_iuid, n.rev); revChanged = prev !== undefined && prev !== n.rev; }
    let finished = false;
    this.studies.update((list) => list.map((s) => {
      if (s.study_iuid !== n.study_iuid) { return s; }
      const merged = { ...s, ...n, archive: n.archive === undefined ? s.archive : n.archive ? { ...s.archive, ...n.archive } : null } as Study; // права на действия с архивом (can_*) приходят только в полном ответе: сохраняем
      finished = this.working(s) && !this.working(merged);
      return merged;
    }));
    if (finished || revChanged) { void this.load(true); }
  }

  /** Цепочка запросов, а не интервал: следующий запрос идёт после ответа на предыдущий, поэтому запросы не копятся при медленном сервере. */
  private schedule(): void {
    if (this.destroyed) { return; }
    this.timer = setTimeout(async () => {
      if (!document.hidden) { await this.poll(); }
      this.schedule();
    }, this.liveOn ? StudiesTab.LIVE_FALLBACK_MS : StudiesTab.POLL_MS);
  }

  /** Обновить ход подготовки идущих исследований; когда подготовка закончилась — один раз перечитать список целиком (размеры, сроки). */
  private async poll(): Promise<void> {
    const working = this.studies().filter((s) => this.working(s));
    if (working.length === 0) { return; }
    try {
      const r = await this.api.get<Partial<Study>[]>(`/patients/${this.patientId()}/studies/progress`, { uids: working.map((s) => s.study_iuid).join(',') });
      const byId = new Map(r.data.map((x) => [x.study_iuid, x]));
      let finished = false;
      this.studies.update((list) => list.map((s) => {
        const n = byId.get(s.study_iuid);
        if (!n) { return s; }
        const merged = { ...s, ...n, archive: n.archive === undefined ? s.archive : n.archive ? { ...s.archive, ...n.archive } : null } as Study; // права на действия с архивом (can_*) приходят только в полном ответе: сохраняем
        finished ||= !this.working(merged);
        return merged;
      }));
      if (finished) { await this.load(true); }
    } catch {
      // сбой одного опроса не страшен: следующий придёт через полторы секунды
    }
  }

  tone(a: string, u: string): string {
    return a === 'error' || u === 'error' ? 'danger' : a === 'ready' && u === 'uploaded' ? 'success' : 'primary';
  }

  label(a: string, u: string): string {
    if (a === 'error') { return this.i18n.t('Ошибка подготовки'); }
    if (a !== 'ready') { return a === 'queued' ? this.i18n.t('В очереди на подготовку') : this.i18n.t('Готовится'); }
    return this.i18n.t(({ pending: 'Ожидает выгрузки', uploading: 'Выгружается', uploaded: 'Готов к скачиванию', error: 'Ошибка выгрузки' } as Record<string, string>)[u] ?? u);
  }

  typeName(t: string): string { return this.i18n.t(DOC_TYPES[t] ?? t); }
  attached(s: Study): Doc[] { return this.docs().filter((d) => d.studies.includes(s.study_iuid)); }
  free(s: Study): Doc[] { return this.docs().filter((d) => !d.studies.includes(s.study_iuid)); }

  /** Подпись исследования, как в журнале: «тип описание · дата». */
  studyLabel(s: Study): string {
    return `${`${s.modality ?? ''} ${s.description ?? ''}`.trim()} · ${(s.study_datetime ?? '').slice(0, 16)}`.replace(/^[ ·]+|[ ·]+$/g, '');
  }

  openAttach(s: Study): void {
    this.attachId = '';
    this.attachingTo.set(s);
    this.adlg().nativeElement.showModal();
  }

  async attachPicked(s: Study): Promise<void> {
    if (!this.attachId) { return; }
    await this.attach(s, this.attachId);
    this.attachId = '';
    this.adlg().nativeElement.close();
  }

  async openDoc(d: Doc): Promise<void> {
    try { openBlob(await this.api.blob(`/documents/${d.id}/file`, { download: false }), d.filename, false); } catch (e) { this.toasts.error(errText(e)); }
  }

  async attach(s: Study, id: string): Promise<void> {
    if (!id) { return; }
    try {
      await this.api.post<any>(`/documents/${id}/studies`, { iuid: s.study_iuid });
      await this.loadDocs();
    } catch (e) { this.toasts.error(errText(e)); }
  }

  async detach(s: Study, d: Doc): Promise<void> {
    if (!confirm(this.i18n.t('Открепить документ от исследования? Из списка документов он не удаляется.'))) { return; }
    try {
      await this.api.delete<any>(`/documents/${d.id}/studies/${s.study_iuid}`);
      await this.loadDocs();
    } catch (e) { this.toasts.error(errText(e)); }
  }

  async upload(s: Study, e: Event): Promise<void> {
    const input = e.target as HTMLInputElement;
    const files = Array.from(input.files ?? []);
    input.value = '';
    if (!files.length) { return; }
    const fd = new FormData();
    files.forEach((f) => fd.append('file[]', f, f.name));
    fd.append('doc_type', 'other');
    fd.append('doc_date', (s.study_datetime ?? '').slice(0, 10) || new Date().toISOString().slice(0, 10));
    fd.append('iuid', s.study_iuid);
    this.busy.set(s.study_iuid);
    try {
      const r = await this.api.post<{ message: string; level: string }>(`/patients/${this.patientId()}/documents`, fd);
      this.toasts.show(r.data.level, r.data.message);
      await this.loadDocs();
    } catch (err) { this.toasts.error(errText(err)); } finally { this.busy.set(''); }
  }

  private async loadDocs(): Promise<void> {
    try { this.docs.set((await this.api.get<Doc[]>(`/patients/${this.patientId()}/documents`)).data); } catch { /* список документов не критичен для вкладки */ }
  }

  async decide(s: Study, decision: string): Promise<void> {
    await this.run(s, () => this.api.post<any>(`/patients/${this.patientId()}/studies/${s.study_iuid}/decision`, { decision }));
  }

  async act(s: Study, path: string): Promise<void> {
    await this.run(s, () => this.api.post<any>(`/patients/${this.patientId()}/studies/${s.study_iuid}/${path}`));
  }

  async confirmAct(s: Study, path: string, text: string): Promise<void> {
    if (confirm(this.i18n.t(text))) { await this.act(s, path); }
  }

  async remove(s: Study): Promise<void> {
    if (!confirm(this.i18n.t('Удалить архив из хранилища? Пациент потеряет доступ к нему.'))) { return; }
    await this.run(s, () => this.api.delete<any>(`/patients/${this.patientId()}/studies/${s.study_iuid}/archive`));
  }

  async downloadLink(s: Study): Promise<void> {
    this.busy.set(s.study_iuid);
    try {
      const r = await this.api.post<{ url: string }>(`/patients/${this.patientId()}/studies/${s.study_iuid}/archive/download-link`);
      window.open(r.data.url, '_blank');
    } catch (e) {
      this.toasts.error(errText(e));
    } finally {
      this.busy.set('');
    }
  }

  /** Буклет исследования (QR-код и ссылка): страницу собирает сервер; открывается в модальном окне. */
  async printBooklet(s: Study): Promise<void> {
    try {
      const html = (await this.api.get<{ html: string }>(`/patients/${this.patientId()}/studies/${s.study_iuid}/booklet`)).data.html;
      this.booklet.open(html, `/patients/${this.patientId()}/studies/${s.study_iuid}/booklet-email`);
    } catch (e) {
      this.toasts.error(errText(e));
    }
  }

  async copyGuest(s: Study): Promise<void> {
    if (s.guest?.url) { await navigator.clipboard?.writeText(s.guest.url); this.toasts.ok(this.i18n.t('Ссылка скопирована.')); }
  }

  private working(s: Study): boolean {
    const a = s.archive;
    return ['active', 'wait'].includes(s.pipeline.state) || (!!a && (['queued', 'running'].includes(a.status) || ['pending', 'uploading'].includes(a.upload_status)));
  }

  /** Выполнить действие над исследованием: сообщение — всплывающим, строка списка заменяется ответом. */
  private async run(s: Study, call: () => Promise<{ data: any }>): Promise<void> {
    this.busy.set(s.study_iuid);
    try {
      const { data } = await call();
      if (data?.message) { this.toasts.show(data.level ?? 'success', data.message); }
      if (data?.study) { this.studies.update((a) => a.map((x) => (x.study_iuid === s.study_iuid ? data.study : x))); }
    } catch (e) {
      this.toasts.error(errText(e));
    } finally {
      this.busy.set('');
    }
  }

  private async load(quiet = false): Promise<void> {
    if (!quiet) { this.loading.set(true); }
    try {
      const r = await this.api.get<Study[]>(`/patients/${this.patientId()}/studies`);
      this.studies.set(r.data);
      void this.loadDocs();
      this.configured.set(!!r.meta['configured']);
      this.pacsIds.set((r.meta['ids'] as string[] | undefined) ?? []);
      this.info.set((r.meta['error'] as string | null) ?? '');
      this.warnings.set((r.meta['warnings'] as string[] | undefined) ?? []);
    } catch (e) {
      this.toasts.error(errText(e));
    } finally {
      this.loading.set(false);
    }
  }
}
