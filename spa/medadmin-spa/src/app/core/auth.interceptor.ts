import { HttpInterceptorFn } from '@angular/common/http';
import { inject } from '@angular/core';
import { catchError, from, switchMap, throwError } from 'rxjs';
import { Auth } from './auth';
import { Config } from './config';

/** Подставляет Bearer; при 401 один раз обновляет токены и повторяет запрос, если не вышло — возвращает на вход. */
export const authInterceptor: HttpInterceptorFn = (req, next) => {
  const auth = inject(Auth);
  const base = inject(Config).apiUrl;
  if (!req.url.startsWith(base)) {
    return next(req);
  }
  // язык ответов сервера (сообщения об ошибках, подписи) — тот, что выбран в интерфейсе
  req = req.clone({ setHeaders: { 'X-Language': localStorage.getItem('lang') || 'uk-UA' } });
  if (/\/auth\/(login|refresh|exchange|sso)/.test(req.url)) {
    return next(req);
  }
  const withToken = () => {
    if (!auth.accessToken) { return req; }
    const headers: Record<string, string> = { Authorization: `Bearer ${auth.accessToken}` };
    if (auth.viewAs()) { headers['X-View-As'] = auth.viewAs(); } // сервер учитывает его только у настоящего IT
    return req.clone({ setHeaders: headers });
  };
  return next(withToken()).pipe(
    catchError((err) => {
      if (err.status !== 401) {
        return throwError(() => err);
      }
      return from(auth.refresh()).pipe(
        switchMap((ok) => {
          if (ok) {
            return next(withToken());
          }
          auth.relogin();
          return throwError(() => err);
        }),
      );
    }),
  );
};
