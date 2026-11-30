# Вход в SPA без пароля (Kerberos SSO для API)

Сотрудник открывает Angular-приложение на доменном компьютере и попадает в него без ввода пароля. SPA сессий не использует, поэтому вход на сайте (`/site/sso`) для него не подходит: нужен второй вход, который проверяет ту же личность, но выдаёт токены API. Настройка Kerberos (SPN, keytab, браузеры) — в `KERBEROS-SSO.md`, здесь только то, что добавляется для API.

## Как это работает

```
SPA                      клиника (Apache + /api/v1)                 домен
 │ нет токена
 │ ── переход (не fetch) ──► GET /api/v1/auth/sso?redirect=&state=
 │                          Apache: Kerberos (auth_gssapi) ◄──────► билет браузера
 │                          PHP: REMOTE_USER → каталог → роли → одноразовый код
 │ ◄── 302 redirect#code=…&state=… ──
 │ POST /api/v1/auth/exchange {code}
 │ ◄── {access_token, refresh_token, …} ──
```

1. SPA без токена полным переходом открывает `GET /api/v1/auth/sso?redirect=<адрес SPA>&state=<случайная строка>`. Переход, а не `fetch`: Negotiate плохо сочетается с CORS и предзапросом, а у перехода верхнего уровня те же условия, что у `/site/sso`.
2. Apache закрывает этот адрес Kerberos и передаёт PHP `REMOTE_USER`. Сервер находит пользователя в каталоге, проверяет роли и право доступа к API (`accessMedadmin` или `accessDoctor`) — той же логикой, что вход на сайте.
3. Вместо сессии создаётся одноразовый код (живёт 60 секунд, в базе только SHA-256, привязан к адресу SPA), браузер возвращается на SPA: `redirect#code=…&state=…`. Фрагмент (`#`), а не query, чтобы код не попадал в логи и заголовок Referer.
4. SPA сверяет `state` и обменивает код: `POST /api/v1/auth/exchange {code}` → та же пара токенов, что при обычном входе (`user` в ответе тоже). Дальше всё как всегда: `Authorization: Bearer`, `POST /auth/refresh`.
5. Любая неудача возвращает на SPA с `#error=<код>&error_description=<текст>&state=…`: `sso_disabled` (выключено), `sso_failed` (нет билета, нет пользователя в каталоге или он отключён, каталог недоступен), `forbidden` (нет права на API). SPA показывает обычную форму входа по логину и паролю.

Токены после входа через домен действуют по настройке `api.sso_refresh_ttl_days` (7 дней, а не 14): пароль при таком входе не проверяется, поэтому повторная проверка Kerberos нужна чаще; сотрудник её не замечает.

## Привязка токенов к `auth_key`

Каждый токен запоминает хеш `auth_key` сотрудника. Если ключ сменился (смена пароля в кабинете администратора, перегенерация ключа), все его токены перестают работать сразу, не дожидаясь срока. Блокировка сотрудника (`status`) действует так же. Токены, выданные до обновления, ключа не имеют и принимаются до конца срока. Пароль, изменённый в AD, ключ в клинике не затрагивает: такой сотрудник отсекается на ближайшем входе через домен (по умолчанию через 7 дней) или блокировкой учётки.

Сотрудник может закрыть все свои входы: `POST /api/v1/auth/logout-all` → `{closed: N}`.

## Настройка сервера

1. Миграции (`php yii migrate`): таблица `api_sso_code`, колонки `api_token.key_hash` и `api_token.via`.
2. Настройки: `api.sso_enabled` = включено; адрес SPA в `api.cors_origins`; на сайте должен быть включён вход через домен (компонент `ldap`, `ssoEnabled`).
3. Apache: добавьте в виртуальный хост клиники (рядом с блоками для `/site/sso`; keytab и SPN те же, новый SPN не нужен):

```apache
<LocationMatch "^/api/v1/auth/sso$">
    AuthType GSSAPI
    AuthName "Вход через домен"
    GssapiCredStore keytab:/etc/apache2/medportal.keytab
    GssapiAllowedMech krb5
    GssapiLocalName On
    GssapiBasicAuth Off
    Require valid-user
    ErrorDocument 401 /api/v1/auth/sso-error
</LocationMatch>
```

`LocationMatch` с `$` защищает только этот адрес: `/api/v1/auth/sso-error` и `/api/v1/auth/exchange` должны оставаться открытыми для Apache. `ErrorDocument` показывает страницу, которая сразу возвращает браузер на SPA с `#error=sso_failed` (статус остаётся 401, чтобы браузер с билетом успел согласовать Negotiate). Без этой строки сотрудник без билета остаётся на стандартной странице ошибки Apache. После правки `systemctl reload apache2`.

4. Проверка с сервера (после `kinit <логин>@REALM`):

```bash
curl -s -o /dev/null -D - --negotiate -u : "https://<хост>/api/v1/auth/sso?redirect=https://<spa>/&state=0123456789abcdef0123"
```

Ожидается `302` и `Location: https://<spa>/#code=…&state=…`. Без билета — `401`. Адрес в кавычках обязателен.

## Безопасность

- `redirect` принимается только с адресом из `api.cors_origins` (схема, имя, порт совпадают); иначе — `400`, переход не выполняется.
- `state` (16–128 символов `A-Za-z0-9_-`) обязателен; SPA сравнивает его с сохранённым и игнорирует чужой ответ.
- Код одноразовый (сжигается атомарно), живёт 60 секунд и принимается только с заголовком `Origin` того адреса, которому выдан; 10 неудачных обменов с одного IP за 15 минут блокируют обмен.
- `REMOTE_USER` — переменная окружения веб-сервера, а не заголовок: клиент подделать её не может. Но адрес `/api/v1/auth/sso` обязан быть закрыт блоком выше: без него `REMOTE_USER` пуст и вход не выдаётся.
- Обычный вход по паролю остаётся запасным вариантом (ПК вне домена, сбой Kerberos).

## Пример для Angular (17+, standalone)

`auth.service.ts`:

```ts
import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import { environment } from '../environments/environment'; // apiUrl: 'https://clinic.local/api/v1'

interface Tokens { access_token: string; refresh_token: string; }

@Injectable({ providedIn: 'root' })
export class AuthService {
  readonly base = environment.apiUrl;
  private http = inject(HttpClient);
  private tokens: Tokens | null = JSON.parse(sessionStorage.getItem('tokens') ?? 'null');
  private refreshing: Promise<boolean> | null = null;

  get accessToken(): string | null { return this.tokens?.access_token ?? null; }

  /** Вызвать при старте (APP_INITIALIZER): обрабатывает возврат с SSO или запускает вход. */
  async init(): Promise<void> {
    const h = new URLSearchParams(location.hash.slice(1));
    if (h.has('code') || h.has('error')) {
      const expected = sessionStorage.getItem('sso_state');
      sessionStorage.removeItem('sso_state');
      history.replaceState(null, '', sessionStorage.getItem('return_to') ?? '/'); // убрать код из адреса
      if (h.get('state') !== expected) return;             // чужой ответ
      if (h.has('code')) { await this.exchange(h.get('code')!); return; }
      sessionStorage.setItem('sso_failed', h.get('error_description') ?? 'sso');
      return;                                              // дальше покажется форма входа
    }
    if (!this.tokens && !sessionStorage.getItem('sso_failed')) await this.startSso();
  }

  /** Полный переход на сервер клиники; Promise не завершается (страница уходит). */
  startSso(): Promise<never> {
    const state = crypto.randomUUID().replace(/-/g, '');
    sessionStorage.setItem('sso_state', state);
    sessionStorage.setItem('return_to', location.pathname + location.search);
    location.href = `${this.base}/auth/sso?` + new URLSearchParams({ redirect: location.origin + '/', state });
    return new Promise<never>(() => {});
  }

  private async exchange(code: string): Promise<void> {
    const r = await firstValueFrom(this.http.post<{ data: Tokens }>(`${this.base}/auth/exchange`, { code }));
    this.save(r.data);
  }

  /** Обновить токены; false — refresh недействителен (тогда нужен новый вход). Параллельные вызовы объединяются. */
  refresh(): Promise<boolean> {
    this.refreshing ??= (async () => {
      try {
        const r = await firstValueFrom(this.http.post<{ data: Tokens }>(`${this.base}/auth/refresh`, { refresh_token: this.tokens?.refresh_token }));
        this.save(r.data);
        return true;
      } catch { this.save(null); return false; }
      finally { this.refreshing = null; }
    })();
    return this.refreshing;
  }

  /** Токены кончились: для домена — снова через SSO (незаметно), если SSO уже не удался — форма входа. */
  async relogin(): Promise<void> {
    this.save(null);
    if (!sessionStorage.getItem('sso_failed')) await this.startSso();
  }

  private save(t: Tokens | null): void {
    this.tokens = t;
    t ? sessionStorage.setItem('tokens', JSON.stringify(t)) : sessionStorage.removeItem('tokens');
  }
}
```

`auth.interceptor.ts`:

```ts
import { HttpInterceptorFn } from '@angular/common/http';
import { inject } from '@angular/core';
import { catchError, EMPTY, from, switchMap, throwError } from 'rxjs';
import { AuthService } from './auth.service';

export const authInterceptor: HttpInterceptorFn = (req, next) => {
  const auth = inject(AuthService);
  if (!req.url.startsWith(auth.base) || /\/auth\/(login|refresh|exchange|sso)/.test(req.url)) return next(req);
  const withToken = () => auth.accessToken ? req.clone({ setHeaders: { Authorization: `Bearer ${auth.accessToken}` } }) : req;
  return next(withToken()).pipe(
    catchError(err => {
      if (err.status !== 401) return throwError(() => err);
      return from(auth.refresh()).pipe(switchMap(ok => {
        if (ok) return next(withToken());
        auth.relogin();
        return EMPTY;
      }));
    }),
  );
};
```

`app.config.ts`:

```ts
export const appConfig: ApplicationConfig = {
  providers: [
    provideRouter(routes),
    provideHttpClient(withInterceptors([authInterceptor])),
    { provide: APP_INITIALIZER, multi: true, deps: [AuthService], useFactory: (a: AuthService) => () => a.init() },
  ],
};
```

Форма входа по паролю (запасной путь) вызывает `POST /auth/login` и после успеха убирает флаг `sso_failed`. Токены в примере лежат в `sessionStorage` (исчезают при закрытии вкладки); при строгих требованиях хранят только access в памяти, а повторный вход после перезагрузки идёт через SSO — для доменных сотрудников это те же пол-секунды.

## Почему при ошибке Kerberos сработал «не тот» адрес

При `ErrorDocument 401` Apache делает внутренний переход на `/api/v1/auth/sso-error`, но `REQUEST_URI` остаётся прежним (`/api/v1/auth/sso?redirect=…`), а `QUERY_STRING` становится пустым. Yii выбирает маршрут по `REQUEST_URI`, поэтому вместо страницы ошибки запускался `auth/sso` без параметров и отвечал 400. Теперь `auth/sso` узнаёт такой переход по `REDIRECT_STATUS=401` и отдаёт страницу ошибки (возврат на SPA с `#error=sso_failed`); параметры `redirect` и `state` при пустом `QUERY_STRING` берутся из `REDIRECT_QUERY_STRING` или из `REQUEST_URI`.
