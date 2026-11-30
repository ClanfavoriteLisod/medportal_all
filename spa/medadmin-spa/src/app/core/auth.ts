import { HttpClient } from '@angular/common/http';
import { Injectable, computed, inject, signal } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import { Config } from './config';
import { tr } from './i18n';
import { Page, Tokens, User } from './models';

/**
 * Вход: прозрачный (Kerberos через /auth/sso и обмен одноразового кода) или по логину и паролю. Токены хранятся в sessionStorage
 * (исчезают при закрытии вкладки; после перезагрузки доменный сотрудник снова входит через SSO незаметно). Подробно — docs/API-SSO.md клиники.
 */
@Injectable({ providedIn: 'root' })
export class Auth {
  private http = inject(HttpClient);
  private cfg = inject(Config);
  private tokens: Tokens | null = JSON.parse(sessionStorage.getItem('tokens') ?? 'null');
  private refreshing: Promise<boolean> | null = null;

  readonly user = signal<User | null>(null);
  /** Множество прав и ролей пользователя с сервера (с учётом «Дивитись як»). */
  private readonly rights = computed(() => new Set(this.user()?.can ?? []));
  readonly isSystem = computed(() => this.can('manageSystem'));
  /** Роль, очами которой IT смотрит данные («Дивитись як»); пусто — свои права. Хранится на время вкладки и уходит заголовком X-View-As. */
  readonly viewAs = signal<string>(sessionStorage.getItem('view_as') ?? '');
  /** Сообщение, почему вход через домен не удался (показывается на форме входа). */
  readonly ssoMessage = signal<string | null>(sessionStorage.getItem('sso_failed'));

  /**
   * Проверка доступа как `Yii::$app->user->can()`: есть ли у пользователя право или роль с таким именем. Права приходят с сервера в `/auth/me`
   * (уже с учётом выбранной роли «Дивитись як»); сервер всё равно проверяет каждое действие сам — это лишь способ не показывать лишнего.
   */
  can(permission: string): boolean {
    return this.rights().has(permission);
  }

  /** Выбрать роль для просмотра (пустая строка — «я сам»); страница перезагружается, чтобы все данные и права читались заново. */
  setViewAs(role: string): void {
    if (role) { sessionStorage.setItem('view_as', role); } else { sessionStorage.removeItem('view_as'); }
    this.viewAs.set(role);
    location.reload();
  }

  get accessToken(): string | null { return this.tokens?.access_token ?? null; }
  get signedIn(): boolean { return this.tokens !== null; }

  /** При старте приложения: разобрать возврат с SSO, подтянуть сотрудника. Если токена нет — вход через домен. */
  async init(): Promise<void> {
    const h = new URLSearchParams(location.hash.slice(1));
    if (h.has('code') || h.has('error')) {
      const expected = sessionStorage.getItem('sso_state');
      sessionStorage.removeItem('sso_state');
      const back = sessionStorage.getItem('return_to') || location.pathname;
      history.replaceState(null, '', back.startsWith('/login') ? '/' : back);
      if (h.get('state') === expected) {
        if (h.has('code')) {
          try { await this.exchange(h.get('code')!); } catch (e) { console.error('SSO exchange failed', e); this.setSsoFailed(tr('Не удалось завершить вход через домен: {error}', { error: describeError(e) })); }
        } else {
          this.setSsoFailed(h.get('error_description') ?? tr('Вход через домен недоступен.'));
        }
      }
    }
    if (this.tokens && !this.user()) { // после обмена кода сотрудник уже известен
      await this.loadUser();
    }
  }

  /** Нужен ли автоматический переход на SSO (токена нет и вход через домен ещё не пробовали неудачно). */
  get shouldStartSso(): boolean { return this.tokens === null && !sessionStorage.getItem('sso_failed'); }

  /** Полный переход на сервер клиники (Negotiate плохо работает через fetch и CORS); Promise не завершается — страница уходит. */
  startSso(): Promise<never> {
    const state = crypto.randomUUID().replace(/-/g, '');
    sessionStorage.setItem('sso_state', state);
    // со страницы входа возвращаемся на главную: иначе после успешного входа остались бы на форме
    const here = location.pathname + location.search;
    sessionStorage.setItem('return_to', location.pathname.startsWith('/login') ? '/' : here);
    sessionStorage.removeItem('sso_failed');
    location.href = `${this.cfg.apiUrl}/auth/sso?` + new URLSearchParams({ redirect: location.origin + '/', state });
    return new Promise<never>(() => {});
  }

  async login(username: string, password: string): Promise<void> {
    const r = await firstValueFrom(this.http.post<Page<Tokens>>(`${this.cfg.apiUrl}/auth/login`, { username, password, device: 'medadmin-spa' }));
    this.save(r.data);
    this.user.set(r.data.user ?? null);
    sessionStorage.removeItem('sso_failed');
    this.ssoMessage.set(null);
  }

  async logout(): Promise<void> {
    try { await firstValueFrom(this.http.post(`${this.cfg.apiUrl}/auth/logout`, {})); } catch { /* токен уже недействителен */ }
    this.save(null);
    this.user.set(null);
    // после явного выхода автоматический SSO не запускаем: иначе сотрудник сразу вошёл бы снова
    sessionStorage.setItem('sso_failed', tr('Вы вышли. Войдите заново.'));
    this.ssoMessage.set(tr('Вы вышли. Войдите заново.'));
  }

  /** Обновить токены; false — refresh недействителен. Параллельные вызовы объединяются. */
  refresh(): Promise<boolean> {
    this.refreshing ??= (async () => {
      try {
        const r = await firstValueFrom(this.http.post<Page<Tokens>>(`${this.cfg.apiUrl}/auth/refresh`, { refresh_token: this.tokens?.refresh_token }));
        this.save({ ...r.data });
        return true;
      } catch {
        this.save(null);
        return false;
      } finally {
        this.refreshing = null;
      }
    })();
    return this.refreshing;
  }

  /** Токены кончились: доменный сотрудник возвращается через SSO, остальным — форма входа. */
  async relogin(): Promise<void> {
    this.save(null);
    this.user.set(null);
    if (!sessionStorage.getItem('sso_failed')) {
      await this.startSso();
    }
    location.assign('/login');
  }

  private async exchange(code: string): Promise<void> {
    const r = await firstValueFrom(this.http.post<Page<Tokens>>(`${this.cfg.apiUrl}/auth/exchange`, { code, device: 'medadmin-spa' }));
    this.save(r.data);
    this.user.set(r.data.user ?? null);
  }

  private async loadUser(): Promise<void> {
    try {
      const r = await firstValueFrom(this.http.get<Page<User>>(`${this.cfg.apiUrl}/auth/me`));
      this.user.set(r.data);
    } catch {
      if (this.viewAs()) {
        // у выбранной роли нет доступа к API — возвращаем свои права, иначе IT не смог бы переключиться обратно
        sessionStorage.removeItem('view_as');
        this.viewAs.set('');
        await this.loadUser();
        return;
      }
      this.user.set(null);
    }
  }

  private setSsoFailed(msg: string): void {
    sessionStorage.setItem('sso_failed', msg);
    this.ssoMessage.set(msg);
  }

  private save(t: Tokens | null): void {
    // user в ответе входа в токены не сохраняем
    this.tokens = t ? { access_token: t.access_token, refresh_token: t.refresh_token, expires_in: t.expires_in } : null;
    this.tokens ? sessionStorage.setItem('tokens', JSON.stringify(this.tokens)) : sessionStorage.removeItem('tokens');
  }
}

/** Кратко о причине сбоя запроса: статус и сообщение сервера; статус 0 — запрос не дошёл (сеть, CORS, сертификат). */
function describeError(e: unknown): string {
  const err = e as { status?: number; error?: { error?: { message?: string } } };
  if (err?.status === 0) { return tr('сервер недоступен или заблокировано CORS (см. консоль браузера)'); }
  return `HTTP ${err?.status ?? '?'}${err?.error?.error?.message ? ': ' + err.error.error.message : ''}`;
}
