import { TestBed } from '@angular/core/testing';
import { HttpClient, provideHttpClient, withInterceptors } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { Auth } from './core/auth';
import { authInterceptor } from './core/auth.interceptor';
import { Config } from './core/config';

const user = { id: 1, username: 'ivan', display_name: 'Іван', permissions: { medadmin: true, doctor: false, system: false } };
const tick = async () => { for (let i = 0; i < 5; i++) { await new Promise((r) => setTimeout(r, 0)); } };

describe('Вхід', () => {
  let http: HttpTestingController;

  beforeEach(() => {
    sessionStorage.clear();
    history.replaceState(null, '', '/');
    TestBed.configureTestingModule({ providers: [provideHttpClient(withInterceptors([authInterceptor])), provideHttpClientTesting()] });
    TestBed.inject(Config).apiUrl = 'http://api/v1';
    http = TestBed.inject(HttpTestingController);
  });

  it('возврат с SSO: state совпал — код обменивается на токены', async () => {
    sessionStorage.setItem('sso_state', 'abc123abc123abc123');
    sessionStorage.setItem('return_to', '/patients');
    history.replaceState(null, '', '/#code=' + 'a'.repeat(64) + '&state=abc123abc123abc123');
    const auth = TestBed.inject(Auth);
    const done = auth.init();
    await tick();
    const ex = http.expectOne('http://api/v1/auth/exchange');
    expect(ex.request.body.code).toBe('a'.repeat(64));
    ex.flush({ data: { access_token: 'A', refresh_token: 'R', expires_in: 900, user } });
    await done;
    expect(auth.signedIn).toBe(true);
    expect(auth.user()?.display_name).toBe('Іван');
    expect(location.hash).toBe(''); // код убран из адреса
    expect(location.pathname).toBe('/patients');
  });

  it('возврат с SSO: чужой state игнорируется', async () => {
    sessionStorage.setItem('sso_state', 'mine');
    history.replaceState(null, '', '/#code=' + 'b'.repeat(64) + '&state=other');
    const auth = TestBed.inject(Auth);
    await auth.init();
    http.expectNone('http://api/v1/auth/exchange');
    expect(auth.signedIn).toBe(false);
  });

  it('возврат с ошибкой SSO: сообщение для формы входа, автоповтор отключён', async () => {
    sessionStorage.setItem('sso_state', 'st');
    history.replaceState(null, '', '/#error=sso_failed&error_description=' + encodeURIComponent('Домен не підтвердив особу') + '&state=st');
    const auth = TestBed.inject(Auth);
    await auth.init();
    expect(auth.ssoMessage()).toContain('Домен не підтвердив');
    expect(auth.shouldStartSso).toBe(false);
  });

  it('401: токены обновляются, запрос повторяется с новым токеном', async () => {
    sessionStorage.setItem('tokens', JSON.stringify({ access_token: 'old', refresh_token: 'R1', expires_in: 900 }));
    const auth = TestBed.inject(Auth);
    const client = TestBed.inject(HttpClient);
    const result = new Promise((res) => client.get('http://api/v1/patients').subscribe(res));
    const first = http.expectOne('http://api/v1/patients');
    expect(first.request.headers.get('Authorization')).toBe('Bearer old');
    first.flush({ error: { code: 'unauthorized' } }, { status: 401, statusText: 'Unauthorized' });
    await tick();
    const ref = http.expectOne('http://api/v1/auth/refresh');
    expect(ref.request.body.refresh_token).toBe('R1');
    ref.flush({ data: { access_token: 'new', refresh_token: 'R2', expires_in: 900 } });
    await tick();
    const retry = http.expectOne('http://api/v1/patients');
    expect(retry.request.headers.get('Authorization')).toBe('Bearer new');
    retry.flush({ data: [] });
    await result;
    expect(auth.accessToken).toBe('new');
  });
});
