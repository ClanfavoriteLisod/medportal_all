import { HttpClient } from '@angular/common/http';
import { Injectable, inject, signal } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import { Config } from './config';
import { Page } from './models';

/**
 * Переводы интерфейса. Словарь общий с основным порталом и лежит на сервере (GET /i18n/<язык>): ключ — русский текст, значение — перевод.
 * Нет перевода (или язык русский) — показывается сам ключ. Язык переключается перезагрузкой страницы, поэтому словарь читается один раз при старте.
 */
let current: I18n | null = null;

/** Перевод вне Angular-контекста (функции и классы без внедрения зависимостей). */
export function tr(key: string, params?: Record<string, string | number | null | undefined>): string { return current ? current.t(key, params) : key; }

@Injectable({ providedIn: 'root' })
export class I18n {
  constructor() { current = this; }

  private http = inject(HttpClient);
  private cfg = inject(Config);

  static readonly DEFAULT = 'uk-UA';
  readonly lang = signal<string>(localStorage.getItem('lang') || I18n.DEFAULT);
  readonly languages = signal<Record<string, string>>({ 'uk-UA': 'Українська', 'ru-RU': 'Русский', 'en-US': 'English' });
  private dict: Record<string, string> = {};

  /** Загрузить словарь языка; сбой не фатален (останутся русские ключи). */
  async load(lang: string = this.lang()): Promise<void> {
    try {
      const r = await firstValueFrom(this.http.get<Page<{ language: string; messages: Record<string, string> }>>(`${this.cfg.apiUrl}/i18n/${lang}`));
      this.dict = r.data.messages ?? {};
      this.lang.set(lang);
      localStorage.setItem('lang', lang);
      const langs = (r.meta as { languages?: Record<string, string> } | undefined)?.languages;
      if (langs) { this.languages.set(langs); }
      document.documentElement.lang = lang.slice(0, 2);
      document.documentElement.translate = false;
    } catch {
      console.warn('Не вдалося завантажити переклади');
    }
  }

  /** Перевод по русскому ключу; `{имя}` в тексте заменяется значением из params. */
  t(key: string, params?: Record<string, string | number | null | undefined>): string {
    let s = this.dict[key] ?? key;
    if (params) {
      for (const [k, v] of Object.entries(params)) { s = s.split(`{${k}}`).join(String(v ?? '')); }
    }
    return s;
  }

  /** Выбрать язык: запоминаем в браузере, для вошедшего — ещё и в профиле (общий с порталом); затем страница перезагружается. */
  async set(lang: string, signedIn: boolean): Promise<void> {
    localStorage.setItem('lang', lang);
    if (signedIn) {
      try { await firstValueFrom(this.http.put(`${this.cfg.apiUrl}/auth/language`, { language: lang })); } catch { /* язык браузера всё равно сохранён */ }
    }
    location.reload();
  }
}
