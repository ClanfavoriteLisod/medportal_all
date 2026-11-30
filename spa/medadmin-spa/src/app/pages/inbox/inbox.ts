import { Component, inject, signal } from '@angular/core';
import { Router } from '@angular/router';
import { Api, errText } from '../../core/api';
import { InboxPrefs, StaffNotice } from '../../core/models';
import { Toasts } from '../../core/toast';
import { DtPipe } from '../../core/format';
import { TPipe } from '../../core/t.pipe';

/** «Уведомления» сотрудника: что произошло с исследованиями и документами пациентов; отметка прочитанным, письма на почту из LDAP. */
@Component({
  selector: 'app-inbox',
  imports: [DtPipe, TPipe],
  templateUrl: './inbox.html',
})
export class InboxPage {
  items = signal<StaffNotice[]>([]);
  unread = signal(0);
  total = signal(0);
  filter = signal<'all' | 'unread'>('all');
  page = signal(1);
  readonly perPage = 30;
  loading = signal(false);
  prefs = signal<InboxPrefs | null>(null);
  /** Выбор в форме до нажатия «Сохранить»: канал по умолчанию и по видам ('' — как по умолчанию). */
  defCh = signal('portal');
  kindCh = signal<Record<string, string>>({});
  private api = inject(Api);
  private toasts = inject(Toasts);
  private router = inject(Router);

  constructor() { void this.load(); void this.loadPrefs(); }

  pageList(): number[] { return Array.from({ length: this.pages() }, (_, i) => i + 1); }
  pages(): number { return Math.max(1, Math.ceil(this.total() / this.perPage)); }

  async load(): Promise<void> {
    this.loading.set(true);
    try {
      const r = await this.api.get<StaffNotice[]>('/inbox', { filter: this.filter(), page: this.page(), per_page: this.perPage });
      this.items.set(r.data);
      this.unread.set(Number(r.meta['unread']) || 0);
      this.total.set(Number(r.meta['total']) || 0);
    } catch (e) { this.toasts.error(errText(e)); } finally { this.loading.set(false); }
  }

  setFilter(f: 'all' | 'unread'): void { this.filter.set(f); this.page.set(1); void this.load(); }
  go(p: number): void { this.page.set(Math.min(Math.max(1, p), this.pages())); void this.load(); }

  async read(n: StaffNotice): Promise<void> {
    if (n.read_at) { return; }
    try {
      const r = await this.api.post<{ unread: number }>('/inbox/read', { ids: [n.id] });
      this.unread.set(r.data.unread);
      n.read_at = Math.floor(Date.now() / 1000);
      this.items.update((a) => [...a]);
    } catch (e) { this.toasts.error(errText(e)); }
  }

  /** «К пациенту»: как в PHP-кабинете — отметить прочитанным и перейти в карточку. */
  async open(n: StaffNotice): Promise<void> {
    await this.read(n);
    if (n.patient) { await this.router.navigate(['/patients', n.patient.id]); }
  }

  async readAll(): Promise<void> {
    try { await this.api.post('/inbox/read-all'); await this.load(); } catch (e) { this.toasts.error(errText(e)); }
  }

  channelCodes(): string[] { return Object.keys(this.prefs()?.channels ?? {}); }

  setKind(kind: string, ch: string): void { this.kindCh.update((m) => ({ ...m, [kind]: ch })); }

  async loadPrefs(): Promise<void> {
    try { this.applyPrefs((await this.api.get<InboxPrefs>('/inbox/prefs')).data); } catch (e) { this.toasts.error(errText(e)); }
  }

  async savePrefs(): Promise<void> {
    try {
      this.applyPrefs((await this.api.put<InboxPrefs>('/inbox/prefs', { default: this.defCh(), kinds: this.kindCh() })).data);
      this.toasts.ok('Настройка сохранена.');
    } catch (e) { this.toasts.error(errText(e)); }
  }

  private applyPrefs(p: InboxPrefs): void {
    this.prefs.set(p);
    this.defCh.set(p.default);
    this.kindCh.set(Object.fromEntries(p.kinds.map((k) => [k.kind, k.channel])));
  }
}
