import { Injectable, signal } from '@angular/core';

export interface Toast { id: number; level: 'success' | 'danger' | 'warning' | 'info'; text: string; }

/** Сообщения о результате действий (аналог flash-сообщений кабинета). */
@Injectable({ providedIn: 'root' })
export class Toasts {
  readonly items = signal<Toast[]>([]);
  private n = 0;

  show(level: Toast['level'] | string, text: string): void {
    const l = (['success', 'danger', 'warning', 'info'].includes(level) ? level : level === 'error' ? 'danger' : 'info') as Toast['level'];
    const id = ++this.n;
    this.items.update((a) => [...a, { id, level: l, text }]);
    setTimeout(() => this.dismiss(id), l === 'danger' ? 9000 : 5000);
  }
  ok(text: string): void { this.show('success', text); }
  error(text: string): void { this.show('danger', text); }
  dismiss(id: number): void { this.items.update((a) => a.filter((t) => t.id !== id)); }
}
