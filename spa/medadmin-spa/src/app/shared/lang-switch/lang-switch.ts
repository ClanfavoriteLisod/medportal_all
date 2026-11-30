import { Component, inject } from '@angular/core';
import { Auth } from '../../core/auth';
import { I18n } from '../../core/i18n';

/** Переключатель языка интерфейса (общий с основным порталом: для вошедшего язык хранится в профиле). */
@Component({
  selector: 'app-lang-switch',
  templateUrl: './lang-switch.html',
})
export class LangSwitch {
  i18n = inject(I18n);
  private auth = inject(Auth);

  pick(lang: string): void { void this.i18n.set(lang, this.auth.user() !== null); }
  codes(): string[] { return Object.keys(this.i18n.languages()); }
}
