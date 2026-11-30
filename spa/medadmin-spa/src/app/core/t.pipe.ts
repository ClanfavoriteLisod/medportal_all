import { Pipe, PipeTransform, inject } from '@angular/core';
import { I18n } from './i18n';

/** `{{ 'Русский текст' | t }}` или `{{ 'Всього: {n}' | t: { n: total } }}` — перевод по русскому ключу (см. I18n). */
@Pipe({ name: 't' })
export class TPipe implements PipeTransform {
  private i18n = inject(I18n);
  transform(key: string | null | undefined, params?: Record<string, string | number | null | undefined>): string {
    return key ? this.i18n.t(key, params) : '';
  }
}
