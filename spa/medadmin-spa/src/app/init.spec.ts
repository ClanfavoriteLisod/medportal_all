import { ApplicationInitStatus } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { appConfig } from './app.config';

/** Запуск приложения: инициализатор (config.json, затем вход) не падает из-за контекста внедрения. */
describe('Инициализация приложения', () => {
  it('читает config.json и завершается без ошибок', async () => {
    sessionStorage.clear();
    history.replaceState(null, '', '/');
    const orig = globalThis.fetch;
    globalThis.fetch = (async () => new Response(JSON.stringify({ apiUrl: 'http://api/v1/', appName: 'Тест' }))) as typeof fetch;
    try {
      TestBed.configureTestingModule({ providers: [...appConfig.providers, provideHttpClientTesting()] });
      const done = TestBed.inject(ApplicationInitStatus).donePromise;
      // словарь переводов запрашивается при старте
      await new Promise((r) => setTimeout(r, 50));
      TestBed.inject(HttpTestingController).expectOne('http://api/v1/i18n/uk-UA').flush({ data: { language: 'uk-UA', messages: {} }, meta: {} });
      await done;
    } finally {
      globalThis.fetch = orig;
    }
  });
});
