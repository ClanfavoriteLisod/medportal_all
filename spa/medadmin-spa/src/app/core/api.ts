import { tr } from './i18n';
import { HttpClient, HttpErrorResponse, HttpParams } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import { Config } from './config';
import { Page } from './models';

/** Ошибка API в виде {error:{code,message,fields}}; сетевая ошибка — status 0. */
export class ApiError extends Error {
  constructor(public status: number, public code: string, message: string, public fields: Record<string, string> = {}) {
    super(message);
  }
}

/** Тонкая обёртка над HttpClient: адрес API из config.json, разбор {data, meta} и ошибок. Токен подставляет interceptor. */
@Injectable({ providedIn: 'root' })
export class Api {
  private http = inject(HttpClient);
  private cfg = inject(Config);

  get base(): string { return this.cfg.apiUrl; }

  get<T>(path: string, params: Record<string, any> = {}): Promise<Page<T>> {
    return this.call<T>('GET', path, undefined, params);
  }
  post<T>(path: string, body: any = {}): Promise<Page<T>> { return this.call<T>('POST', path, body); }
  put<T>(path: string, body: any = {}): Promise<Page<T>> { return this.call<T>('PUT', path, body); }
  patch<T>(path: string, body: any = {}): Promise<Page<T>> { return this.call<T>('PATCH', path, body); }
  delete<T>(path: string, body?: any): Promise<Page<T>> { return this.call<T>('DELETE', path, body); }

  /** Файл как blob (токен нужен в заголовке, поэтому ссылкой <a href> файл не открыть). */
  async blob(path: string, params: Record<string, any> = {}): Promise<Blob> {
    try {
      return await firstValueFrom(this.http.get(this.base + path, { params: this.params(params), responseType: 'blob' }));
    } catch (e) {
      throw await this.fail(e);
    }
  }

  private async call<T>(method: string, path: string, body?: any, params: Record<string, any> = {}): Promise<Page<T>> {
    try {
      const r = await firstValueFrom(this.http.request<Page<T>>(method, this.base + path, { body, params: this.params(params) }));
      return { data: r.data, meta: r.meta ?? {} };
    } catch (e) {
      throw await this.fail(e);
    }
  }

  private params(p: Record<string, any>): HttpParams {
    let hp = new HttpParams();
    for (const [k, v] of Object.entries(p)) {
      if (v !== null && v !== undefined && v !== '' && v !== false) {
        hp = hp.set(k, v === true ? '1' : String(v));
      }
    }
    return hp;
  }

  private async fail(e: unknown): Promise<ApiError> {
    if (e instanceof ApiError) { return e; }
    if (e instanceof HttpErrorResponse) {
      let body: any = e.error;
      if (body instanceof Blob) { // ошибка при запросе файла приходит блобом
        try { body = JSON.parse(await body.text()); } catch { body = null; }
      }
      const err = body?.error;
      return new ApiError(e.status, err?.code ?? (e.status === 0 ? 'network' : 'error'),
        err?.message ?? (e.status === 0 ? tr('Нет связи с сервером клиники.') : tr('Ошибка {code}', { code: e.status })), err?.fields ?? {});
    }
    return new ApiError(0, 'error', String((e as Error)?.message ?? e));
  }
}

/** Текст ошибки для показа сотруднику. */
export function errText(e: unknown): string {
  return e instanceof ApiError ? e.message : String((e as Error)?.message ?? e);
}
