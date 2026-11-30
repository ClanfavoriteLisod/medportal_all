import { Component, computed, DestroyRef, inject, OnInit, signal } from '@angular/core';
import { ActivatedRouteSnapshot, NavigationEnd, Router, RouterLink, RouterLinkActive, RouterOutlet } from '@angular/router';
import { Api } from '../../core/api';
import { Auth } from '../../core/auth';
import { Config } from '../../core/config';
import { TPipe } from '../../core/t.pipe';
import { LangSwitch } from '../../shared/lang-switch/lang-switch';

/** Оболочка кабинета: верхняя панель (тема, сотрудник, выход), боковое меню, область страницы. Классы — из стиля текущего кабинета. */
@Component({
  selector: 'app-shell',
  imports: [RouterOutlet, RouterLink, RouterLinkActive, TPipe, LangSwitch],
  templateUrl: './shell.html',
})
export class Shell implements OnInit {
  auth = inject(Auth);
  cfg = inject(Config);
  private router = inject(Router);
  private api = inject(Api);
  private destroyRef = inject(DestroyRef);
  /** Число непрочитанных уведомлений на колокольчике (опрос раз в минуту и после любого перехода). */
  unread = signal(0);
  dark = false;
  /** Название текущей страницы для хлебных крошек («Главная / Пациенты»); у страниц с собственными крошками (карточка пациента) — пусто. */
  crumb = signal<string | null>(null);
  /** Как на основном портале: кабинет мед.администратора — только с правом accessMedadmin (врач, например, получает 403). */
  allowed = computed(() => this.auth.can('accessMedadmin'));

  /** Пункт меню показывается по правилам основного портала: список приходит с сервера (`menu` в /auth/me), например «Від пацієнтів» — только при включённом приёме. */
  inMenu(key: string): boolean { return (this.auth.user()?.menu ?? []).includes(key); }

  constructor() {
    const sync = (): void => {
      let r: ActivatedRouteSnapshot = this.router.routerState.snapshot.root;
      while (r.firstChild) { r = r.firstChild; }
      this.crumb.set(r.data['ownCrumbs'] ? null : (typeof r.routeConfig?.title === 'string' ? r.routeConfig.title : null));
    };
    this.router.events.subscribe((e) => { if (e instanceof NavigationEnd) { sync(); void this.refreshBell(); } });
    sync();
  }

  ngOnInit(): void {
    const t = setInterval(() => { void this.refreshBell(); }, 60000);
    this.destroyRef.onDestroy(() => clearInterval(t));
    this.dark = (localStorage.getItem('theme') ?? 'light') === 'dark';
    this.applyTheme();
    if (localStorage.getItem('feSidebarCollapsed') === '1') {
      document.body.classList.add('fe-collapsed');
    }
  }

  private async refreshBell(): Promise<void> {
    if (!this.allowed() || document.hidden) { return; }
    try { this.unread.set(Number((await this.api.get<{ unread: number }>('/inbox/count')).data.unread) || 0); } catch { /* значок не критичен */ }
  }

  toggleTheme(): void {
    this.dark = !this.dark;
    localStorage.setItem('theme', this.dark ? 'dark' : 'light');
    this.applyTheme();
  }

  toggleMenu(): void {
    if (window.matchMedia('(max-width: 767.98px)').matches) {
      document.body.classList.toggle('fe-open');
      return;
    }
    const collapsed = document.body.classList.toggle('fe-collapsed');
    localStorage.setItem('feSidebarCollapsed', collapsed ? '1' : '0');
  }

  closeMenu(): void { document.body.classList.remove('fe-open'); }

  async out(e: Event): Promise<void> {
    e.preventDefault();
    await this.auth.logout();
    await this.router.navigateByUrl('/login');
  }

  private applyTheme(): void {
    document.documentElement.setAttribute('data-bs-theme', this.dark ? 'dark' : 'light');
  }
}
