import { ApplicationConfig, inject, provideAppInitializer, provideBrowserGlobalErrorListeners } from '@angular/core';
import { provideHttpClient, withInterceptors } from '@angular/common/http';
import { provideRouter, TitleStrategy, withComponentInputBinding } from '@angular/router';
import { TranslatedTitle } from './core/title';
import { routes } from './app.routes';
import { Auth } from './core/auth';
import { authInterceptor } from './core/auth.interceptor';
import { Config } from './core/config';
import { I18n } from './core/i18n';

export const appConfig: ApplicationConfig = {
  providers: [
    provideBrowserGlobalErrorListeners(),
    provideRouter(routes, withComponentInputBinding()),
    { provide: TitleStrategy, useExisting: TranslatedTitle },
    provideHttpClient(withInterceptors([authInterceptor])),
    // сначала config.json (адрес API), затем разбор возврата с SSO и загрузка сотрудника
    provideAppInitializer(async () => {
      // inject() работает только до первого await, поэтому оба сервиса берём сразу
      const config = inject(Config);
      const auth = inject(Auth);
      const i18n = inject(I18n);
      await config.load();
      await Promise.all([config.loadStyle(), i18n.load()]);
      await auth.init();
      // язык вошедшего сотрудника берётся из его профиля (общий с основным порталом)
      const own = auth.user()?.language;
      if (own && own !== i18n.lang()) { await i18n.load(own); }
    }),
  ],
};
