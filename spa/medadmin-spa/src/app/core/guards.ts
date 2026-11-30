import { inject } from '@angular/core';
import { CanActivateFn, Router } from '@angular/router';
import { Auth } from './auth';

/** Закрытые страницы: без токена — вход через домен (если ещё не пробовали) или форма входа. */
export const authGuard: CanActivateFn = async () => {
  const auth = inject(Auth);
  if (auth.signedIn) {
    return true;
  }
  if (auth.shouldStartSso) {
    await auth.startSso(); // уходит со страницы
  }
  return inject(Router).createUrlTree(['/login']);
};

/** Разделы только для администратора системы (например, удаление архива). */
export const systemGuard: CanActivateFn = () => (inject(Auth).isSystem() ? true : inject(Router).createUrlTree(['/patients']));

/** Доступ к маршруту по праву из `data: { can: 'имя' }` (как правила AccessControl); нет права — на главную. */
export const canGuard: CanActivateFn = (route) => {
  const need = route.data['can'] as string | undefined;
  return !need || inject(Auth).can(need) ? true : inject(Router).createUrlTree(['/patients']);
};
