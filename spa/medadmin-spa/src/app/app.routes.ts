import { Routes } from '@angular/router';
import { authGuard, canGuard } from './core/guards';

export const routes: Routes = [
  { path: 'login', loadComponent: () => import('./pages/login/login').then((m) => m.LoginPage), title: 'Вход' },
  {
    path: '',
    canActivate: [authGuard],
    loadComponent: () => import('./layout/shell/shell').then((m) => m.Shell),
    children: [
      { path: '', pathMatch: 'full', redirectTo: 'patients' },
      { path: 'patients', canActivate: [canGuard], data: { can: 'accessMedadmin' }, loadComponent: () => import('./pages/patients/patients').then((m) => m.PatientsPage), title: 'Пациенты' },
      { path: 'patients/:id', canActivate: [canGuard], data: { can: 'accessMedadmin', ownCrumbs: true }, loadComponent: () => import('./pages/patient-view/patient-view').then((m) => m.PatientViewPage), title: 'Пациент' },
      { path: 'downloads', canActivate: [canGuard], data: { can: 'manageSystem' }, loadComponent: () => import('./pages/downloads/downloads').then((m) => m.DownloadsPage), title: 'Скачивания' },
      { path: 'uploads', canActivate: [canGuard], data: { can: 'accessMedadmin' }, loadComponent: () => import('./pages/uploads/uploads').then((m) => m.UploadsPage), title: 'От пациентов' },
      { path: 'pacs-studies', canActivate: [canGuard], data: { can: 'accessMedadmin' }, loadComponent: () => import('./pages/pacs-studies/pacs-studies').then((m) => m.PacsStudiesPage), title: 'Исследования в PACS' },
      { path: 'retention', canActivate: [canGuard], data: { can: 'accessMedadmin' }, loadComponent: () => import('./pages/retention/retention').then((m) => m.RetentionPage), title: 'Сроки хранения' },
      { path: 'inbox', canActivate: [canGuard], data: { can: 'accessMedadmin' }, loadComponent: () => import('./pages/inbox/inbox').then((m) => m.InboxPage), title: 'Уведомления' },
      { path: 'activity', canActivate: [canGuard], data: { can: 'manageSystem' }, loadComponent: () => import('./pages/activity/activity').then((m) => m.ActivityPage), title: 'Журнал активности' },
    ],
  },
  { path: '**', redirectTo: '' },
];
