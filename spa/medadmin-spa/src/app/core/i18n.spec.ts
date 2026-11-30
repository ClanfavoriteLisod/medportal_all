import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { I18n } from './i18n';
import { Config } from './config';

describe('I18n', () => {
  let i18n: I18n;
  let http: HttpTestingController;
  beforeEach(() => {
    localStorage.clear();
    TestBed.configureTestingModule({ providers: [provideHttpClient(), provideHttpClientTesting()] });
    TestBed.inject(Config).apiUrl = '/api/v1';
    i18n = TestBed.inject(I18n);
    http = TestBed.inject(HttpTestingController);
  });

  it('переводит по русскому ключу, подставляет параметры, без перевода возвращает ключ', async () => {
    const p = i18n.load('uk-UA');
    http.expectOne('/api/v1/i18n/uk-UA').flush({ data: { language: 'uk-UA', messages: { 'Сохранить': 'Зберегти', 'Создано {date}': 'Створено {date}' } }, meta: { languages: { 'uk-UA': 'Українська', 'ru-RU': 'Русский' } } });
    await p;
    expect(i18n.t('Сохранить')).toBe('Зберегти');
    expect(i18n.t('Создано {date}', { date: '01.01.2026' })).toBe('Створено 01.01.2026');
    expect(i18n.t('Нет такого')).toBe('Нет такого');
    expect(i18n.lang()).toBe('uk-UA');
  });
});
