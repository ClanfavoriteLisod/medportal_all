import { Injectable, inject } from '@angular/core';
import { Title } from '@angular/platform-browser';
import { RouterStateSnapshot, TitleStrategy } from '@angular/router';
import { I18n } from './i18n';

/** Заголовок вкладки браузера: `title` маршрута — русский ключ, показывается его перевод. */
@Injectable({ providedIn: 'root' })
export class TranslatedTitle extends TitleStrategy {
  private title = inject(Title);
  private i18n = inject(I18n);
  override updateTitle(snapshot: RouterStateSnapshot): void {
    const t = this.buildTitle(snapshot);
    if (t !== undefined) { this.title.setTitle(this.i18n.t(t)); }
  }
}
