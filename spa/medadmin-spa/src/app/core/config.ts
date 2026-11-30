import { Injectable } from '@angular/core';

/** Настройки развёртывания: читаются из /config.json при старте, поэтому адрес API меняется без пересборки приложения. */
@Injectable({ providedIn: 'root' })
export class Config {
  apiUrl = '';
  appName = 'Мед.адміністратор';
  /** Необязательный полный адрес потока живых обновлений (если хаб отдаётся не с сервера API); пусто — `<сервер API>/live/stream`. */
  liveUrl = '';

  /** Адрес сервера API без пути (схема://хост:порт): от него строится адрес потока. */
  get apiOrigin(): string {
    try { return new URL(this.apiUrl, location.href).origin; } catch { return location.origin; }
  }

  async load(): Promise<void> {
    const r = await fetch('config.json', { cache: 'no-store' });
    if (!r.ok) {
      throw new Error('Не вдалося прочитати config.json');
    }
    const c = await r.json();
    this.apiUrl = String(c.apiUrl ?? '').replace(/\/+$/, '');
    this.appName = String(c.appName ?? this.appName);
    this.liveUrl = String(c.liveUrl ?? '');
  }

  /**
   * Общий CSS кабинета подключается с сервера API (GET /style.css): это тот же файл, что использует основной портал, поэтому вид совпадает
   * без копии стилей в SPA. Ждём загрузки (не дольше 4 с), чтобы страница не мигала без оформления; сбой не фатален.
   */
  async loadStyle(): Promise<void> {
    await new Promise<void>((resolve) => {
      const link = document.createElement('link');
      link.rel = 'stylesheet';
      link.href = `${this.apiUrl}/style.css`;
      const done = (): void => resolve();
      link.onload = done;
      link.onerror = () => { console.warn('Не вдалося завантажити стилі з сервера API'); done(); };
      setTimeout(done, 4000);
      document.head.appendChild(link);
    });
  }
}
