import { Component, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { Router } from '@angular/router';
import { Auth } from '../../core/auth';
import { Config } from '../../core/config';
import { I18n } from '../../core/i18n';
import { TPipe } from '../../core/t.pipe';
import { LangSwitch } from '../../shared/lang-switch/lang-switch';

/** Вход: «Увійти через домен» (Kerberos) и запасной вход по логину и паролю. */
@Component({
  selector: 'app-login',
  imports: [FormsModule, TPipe, LangSwitch],
  templateUrl: './login.html',
})
export class LoginPage {
  auth = inject(Auth);
  cfg = inject(Config);
  private i18n = inject(I18n);
  private router = inject(Router);
  username = '';
  password = '';
  busy = signal(false);

  constructor() {
    // уже вошли (например, вернулись с SSO на /login) — форма не нужна
    if (this.auth.signedIn) {
      void this.router.navigateByUrl('/patients');
    }
  }
  error = signal('');

  async submit(): Promise<void> {
    this.busy.set(true);
    this.error.set('');
    try {
      await this.auth.login(this.username, this.password);
      await this.router.navigateByUrl('/patients');
    } catch (e) {
      const status = (e as { status?: number }).status;
      this.error.set(status === 0 ? this.i18n.t('Нет связи с сервером клиники.') : (e as { error?: { error?: { message?: string } } }).error?.error?.message ?? this.i18n.t('Не удалось войти.'));
    } finally {
      this.busy.set(false);
    }
  }
}
