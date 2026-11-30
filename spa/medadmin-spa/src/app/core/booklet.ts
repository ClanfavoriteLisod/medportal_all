import { Injectable, inject, signal } from '@angular/core';
import { DomSanitizer, SafeHtml } from '@angular/platform-browser';
import { Api, errText } from './api';
import { Toasts } from './toast';

/** Буклет для пациента в модальном окне: страницу собирает сервер (язык, логотип, QR, кнопка «Печать» внутри страницы); из окна же буклет можно отправить пациенту на почту. */
@Injectable({ providedIn: 'root' })
export class Booklet {
  private sanitizer = inject(DomSanitizer);
  private api = inject(Api);
  private toasts = inject(Toasts);
  /** Страница буклета; null — окно закрыто. */
  readonly page = signal<SafeHtml | null>(null);
  readonly sending = signal(false);
  private mailPath = '';

  /** @param mailPath адрес отправки буклета на почту пациента (POST), например `/patients/5/cabinet/booklet-email` */
  open(html: string, mailPath: string): void {
    this.mailPath = mailPath;
    this.page.set(this.sanitizer.bypassSecurityTrustHtml(html));
  }

  close(): void { this.page.set(null); }

  /** @param toMe true — письмо уходит вошедшему сотруднику, а не пациенту */
  async sendMail(toMe = false): Promise<void> {
    if (!this.mailPath || this.sending()) { return; }
    this.sending.set(true);
    try {
      const { data } = await this.api.post<{ message: string }>(this.mailPath, toMe ? { to: 'me' } : {});
      this.toasts.ok(data.message);
    } catch (e) {
      this.toasts.error(errText(e));
    } finally {
      this.sending.set(false);
    }
  }
}
