import { Pipe, PipeTransform, inject } from '@angular/core';
import { I18n } from './i18n';

const p2 = (n: number) => String(n).padStart(2, '0');

/** Unix-секунды → «дд.мм.гггг чч:мм» (местное время браузера). */
@Pipe({ name: 'dt' })
export class DtPipe implements PipeTransform {
  transform(v: number | null | undefined, withTime = true, withSeconds = false): string {
    if (!v) { return '—'; }
    const d = new Date(v * 1000);
    const date = `${p2(d.getDate())}.${p2(d.getMonth() + 1)}.${d.getFullYear()}`;
    return withTime ? `${date} ${p2(d.getHours())}:${p2(d.getMinutes())}${withSeconds ? ':' + p2(d.getSeconds()) : ''}` : date;
  }
}

/** Байты → «12,3 МБ». */
@Pipe({ name: 'bytes' })
export class BytesPipe implements PipeTransform {
  private i18n = inject(I18n);
  transform(v: number | null | undefined): string {
    if (v === null || v === undefined) { return '—'; }
    const u = ['Б', 'КБ', 'МБ', 'ГБ', 'ТБ'].map((x) => this.i18n.t(x));
    let i = 0;
    let n = v;
    while (n >= 1024 && i < u.length - 1) { n /= 1024; i++; }
    return (i === 0 ? String(n) : n.toFixed(1).replace('.', ',')) + ' ' + u[i];
  }
}

/** «2026-11-17 10:30:00» → «17.11.2026 10:30». */
@Pipe({ name: 'mis' })
export class MisDatePipe implements PipeTransform {
  transform(v: string | null | undefined): string {
    const m = /^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/.exec(v ?? '');
    return m ? `${m[3]}.${m[2]}.${m[1]}` + (m[4] ? ` ${m[4]}:${m[5]}` : '') : (v ?? '—');
  }
}

/** Скачать или открыть blob (файл документа или отправки). */
export function openBlob(blob: Blob, name: string, download: boolean): void {
  const url = URL.createObjectURL(blob);
  if (download) {
    const a = document.createElement('a');
    a.href = url;
    a.download = name;
    a.click();
  } else {
    window.open(url, '_blank');
  }
  setTimeout(() => URL.revokeObjectURL(url), 60_000);
}

/** Прокрутить к строке по её id (ждёт, пока вкладка загрузит данные) и мягко подсветить рамку — как «К исследованию» на портале. */
export function focusRow(id: string, tries = 40): void {
  const el = document.getElementById(id);
  if (!el) {
    if (tries > 0) { setTimeout(() => focusRow(id, tries - 1), 150); }
    return;
  }
  el.scrollIntoView({ behavior: 'smooth', block: 'start' });
  el.classList.remove('pv-flash');
  void el.offsetWidth;
  el.classList.add('pv-flash');
  setTimeout(() => el.classList.remove('pv-flash'), 2800);
}
