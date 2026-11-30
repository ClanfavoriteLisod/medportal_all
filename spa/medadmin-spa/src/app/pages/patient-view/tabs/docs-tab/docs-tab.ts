import { Component, DestroyRef, ElementRef, effect, inject, input, output, signal, viewChild } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { Api, errText } from '../../../../core/api';
import { DOC_TYPES, Doc } from '../../../../core/models';
import { Toasts } from '../../../../core/toast';
import { HistoryButton } from '../../../../shared/history-button/history-button';
import { BytesPipe, DtPipe, MisDatePipe, openBlob } from '../../../../core/format';
import { TPipe } from '../../../../core/t.pipe';
import { I18n } from '../../../../core/i18n';
import { Live, LiveHandle, LiveMessage } from '../../../../core/live';

/** Вкладка «Документи»: список с состоянием публикации, действия и загрузка (в том числе несколько фото одним PDF). */
@Component({
  selector: 'app-docs-tab',
  imports: [FormsModule, BytesPipe, DtPipe, MisDatePipe, HistoryButton, TPipe],
  templateUrl: './docs-tab.html',
})
export class DocsTab {
  private i18n = inject(I18n);
  patientId = input.required<number>();
  /** Число документов изменилось (в том числе по событию с другого рабочего места) — родитель обновит бейдж на вкладке. */
  countChanged = output<void>();
  docs = signal<Doc[]>([]);
  loading = signal(true);
  /** Подписи исследований пациента: Study UID → «тип описание · дата». */
  studyLabels = signal<Record<string, string>>({});
  attachingTo = signal<Doc | null>(null);
  attachUid = '';
  private adlg = viewChild.required<ElementRef<HTMLDialogElement>>('adlg');
  uploading = signal(false);
  types = Object.entries(DOC_TYPES);
  total = signal(0);
  filter = { dtype: '', dstatus: '', dfrom: '', dto: '' };
  statuses: [string, string][] = [['published', 'опубликовано'], ['sending', 'передаётся'], ['not_published', 'не опубликовано'], ['hidden', 'скрыто'], ['expired', 'срок истёк'], ['error', 'ошибка']];
  docType = 'other';
  docDate = new Date().toISOString().slice(0, 10);
  comment = '';
  merge = false;
  files: File[] = [];
  private api = inject(Api);
  private toasts = inject(Toasts);

  private live: LiveHandle | null = null;
  private liveOn = false;
  private rev: string | null = null;
  private timer: ReturnType<typeof setTimeout> | null = null;
  private destroyed = false;
  private liveService = inject(Live);
  /** Без потока событий список перечитывается сам; с потоком опрос — лишь страховка. */
  private static readonly POLL_MS = 10000;
  private static readonly LIVE_FALLBACK_MS = 60000;

  constructor() {
    effect(() => { void this.load(); });
    inject(DestroyRef).onDestroy(() => { this.destroyed = true; this.live?.close(); if (this.timer) { clearTimeout(this.timer); } });
    this.live = this.liveService.watch({
      topics: [],
      onUpdate: (m) => this.onLive(m),
      onState: (s) => { this.liveOn = s === 'live'; },
    });
    effect(() => { const id = this.patientId(); this.rev = null; this.live?.setTopics([`docs:${id}`]); });
    this.schedule();
  }

  /** Событие «список документов изменился» (добавили, заменили, опубликовали, пациент открыл…): тихо перечитываем список. Первое сообщение лишь запоминает версию. */
  private onLive(m: LiveMessage<{ rev?: string }>): void {
    const rev = m.data?.rev;
    if (!rev || rev === this.rev) { return; }
    const first = this.rev === null;
    this.rev = rev;
    if (!first) { void this.load(true); }
  }

  private schedule(): void {
    if (this.destroyed) { return; }
    this.timer = setTimeout(async () => {
      if (!document.hidden && !this.uploading()) { await this.load(true); }
      this.schedule();
    }, this.liveOn ? DocsTab.LIVE_FALLBACK_MS : DocsTab.POLL_MS);
  }

  /** Цвет бейджа состояния публикации — те же соответствия, что в основном портале. */
  statusClass(code: string): string {
    return ({ published: 'success', sending: 'info', not_published: 'warning', hidden: 'secondary', expired: 'secondary', error: 'danger' } as Record<string, string>)[code] ?? 'secondary';
  }

  canPublish(d: Doc): boolean { return ['not_published', 'hidden', 'error'].includes(d.status.code); }
  /** Исследования пациента, к которым документ ещё не прикреплён. */
  freeStudies(d: Doc): [string, string][] { return Object.entries(this.studyLabels()).filter(([u]) => !d.studies.includes(u)); }

  studyLabelCount(): number { return Object.keys(this.studyLabels()).length; }

  openAttach(d: Doc): void {
    this.attachUid = '';
    this.attachingTo.set(d);
    this.adlg().nativeElement.showModal();
  }

  async attach(d: Doc): Promise<void> {
    if (!this.attachUid) { return; }
    try {
      const r = await this.api.post<{ message?: string; level?: string; document?: Doc }>(`/documents/${d.id}/studies`, { iuid: this.attachUid });
      this.toasts.show(r.data.level ?? 'success', r.data.message ?? this.i18n.t('Готово.'));
      if (r.data.document) { this.docs.update((a) => a.map((x) => (x.id === d.id ? r.data.document! : x))); }
      this.adlg().nativeElement.close();
      this.attachUid = '';
    } catch (e) {
      this.toasts.error(errText(e));
    }
  }

  async detach(d: Doc, uid: string): Promise<void> {
    if (!confirm(this.i18n.t('Открепить документ от исследования?'))) { return; }
    try {
      const r = await this.api.delete<{ message?: string; level?: string; document?: Doc }>(`/documents/${d.id}/studies/${uid}`);
      this.toasts.show(r.data.level ?? 'success', r.data.message ?? this.i18n.t('Готово.'));
      if (r.data.document) { this.docs.update((a) => a.map((x) => (x.id === d.id ? r.data.document! : x))); }
    } catch (e) {
      this.toasts.error(errText(e));
    }
  }

  typeName(t: string): string { return this.i18n.t(DOC_TYPES[t] ?? t); }
  picked(e: Event): void { this.files = Array.from((e.target as HTMLInputElement).files ?? []); }

  async upload(): Promise<void> {
    const fd = new FormData();
    this.files.forEach((f) => fd.append('file[]', f, f.name));
    fd.append('doc_type', this.docType);
    fd.append('doc_date', this.docDate);
    fd.append('comment', this.comment);
    fd.append('merge', this.merge ? '1' : '0');
    this.uploading.set(true);
    try {
      const r = await this.api.post<{ message: string; level: string }>(`/patients/${this.patientId()}/documents`, fd);
      this.toasts.show(r.data.level, r.data.message);
      this.files = [];
      this.comment = '';
      await this.load(true);
    } catch (e) {
      this.toasts.error(errText(e));
    } finally {
      this.uploading.set(false);
    }
  }

  apply(): void { void this.load(); }
  reset(): void { this.filter = { dtype: '', dstatus: '', dfrom: '', dto: '' }; void this.load(); }

  async file(d: Doc, download: boolean): Promise<void> {
    try {
      openBlob(await this.api.blob(`/documents/${d.id}/file`, { download }), d.filename, download);
    } catch (e) {
      this.toasts.error(errText(e));
    }
  }

  async act(d: Doc, action: string): Promise<void> {
    try {
      const r = await this.api.post<{ message?: string; level?: string; document?: Doc }>(`/documents/${d.id}/${action}`);
      this.toasts.show(r.data.level ?? 'success', r.data.message ?? this.i18n.t('Готово.'));
      if (r.data.document) { this.docs.update((a) => a.map((x) => (x.id === d.id ? r.data.document! : x))); }
    } catch (e) {
      this.toasts.error(errText(e));
    }
  }

  async replace(d: Doc, e: Event): Promise<void> {
    const input = e.target as HTMLInputElement;
    const f = input.files?.[0];
    input.value = '';
    if (!f) { return; }
    const fd = new FormData();
    fd.append('file', f, f.name);
    try {
      const r = await this.api.post<{ message?: string; level?: string; document?: Doc }>(`/documents/${d.id}/replace`, fd);
      this.toasts.show(r.data.level ?? 'success', r.data.message ?? this.i18n.t('Готово.'));
      await this.load(true);
    } catch (err) {
      this.toasts.error(errText(err));
    }
  }

  async remove(d: Doc): Promise<void> {
    if (!confirm(this.i18n.t('Удалить документ «{name}»?', { name: d.filename }))) { return; }
    try {
      const r = await this.api.delete<{ message: string }>(`/documents/${d.id}`);
      this.toasts.ok(r.data.message);
      this.docs.update((a) => a.filter((x) => x.id !== d.id));
    } catch (e) {
      this.toasts.error(errText(e));
    }
  }

  private async load(quiet = false): Promise<void> {
    if (!quiet) { this.loading.set(true); }
    try {
      const params: Record<string, string> = {};
      Object.entries(this.filter).forEach(([k, v]) => { if (v) { params[k] = v; } });
      const r = await this.api.get<Doc[]>(`/patients/${this.patientId()}/documents`, params);
      const before = this.total();
      this.docs.set(r.data);
      this.total.set(Number(r.meta['total'] ?? r.data.length));
      if (quiet && this.total() !== before) { this.countChanged.emit(); }
      this.studyLabels.set((r.meta['study_labels'] as Record<string, string> | undefined) ?? {});
    } catch (e) {
      if (!quiet) { this.toasts.error(errText(e)); } // тихое обновление не засыпает ошибками при обрыве связи
    } finally {
      this.loading.set(false);
    }
  }
}
