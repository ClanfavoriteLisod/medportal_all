import { Component, effect, inject, input, signal, untracked } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { Api, errText } from '../../core/api';
import { Upload } from '../../core/models';
import { Toasts } from '../../core/toast';
import { BytesPipe, DtPipe, MisDatePipe, openBlob } from '../../core/format';
import { TPipe } from '../../core/t.pipe';
import { I18n } from '../../core/i18n';

const FILTERS: [string, string][] = [['open', 'Открытые'], ['review', 'Ожидают решения'], ['accepted', 'Принятые'], ['closed', 'Рассмотренные']];
const TONE: Record<string, string> = { uploaded: 'info', checking: 'primary', review: 'warning', accepted: 'success', done: 'success', rejected: 'danger', duplicate: 'secondary', failed: 'danger' };

/** «Від пацієнтів»: отправки пациентов (исследования ZIP и документы) — принять, отклонить, вернуть, «Перенесено». */
@Component({
  selector: 'app-uploads',
  imports: [RouterLink, BytesPipe, DtPipe, MisDatePipe, TPipe],
  templateUrl: './uploads.html',
})
export class UploadsPage {
  private i18n = inject(I18n);
  /** Задан — список вложен во вкладку «Від пацієнта» карточки пациента: все отправки этого пациента без фильтров. */
  patientId = input<number>();
  filters = FILTERS;
  rows = signal<Upload[]>([]);
  counts = signal<Record<string, number>>({});
  filter = signal('open');
  page = signal(1);
  pages = signal(1);
  enabled = signal(true);
  problems = signal<string[]>([]);
  total = signal(0);
  loading = signal(false);
  docMode = signal('');
  passwords = signal<Record<number, string | null>>({});
  private api = inject(Api);
  private toasts = inject(Toasts);
  private route = inject(ActivatedRoute);
  private router = inject(Router);

  constructor() {
    this.route.queryParamMap.pipe(takeUntilDestroyed()).subscribe((m) => {
      this.filter.set(m.get('filter') ?? 'open');
      this.page.set(Number(m.get('page') ?? 1) || 1);
    });
    // загрузка зависит от фильтра, страницы и (во вкладке пациента) пациента; сам запрос вне отслеживания, чтобы не зацикливаться
    effect(() => {
      this.filter(); this.page(); this.patientId();
      untracked(() => { void this.load(); });
    });
  }

  tone(s: string): string { return TONE[s] ?? 'secondary'; }

  setFilter(e: Event, f: string): void {
    e.preventDefault();
    void this.router.navigate([], { queryParams: { filter: f === 'open' ? null : f } });
  }
  goPage(p: number): void { void this.router.navigate([], { queryParams: { page: p > 1 ? p : null }, queryParamsHandling: 'merge' }); }

  async act(u: Upload, action: string, confirmText?: string): Promise<void> {
    if (confirmText && !confirm(this.i18n.t(confirmText))) { return; }
    try {
      const r = await this.api.post<{ message: string }>(`/uploads/${u.id}/${action}`);
      this.toasts.ok(r.data.message);
      await this.load(true);
    } catch (e) {
      this.toasts.error(errText(e));
    }
  }

  async reject(u: Upload, reason: string): Promise<void> {
    try {
      const r = await this.api.post<{ message: string }>(`/uploads/${u.id}/reject`, { reason });
      this.toasts.ok(r.data.message);
      await this.load(true);
    } catch (e) {
      this.toasts.error(errText(e));
    }
  }

  /** «Перенесено»: подтверждение с названием системы, куда перенесли (PACS или МИС). */
  async done(u: Upload): Promise<void> {
    if (!confirm(this.i18n.t('Файл уже перенесён в {target}? Отправка перейдёт в «Рассмотренные», файл останется в буфере до конца срока хранения.', { target: u.target }))) { return; }
    await this.act(u, 'done');
  }

  modality(s: { modality?: string[] | string }): string { return Array.isArray(s.modality) ? s.modality.join(', ') : (s.modality ?? ''); }

  who(p: { name?: string; id?: string; dob?: string }): string {
    return (p.name || '—') + (p.id ? ' · ID ' + p.id : '') + (p.dob ? ' · ' + this.i18n.t('ДР') + ' ' + p.dob : '');
  }

  /** Решение принято, а файл уже убран из буфера по сроку хранения. */
  gone(u: Upload): boolean {
    return u.file_available === false && ['accepted', 'done', 'rejected', 'duplicate'].includes(u.status.code);
  }

  async file(u: Upload): Promise<void> {
    try {
      openBlob(await this.api.blob(`/uploads/${u.id}/file`), u.download_name, true);
    } catch (e) {
      this.toasts.error(errText(e));
    }
  }

  /** Просмотр документа (PDF, JPG, PNG) в новой вкладке без скачивания. */
  async view(u: Upload): Promise<void> {
    try {
      const blob = await this.api.blob(`/uploads/${u.id}/file`);
      openBlob(new Blob([blob], { type: u.preview_mime || blob.type }), u.download_name, false);
    } catch (e) {
      this.toasts.error(errText(e));
    }
  }

  async docFile(u: Upload): Promise<void> {
    try {
      openBlob(await this.api.blob(`/documents/${u.document_id}/file`, { download: true }), u.download_name, true);
    } catch (e) {
      this.toasts.error(errText(e));
    }
  }

  async showPassword(u: Upload): Promise<void> {
    try {
      const r = await this.api.get<Upload>(`/uploads/${u.id}`);
      this.passwords.update((p) => ({ ...p, [u.id]: r.data.archive_password ?? '—' }));
    } catch (e) {
      this.toasts.error(errText(e));
    }
  }

  private async load(quiet = false): Promise<void> {
    if (!quiet) { this.loading.set(true); }
    try {
      const pid = this.patientId();
      const r = await this.api.get<Upload[]>('/uploads', pid ? { filter: 'all', patient: pid, page: this.page(), per_page: 30 } : { filter: this.filter(), page: this.page(), per_page: 30 });
      this.total.set(r.meta['total'] ?? r.data.length);
      this.rows.set(r.data);
      this.counts.set(r.meta['counts'] ?? {});
      this.enabled.set(r.meta['enabled'] !== false);
      this.problems.set(r.meta['problems'] ?? []);
      this.docMode.set(r.meta['doc_accept_mode'] ?? '');
      this.pages.set(Math.max(1, r.meta['pages'] ?? 1));
    } catch (e) {
      this.toasts.error(errText(e));
    } finally {
      this.loading.set(false);
    }
  }
}
