import { Injectable, inject } from '@angular/core';
import { Api } from './api';
import { Config } from './config';

/** Событие `update` хаба: тема и её данные (null — данных нет). */
export interface LiveMessage<T = any> { topic: string; data: T | null; }

/** Состояние подключения: live — поток открыт; down — оборвался, идёт переподключение (экран опрашивает сам); off — живые обновления недоступны. */
export type LiveState = 'live' | 'down' | 'off';

export interface LiveHandle {
  /** Сменить список тем: поток переоткрывается только если список изменился. */
  setTopics(topics: string[]): void;
  close(): void;
}

export interface LiveOptions {
  topics: string[];
  onUpdate(msg: LiveMessage): void;
  onState(state: LiveState): void;
}

/**
 * Живые обновления (SSE) от хаба клиники. Билет подключения берётся обычным запросом с токеном (POST /live/ticket), сам поток читается через
 * fetch с потоковым чтением (EventSource не подходит: на каждое переподключение нужен новый одноразовый билет). Потеряли связь — переподключаемся
 * с нарастающей паузой, а экран тем временем опрашивает как обычно; 404 на билет (живые обновления выключены) — больше не пробуем.
 */
@Injectable({ providedIn: 'root' })
export class Live {
  private api = inject(Api);
  private cfg = inject(Config);

  watch(opts: LiveOptions): LiveHandle {
    let topics = opts.topics;
    let abort: AbortController | null = null;
    let timer: ReturnType<typeof setTimeout> | null = null;
    let closed = false;
    let off = false;
    let restart = false;
    let delay = 3000;
    let hiddenTimer: ReturnType<typeof setTimeout> | null = null;

    const run = async (): Promise<void> => {
      if (closed || off || timer || topics.length === 0 || document.hidden) { return; }
      const mine = new AbortController();
      abort = mine;
      try {
        const t = (await this.api.post<{ ticket: string; path: string }>('/live/ticket', { topics })).data;
        const url = new URL(this.cfg.liveUrl || t.path, this.cfg.apiOrigin);
        url.searchParams.set('ticket', t.ticket);
        const r = await fetch(url, { cache: 'no-store', signal: mine.signal, headers: { Accept: 'text/event-stream' } });
        if (!r.ok || !r.body) { throw new Error('stream ' + r.status); }
        delay = 3000;
        opts.onState('live');
        await this.read(r.body, opts.onUpdate);
      } catch (e) {
        const status = (e as { status?: number }).status;
        if (status === 404 || status === 401 || status === 403) { off = true; opts.onState('off'); } // выключено или нет прав: опрос остаётся навсегда
      }
      abort = null;
      if (closed || off) { return; }
      if (restart) { restart = false; void run(); return; }
      opts.onState('down');
      timer = setTimeout(() => { timer = null; void run(); }, delay);
      delay = Math.min(delay * 2, 30000);
    };

    // скрытая вкладка поток не держит: через минуту закрываем, при возврате открываем снова
    const onVisibility = (): void => {
      if (document.hidden) {
        hiddenTimer = setTimeout(() => abort?.abort(), 60000);
      } else {
        if (hiddenTimer) { clearTimeout(hiddenTimer); }
        if (!abort && !timer) { void run(); }
      }
    };
    document.addEventListener('visibilitychange', onVisibility);
    void run();

    return {
      setTopics: (next: string[]) => {
        if (next.join('|') === topics.join('|')) { return; }
        topics = next;
        if (abort) { restart = true; abort.abort(); } else { void run(); }
      },
      close: () => {
        closed = true;
        document.removeEventListener('visibilitychange', onVisibility);
        if (timer) { clearTimeout(timer); }
        if (hiddenTimer) { clearTimeout(hiddenTimer); }
        abort?.abort();
      },
    };
  }

  /** Читает поток SSE и отдаёт события `update`; возвращается, когда поток закончился. */
  private async read(body: ReadableStream<Uint8Array>, onUpdate: (m: LiveMessage) => void): Promise<void> {
    const reader = body.getReader();
    const dec = new TextDecoder();
    let buf = '';
    for (;;) {
      const { done, value } = await reader.read();
      if (done) { return; }
      buf += dec.decode(value, { stream: true });
      let i: number;
      while ((i = buf.indexOf('\n\n')) >= 0) {
        const msg = parseBlock(buf.slice(0, i));
        buf = buf.slice(i + 2);
        if (msg) { onUpdate(msg); }
      }
    }
  }
}

/** Разбор одного блока SSE (`event: update` + `data: {...}`); прочие события и комментарии (`: ping`) пропускаются. */
export function parseBlock(block: string): LiveMessage | null {
  let event = 'message';
  const data: string[] = [];
  for (const line of block.split('\n')) {
    if (line.startsWith('event:')) { event = line.slice(6).trim(); }
    else if (line.startsWith('data:')) { data.push(line.slice(5).replace(/^ /, '')); }
  }
  if (event !== 'update' || data.length === 0) { return null; }
  try { return JSON.parse(data.join('\n')) as LiveMessage; } catch { return null; }
}
