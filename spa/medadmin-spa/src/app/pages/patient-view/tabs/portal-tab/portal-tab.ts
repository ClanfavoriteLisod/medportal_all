import { Component, effect, inject, input, output, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { Api, ApiError, errText } from '../../../../core/api';
import { Cabinet, Credentials, Share } from '../../../../core/models';
import { Toasts } from '../../../../core/toast';
import { Booklet } from '../../../../core/booklet';
import { BytesPipe, DtPipe } from '../../../../core/format';
import { I18n } from '../../../../core/i18n';
import { TPipe } from '../../../../core/t.pipe';
import { QrCode } from '../../../../shared/qr-code/qr-code';

/** Вкладка «Кабінет на порталі»: регистрация, контакты и уведомления, пароль и ссылка входа, ссылки «поделиться». */
@Component({
  selector: 'app-portal-tab',
  imports: [FormsModule, BytesPipe, DtPipe, TPipe, QrCode],
  templateUrl: './portal-tab.html',
})
export class PortalTab {
  private i18n = inject(I18n);
  patientId = input.required<number>();
  changed = output<void>();
  cabinet = signal<Cabinet | null>(null);
  shares = signal<Share[]>([]);
  readonly kinds = ['clinic', 'patient'] as const;

  /** Ссылки клиники (по одной на исследование, без срока) и ссылки, которыми пациент поделился. */
  byKind(kind: 'clinic' | 'patient'): Share[] { return this.shares().filter((x) => (kind === 'clinic') === (x.source === 'clinic')); }
  creds = signal<Credentials | null>(null);
  fields = signal<Record<string, string>>({});
  loading = signal(true);
  phone = '';
  notifyPhone = '';
  notifyEmail = '';
  sms = false;
  email = false;
  private api = inject(Api);
  private toasts = inject(Toasts);
  private booklet = inject(Booklet);

  constructor() { effect(() => { void this.load(); }); }

  async register(): Promise<void> { await this.call(() => this.api.post(`/patients/${this.pid}/cabinet`), true); }
  async setStatus(status: string): Promise<void> { await this.call(() => this.api.patch(`/patients/${this.pid}/cabinet`, { status })); }
  /** Время окончания блокировки входа «чч:мм» для плашки. */
  lockTime(ts: number): string {
    const d = new Date(ts * 1000);
    return `${String(d.getHours()).padStart(2, '0')}:${String(d.getMinutes()).padStart(2, '0')}`;
  }

  /** Буклет с данными для входа: страницу собирает сервер (выбранный язык, логотип, QR); открывается в модальном окне. */
  async printBooklet(): Promise<void> {
    try {
      const html = (await this.api.get<{ html: string }>(`/patients/${this.pid}/cabinet/booklet`)).data.html;
      this.booklet.open(html, `/patients/${this.pid}/cabinet/booklet-email`);
    } catch (e) {
      this.toasts.error(errText(e));
    }
  }

  /** Название исследования без даты: модальность и описание (запасной вариант — подпись из журнала). */
  studyTitle(s: Share): string {
    const t = [s.info?.modality, s.info?.description].filter((x) => !!x).join(' ').trim();
    return t || s.study_label;
  }

  /** Дата исследования: дд.мм.гггг (без времени) из «гггг-мм-дд чч:мм». */
  studyDate(s: Share): string {
    const m = /^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/.exec(s.info?.date ?? '');
    return m ? `${m[3]}.${m[2]}.${m[1]}` : '—';
  }

  /** Буклет исследования (QR-код и ссылка): страницу собирает сервер, открывается в модальном окне. */
  async printStudyBooklet(uid: string): Promise<void> {
    try {
      const html = (await this.api.get<{ html: string }>(`/patients/${this.pid}/studies/${uid}/booklet`)).data.html;
      this.booklet.open(html, `/patients/${this.pid}/studies/${uid}/booklet-email`);
    } catch (e) {
      this.toasts.error(errText(e));
    }
  }

  async unlock(): Promise<void> { await this.call(() => this.api.post(`/patients/${this.pid}/cabinet/unlock`)); }

  async removeCabinet(): Promise<void> {
    if (confirm(this.i18n.t('Удалить кабинет пациента на портале? Пациент потеряет доступ.'))) {
      await this.call(() => this.api.delete(`/patients/${this.pid}/cabinet`), true);
    }
  }

  async issue(what: 'password' | 'link'): Promise<void> {
    await this.call(() => this.api.post<any>(`/patients/${this.pid}/cabinet/${what}`), false, true);
  }

  async showCreds(quiet = false): Promise<void> {
    try {
      this.creds.set((await this.api.get<Credentials>(`/patients/${this.pid}/cabinet/credentials`)).data);
    } catch (e) {
      if (!quiet) { this.toasts.error(errText(e)); }
    }
  }

  async openAsPatient(): Promise<void> {
    try {
      window.open((await this.api.post<{ url: string }>(`/patients/${this.pid}/cabinet/open`)).data.url, '_blank');
    } catch (e) {
      this.toasts.error(errText(e));
    }
  }

  async saveContacts(): Promise<void> {
    this.fields.set({});
    try {
      const r = await this.api.patch<Cabinet | null>(`/patients/${this.pid}/cabinet`, {
        phone: this.phone, notify_phone: this.notifyPhone, notify_email: this.notifyEmail, sms_enabled: this.sms, email_enabled: this.email,
      });
      const hadPassword = !!this.cabinet()?.password_issued_at;
      this.apply(r.data);
      await this.showCreds(true); // при первом номере пароль выдаётся автоматически — показать его
      this.toasts.ok(this.i18n.t(!hadPassword && r.data?.password_issued_at ? 'Телефон сохранён, пароль для входа выдан автоматически.' : 'Сохранено.'));
    } catch (e) {
      if (e instanceof ApiError && Object.keys(e.fields).length) { this.fields.set(e.fields); }
      this.toasts.error(errText(e));
    }
  }

  async close(s: Share): Promise<void> {
    if (!confirm(this.i18n.t('Закрыть эту ссылку? У тех, у кого она есть, она перестанет открываться.'))) { return; }
    try {
      const r = await this.api.post<{ closed: number }>(`/patients/${this.pid}/shares/close`, { study_uid: s.study_uid, tag: s.tag });
      this.toasts.ok(this.i18n.t('Закрыто ссылок: {n}.', { n: r.data.closed }));
      await this.loadShares();
    } catch (e) {
      this.toasts.error(errText(e));
    }
  }

  async copy(url: string): Promise<void> {
    await navigator.clipboard.writeText(url);
    this.toasts.ok(this.i18n.t('Ссылка скопирована.'));
  }

  private get pid(): number { return this.patientId(); }

  /** Действие над кабинетом: сообщение — всплывающим; после него кабинет перечитывается (и при необходимости карточка пациента целиком). */
  private async call(fn: () => Promise<{ data: any }>, reloadPatient = false, withCreds = false): Promise<void> {
    try {
      const { data } = await fn();
      this.toasts.show(data?.level ?? 'success', data?.message ?? 'Готово.');
      await this.load(true);
      if (reloadPatient) { this.changed.emit(); }
    } catch (e) {
      this.toasts.error(errText(e));
    }
  }

  private apply(c: Cabinet | null): void {
    this.cabinet.set(c);
    if (c) {
      this.phone = c.phone ?? '';
      this.notifyPhone = c.notify_phone ?? '';
      this.notifyEmail = c.notify_email ?? '';
      this.sms = c.sms_enabled;
      this.email = c.email_enabled;
    }
  }

  private async loadShares(): Promise<void> {
    this.shares.set((await this.api.get<Share[]>(`/patients/${this.pid}/shares`)).data);
  }

  private async load(quiet = false): Promise<void> {
    if (!quiet) { this.loading.set(true); }
    try {
      const cab = (await this.api.get<Cabinet | null>(`/patients/${this.pid}/cabinet`)).data;
      this.apply(cab);
      if (cab) { await this.showCreds(true); } else { this.creds.set(null); }
      await this.loadShares();
    } catch (e) {
      this.toasts.error(errText(e));
    } finally {
      this.loading.set(false);
    }
  }
}
