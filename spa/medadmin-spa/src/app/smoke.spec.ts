import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { provideRouter } from '@angular/router';
import { Config } from './core/config';
import { PatientsPage } from './pages/patients/patients';
import { StudiesTab } from './pages/patient-view/tabs/studies-tab/studies-tab';
import { PortalTab } from './pages/patient-view/tabs/portal-tab/portal-tab';
import { UploadsPage } from './pages/uploads/uploads';
import { RetentionPage } from './pages/retention/retention';

/** Дымовая проверка: страницы создаются, запрашивают правильные адреса API и показывают ответ. */
describe('SPA smoke', () => {
  let http: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({ providers: [provideRouter([]), provideHttpClient(), provideHttpClientTesting()] });
    TestBed.inject(Config).apiUrl = 'http://api/v1';
    http = TestBed.inject(HttpTestingController);
  });

  async function settle(fixture: any): Promise<void> {
    fixture.detectChanges();
    await fixture.whenStable();
    // ответы приходят через Promise (firstValueFrom): даём микрозадачам и таймерам отработать
    for (let i = 0; i < 5; i++) {
      await new Promise((r) => setTimeout(r, 0));
    }
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  }

  it('список пациентов', async () => {
    const f = TestBed.createComponent(PatientsPage);
    await settle(f);
    const req = http.expectOne((r) => r.url === 'http://api/v1/patients');
    expect(req.request.params.get('admin')).toBe('mine');
    req.flush({ data: [{ id: 7, moid: 'M-7', fullname: 'Іваненко Іван', dob: '1980-02-03', sex: 'M', deceased: false, test: false, cabinet: null }], meta: { total: 1, page: 1, pages: 1 } });
    await settle(f);
    const text = f.nativeElement.textContent;
    expect(text).toContain('Іваненко Іван');
    expect(text).toContain('03.02.1980');
    expect(text).toContain('не зарегистрирован');
  });

  it('исследования: решение и архив', async () => {
    const f = TestBed.createComponent(StudiesTab);
    f.componentRef.setInput('patientId', 5);
    await settle(f);
    http.expectOne('http://api/v1/patients/5/studies').flush({
      data: [{ study_iuid: '1.2.3', created_time: '2026-11-01 10:31:00', institution: ['LISOD'], pat_id: '67295', pat_name: 'TEST', pat_birthdate: null, dob_state: 'unknown', external: false, body_part: null, num_series: 1, num_instances: 10, study_datetime: '2026-11-01 10:30:00', modality: 'CT', description: 'Голова', decision: null, decided_at: null, size: null, job: null, pipeline: { overall: 'очікує', state: 'wait', percent: 10, error: null, current: null, steps: [{ name: 'Завантаження', state: 'active', note: '' }, { name: 'Портал', state: 'wait', note: 'очікує' }] }, archive: null }],
      meta: { configured: true, error: null },
    });
    await settle(f);
    const text = f.nativeElement.textContent;
    expect(text).toContain('CT Голова');
    expect(text).toContain('Ожидает решения');
    expect(text).toContain('01.11.2026 10:30');
    expect(text).toContain('Всего'); // ход подготовки показан шагами
    expect(text).toContain('10%');
    // нажатие «Підтвердити» отправляет решение
    const btn = Array.from<HTMLButtonElement>(f.nativeElement.querySelectorAll('button')).find((b) => b.textContent!.includes('Подтвердить'))!;
    btn.click();
    const req = http.expectOne('http://api/v1/patients/5/studies/1.2.3/decision');
    expect(req.request.body).toEqual({ decision: 'approved' });
    req.flush({ data: { message: 'Підтверджено.', level: 'success', study: { study_iuid: '1.2.3', modality: 'CT', description: 'Голова', decision: 'approved', decided_at: 1, size: null, job: null, pipeline: { overall: 'очікує', state: 'wait', percent: 10, error: null, current: null, steps: [{ name: 'Завантаження', state: 'active', note: '' }, { name: 'Портал', state: 'wait', note: 'очікує' }] }, archive: null, study_datetime: null } }, meta: {} });
    await settle(f);
    expect(f.nativeElement.textContent).toContain('Подтверждено для пациента');
  });

  it('кабинет: нет кабинета — кнопка регистрации', async () => {
    const f = TestBed.createComponent(PortalTab);
    f.componentRef.setInput('patientId', 5);
    await settle(f);
    http.expectOne('http://api/v1/patients/5/cabinet').flush({ data: null });
    await settle(f);
    http.expectOne('http://api/v1/patients/5/shares').flush({ data: [] });
    await settle(f);
    expect(f.nativeElement.textContent).toContain('Зарегистрировать кабинет');
  });

  it('отправки пациентов', async () => {
    const f = TestBed.createComponent(UploadsPage);
    await settle(f);
    const req = http.expectOne((r) => r.url === 'http://api/v1/uploads');
    expect(req.request.params.get('filter')).toBe('open');
    req.flush({
      data: [{ id: 3, patient: { id: 7, name: 'Іваненко Іван', moid: 'M-7' }, kind: 'document', filename: 'a.pdf', download_name: 'a.pdf', size: 2048, normalized_size: null,
        status: { code: 'review', label: 'Очікує рішення' }, doc_type: 'conclusion', doc_date: '2026-11-01', modality: null, clinic_name: null, comment: null, reason: null, error: null,
        rejected_by_admin: false, has_archive_password: false, portal_informed: true, document_id: null, report: null, uploaded_at: 1760000000, decided_at: null,
        actions: { download: true, accept: true, reject: true, restore: false, done: false, delete: false } }],
      meta: { counts: { open: 1, review: 1, accepted: 0, closed: 0 }, pages: 1, enabled: true },
    });
    await settle(f);
    const text = f.nativeElement.textContent;
    expect(text).toContain('a.pdf');
    expect(text).toContain('Принять');
    expect(text).not.toContain('Перенесено');
  });

  it('сроки хранения', async () => {
    const f = TestBed.createComponent(RetentionPage);
    await settle(f);
    http.expectOne((r) => r.url === 'http://api/v1/retention').flush({
      data: [{ kind: 'document', id: 9, patient: { id: 7, name: 'Іваненко Іван' }, title: 'Документ: Висновок', study_uid: null, expires_at: 1790000000, state: null, extended_count: 0 }],
      meta: { counts: { soon: 1 }, soon_days: 14, archive_policy: 'extend', document_policy: 'hide' },
    });
    await settle(f);
    expect(f.nativeElement.textContent).toContain('Документ: Висновок');
    expect(f.nativeElement.textContent).toContain('Бессрочно');
  });
});
